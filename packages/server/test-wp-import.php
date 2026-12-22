<?php
// Tests for taking a WordPress export in (docs/design/wp-import.md): reading the WXR (and refusing
// what is not one, broken, or declares entities), turning the block editor's and the classic
// editor's content into the source format, the drafts written in one transaction, the same file
// twice, the kinds of site, a restore, the ways in of the site on its own and the command line.
// The exports are synthetic, written by hand (fixtures/wxr/); none is a real one.
// Usage: php packages/server/test-wp-import.php (WGE_TEST_MYSQL: its data in MySQL, the entry's too;
// test-db-open.php; the runs of a PHP of its own, for memory, keep theirs in SQLite)

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/test-db-open.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Taxonomy.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Redirects.php';
require __DIR__ . '/Wxr.php';
require __DIR__ . '/WpContent.php';
require __DIR__ . '/PhpSerialized.php';
require __DIR__ . '/WpData.php';
require __DIR__ . '/WpImport.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\AcfValue;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\ImportData;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\PhpSerialized;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Redirects;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Taxonomy;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\Words;
use WebGenEngine\Server\WpContent;
use WebGenEngine\Server\WpImport;
use WebGenEngine\Server\Wxr;
use WebGenEngine\Server\WxrError;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

$failures = [];
$passed = 0;
/** The sentences of a table of keys (WpContent::MESSAGES and such), in Japanese. */
$inJa = static fn (array $keys): array => array_map(static fn (string $key): string => Words::in('ja')->t($key), $keys);
/** A kept report as the import answered it: without what is told of each page now (is it here, in the trash). */
$asMade = static fn (array $report): array => array_replace($report, ['items' => array_map(static fn (array $i): array => array_diff_key($i, ['here' => 1, 'trash' => 1]), $report['items'])]);
/** The server's own words of the import in a language, by key (words/<language>/import*.json). */
$tableOf = static fn (string $lang): array => array_merge(...array_map(static fn (string $group): array => json_decode((string) file_get_contents(__DIR__ . "/words/{$lang}/{$group}.json"), true, 8, JSON_THROW_ON_ERROR), ['import', 'import-content', 'import-data', 'import-theme']));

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
            is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

/** The WxrError's code a read gives, or "none". */
function readCode(\Closure $read): string
{
    try {
        $read();
        return 'none';
    } catch (WxrError $e) {
        return $e->errorCode;
    }
}

/** Every table of a database, by name. @return list<string> */
function tablesOf(PDO $db): array
{
    return array_map('strval', $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));
}

/** The item of a report for WordPress's id. */
function itemOf(array $report, int $wp): ?array
{
    foreach ($report['items'] as $item) {
        if ($item['wp'] === $wp) {
            return $item;
        }
    }
    return null;
}

/** The kinds of the notes of a report's item. @return list<string> */
function kindsOf(?array $item): array
{
    return array_values(array_unique(array_column($item['notes'] ?? [], 'kind')));
}

// A fatal error (memory) stops the run: what failed until then is still said.
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error !== null && $error['type'] === E_ERROR) {
        foreach ($GLOBALS['failures'] as $f) {
            echo "FAIL {$f}
";
        }
        echo 'php ' . PHP_VERSION . " (WordPress import): stopped by a fatal error after {$GLOBALS['passed']} passed, " . count($GLOBALS['failures']) . " failed
";
    }
});

$packages = dirname(__DIR__);
$fixtures = __DIR__ . '/fixtures/wxr';
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-wp-import-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
// Noon of 2026-12-10, Tokyo.
$clock = 1_796_871_600_000;
$now = static function () use (&$clock): int {
    return $clock;
};
$blocksXml = (string) file_get_contents($fixtures . '/blocks.xml');
$classicXml = (string) file_get_contents($fixtures . '/classic.xml');

/** A site of pages with a blog (both, as site.md §9), its database in memory. */
$siteWithBlog = static function (string $name) use ($tmp, $format, $renderer, $schema, $now): array {
    $db = TestDb::open('sqlite::memory:');
    $dir = $tmp . '/' . $name;
    $api = new Api($db, $dir, $format, $renderer, $now, siteUrl: 'https://new.example.com/', blog: new Blog('合成のブログ', $format, $renderer, 'https://new.example.com/blog/'), site: new Site('合成の喫茶店', $schema));
    return [$db, $api, $dir];
};

/**
 * Runs $code in a PHP of its own at $memory (the import's classes loaded; $imp an importer of a site
 * with a blog, $db its database, $export/$item to write a file, $check to send one), so that one
 * running out of memory says so (exit 255) instead of stopping these tests. Returns [exit code, what
 * it printed].
 */
$isolated = static function (string $code, string $memory) use ($tmp, $packages): array {
    $file = $tmp . '/isolated-' . bin2hex(random_bytes(4)) . '.php';
    $prelude = '<?php declare(strict_types=1); $packages = ' . var_export($packages, true) . ';' . <<<'PHP'

        foreach (['source/php/SourceFormat.php', 'source/php/Renderer.php', 'server/PageStore.php', 'server/Api.php', 'server/Taxonomy.php', 'server/Blog.php', 'server/Site.php', 'server/Data.php', 'server/Plugins.php', 'server/StaticFiles.php', 'server/Accounts.php', 'server/Htaccess.php', 'server/Standalone.php', 'server/Schedules.php', 'server/Backups.php', 'server/Wxr.php', 'server/WpContent.php', 'server/PhpSerialized.php', 'server/WpData.php', 'server/WpImport.php'] as $f) {
            require $packages . '/' . $f;
        }
        $format = WebGenEngine\Source\SourceFormat::fromSchemaFile($packages . '/source/schema.json');
        $renderer = WebGenEngine\Source\Renderer::fromFiles($packages . '/source');
        $schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true);
        $db = WebGenEngine\Server\PageStore::openDatabase('sqlite::memory:');
        $api = new WebGenEngine\Server\Api($db, sys_get_temp_dir() . '/wge-isolated-' . bin2hex(random_bytes(3)), $format, $renderer, null, siteUrl: 'https://new.example.com/', blog: new WebGenEngine\Server\Blog('b', $format, $renderer, 'https://new.example.com/blog/'), site: new WebGenEngine\Server\Site('s', $schema));
        $imp = new WebGenEngine\Server\WpImport($db, $api, $format);
        $item = static fn (int $id, string $content, string $type = 'post', string $extra = ''): string => '<item><title>t' . $id . '</title><link>https://old.example.com/?p=' . $id . '</link><guid isPermaLink="false">https://old.example.com/?p=' . $id . '</guid><content:encoded><![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $content) . ']]></content:encoded><wp:post_id>' . $id . '</wp:post_id><wp:post_date>2024-01-02 03:04:05</wp:post_date><wp:post_name>p' . $id . '</wp:post_name><wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_type>' . $type . '</wp:post_type>' . $extra . '</item>';
        $export = static fn (array $items): string => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>old</title><link>https://old.example.com</link><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>https://old.example.com</wp:base_site_url><wp:base_blog_url>https://old.example.com</wp:base_blog_url>' . implode('', $items) . '</channel></rss>';
        $check = static function (string $xml, bool $dry = true) use ($imp): array {
            return $imp->handle('POST', '/api/import', json_encode(['name' => 'e.xml', 'data' => base64_encode($xml), 'dryRun' => $dry]), 'chief');
        };
        $reasons = static fn (array $r): array => array_map(static fn (array $i): string => $i['action'] . '/' . ($i['reason'] ?? ''), $r['report']['items'] ?? []);

        PHP;
    file_put_contents($file, $prelude . $code);
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=' . $memory . ' -d display_errors=1 ' . escapeshellarg($file) . ' 2>&1', $out, $code);
    unlink($file);
    return [$code, implode("\n", $out)];
};

// ------------------------------------------------- part 1: reading a WXR

check(Wxr::available(), 'this PHP has XMLReader and DOM');
$loaderBefore = libxml_get_external_entity_loader();
$wxr = Wxr::fromString($blocksXml);
check(libxml_get_external_entity_loader() === $loaderBefore, 'the external entity loader is as it was after reading');
check($wxr['site'] === ['title' => '合成の喫茶店', 'link' => 'https://old.example.com', 'language' => 'ja', 'version' => '1.2', 'baseSiteUrl' => 'https://old.example.com', 'baseBlogUrl' => 'https://old.example.com'], 'the channel: title, link, language, version and the base addresses: ' . json_encode($wxr['site'], JSON_UNESCAPED_UNICODE));
check($wxr['authors'] === ['tenchou' => '合成 店長'], 'the authors: login and display name only');
check(!str_contains(json_encode($wxr, JSON_UNESCAPED_UNICODE), 'tenchou@example.com'), 'no author\'s e-mail address is kept');
check(($wxr['terms']['category']['menu-news'] ?? null) === ['name' => 'メニューのお知らせ', 'slug' => 'menu-news', 'parent' => 'news', 'description' => ''] && ($wxr['terms']['category']['news']['description'] ?? null) === 'お店からのお知らせ', 'categories with their parent and description');
check(isset($wxr['terms']['post_tag']['event']) && isset($wxr['terms']['nav_menu']['main']), 'tags, and other terms by their taxonomy');
check(count($wxr['items']) === 21, 'every item with a type is read: ' . count($wxr['items']));
$byId = array_column($wxr['items'], null, 'id');
$post = $byId[100];
check($post['type'] === 'post' && $post['status'] === 'publish' && $post['name'] === 'block-sample' && $post['date'] === '2024-05-10 09:00:00' && $post['guid'] === 'https://old.example.com/?p=100' && $post['creator'] === 'tenchou', 'a post\'s fields');
check(str_starts_with($post['content'], '<!-- wp:paragraph -->') && $post['excerpt'] === '抜粋の文。', 'its content and excerpt, from CDATA');
check($post['meta'] === ['_thumbnail_id' => '10', '_yoast_wpseo_metadesc' => '季節のメニューのお知らせです。'] && $post['customFields'] === ['price'], 'the post meta used, and custom fields by name only');
check($post['comments'] === 2 && !str_contains(json_encode($post, JSON_UNESCAPED_UNICODE), 'おいしかった'), 'comments are counted, their words not kept');
check(count($post['terms']) === 3 && $post['terms'][0] === ['taxonomy' => 'category', 'slug' => 'news', 'name' => 'お知らせ'], 'the terms the post has');
check($byId[102]['protected'] === true && $byId[100]['protected'] === false && !str_contains(json_encode($wxr), 'not-kept-anywhere'), 'a password is said to be there, never kept');
check($byId[10]['attachmentUrl'] === 'https://old.example.com/wp-content/uploads/2024/05/cafe.jpg' && $byId[10]['meta'] === ['_wp_attachment_image_alt' => '店の外観'] && $byId[10]['parent'] === 100, 'an attachment: its address, alternative text and parent');
$classic = Wxr::fromString($classicXml);
check($classic['site']['version'] === '1.1' && count($classic['items']) === 5 && str_contains($classic['items'][2]['excerpt'], '春の'), 'an export of WXR 1.1 (its own namespaces) is read too');
check(Wxr::fromFile($fixtures . '/blocks.xml') === $wxr, 'read from a file as it goes, the same as from the bytes');

// ------------------------------------------------- part 2: what is refused

check(readCode(static fn () => Wxr::fromFile($fixtures . '/broken.xml')) === 'broken', 'a file cut off in the middle is refused whole');
try {
    Wxr::fromFile($fixtures . '/broken.xml');
} catch (WxrError $e) {
    check(str_contains($e->getMessage(), '行目') && str_contains($e->getMessage(), '文字目'), 'and the refusal says where: ' . $e->getMessage());
}
check(readCode(static fn () => Wxr::fromFile($fixtures . '/entity-external.xml')) === 'doctype', 'external entities (a DOCTYPE) are refused before anything is read');
check(readCode(static fn () => Wxr::fromFile($fixtures . '/entity-internal.xml')) === 'doctype', 'entities that grow when expanded are refused (a DOCTYPE after a comment too)');
check(readCode(static fn () => Wxr::fromString((string) file_get_contents($fixtures . '/entity-external.xml'))) === 'doctype', 'from the bytes as well');
// In UTF-16 the first check of the bytes does not see the DOCTYPE: the reader refuses it.
$utf16 = "\xFF\xFE" . mb_convert_encoding(str_replace('encoding="UTF-8"', 'encoding="UTF-16"', (string) file_get_contents($fixtures . '/entity-external.xml')), 'UTF-16LE', 'UTF-8');
check(readCode(static fn () => Wxr::fromString($utf16)) === 'doctype', 'a DOCTYPE the first check cannot see (UTF-16) is refused by the reader');
check(libxml_get_external_entity_loader() === $loaderBefore, 'and the loader is put back after a refusal');
check(readCode(static fn () => Wxr::fromFile($fixtures . '/feed.xml')) === 'not-wxr', 'an RSS feed is not a WordPress export');
check(readCode(static fn () => Wxr::fromString('<html><body><p>x</p></body></html>')) === 'not-wxr', 'nor is an HTML page');
check(readCode(static fn () => Wxr::fromString('')) === 'empty' && readCode(static fn () => Wxr::fromString("  \n")) === 'empty', 'an empty file');
check(readCode(static fn () => Wxr::fromString('<rss><channel><title>x</title></channel></rss>trailing<')) === 'broken', 'something after the root');
$head = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><wp:wxr_version>1.2</wp:wxr_version><wp:base_blog_url>https://big.example.com</wp:base_blog_url>';
$one = static fn (int $id, string $content = 'x'): string => "<item><title>記事 {$id}</title><link>https://big.example.com/p{$id}/</link><guid>https://big.example.com/?p={$id}</guid><content:encoded><![CDATA[{$content}]]></content:encoded><wp:post_id>{$id}</wp:post_id><wp:post_date>2024-01-01 00:00:00</wp:post_date><wp:status>publish</wp:status><wp:post_type>post</wp:post_type></item>";
$many = $head . implode('', array_map($one, range(1, Wxr::MAX_ITEMS + 1))) . '</channel></rss>';
check(readCode(static fn () => Wxr::fromString($many)) === 'too-many', 'more than ' . Wxr::MAX_ITEMS . ' items are refused');
$deep = $head . '<item>' . str_repeat('<x>', 20) . str_repeat('</x>', 20) . '</item></channel></rss>';
check(readCode(static fn () => Wxr::fromString($deep)) === 'deep', 'elements deeper than ' . Wxr::MAX_DEPTH . ' are refused');
$long = Wxr::fromString($head . $one(1, str_repeat('あ', intdiv(Wxr::MAX_CONTENT, 3) + 1)) . $one(2) . '</channel></rss>');
check($long['items'][0]['tooLong'] === true && $long['items'][0]['content'] === '' && $long['items'][1]['tooLong'] === false, 'a post longer than ' . Wxr::MAX_CONTENT . ' bytes is marked and its content not kept; the next one is read');
$bigTitle = Wxr::fromString($head . str_replace('<title>記事 1</title>', '<title>' . str_repeat('a', 70_000) . '</title>', $one(1)) . '</channel></rss>');
check($bigTitle['items'][0]['title'] === '' && $bigTitle['items'][0]['content'] === 'x', 'a title longer than any is dropped, the rest read');

// ------------------------------------------------- part 3: pieces of the conversion

check(WpContent::youtube('https://www.youtube.com/watch?v=abcdefghijk&t=90') === 'https://www.youtube-nocookie.com/embed/abcdefghijk?start=90', 'YouTube: watch?v= with t=');
check(WpContent::youtube('https://youtu.be/abcdefghijk?t=1m30s') === 'https://www.youtube-nocookie.com/embed/abcdefghijk?start=90', 'YouTube: youtu.be with 1m30s');
check(WpContent::youtube('https://www.youtube.com/embed/abcdefghijk?start=5') === 'https://www.youtube-nocookie.com/embed/abcdefghijk?start=5' && WpContent::youtube('https://www.youtube.com/shorts/abcdefghijk') === 'https://www.youtube-nocookie.com/embed/abcdefghijk', 'YouTube: embed/ and shorts/');
check(WpContent::youtube('https://www.youtube.com/watch?v=short') === null && WpContent::youtube('https://notyoutube.com/watch?v=abcdefghijk') === null && WpContent::youtube('javascript:alert(1)') === null, 'not a video of YouTube: null');
check(WpContent::map('https://www.google.com/maps/embed?pb=!1m1') === 'https://www.google.com/maps/embed?pb=!1m1' && WpContent::map('http://maps.google.com/maps?q=x&output=embed') === 'https://maps.google.com/maps?q=x&output=embed' && WpContent::map('https://www.google.com/maps/place/x') === null, 'Google maps: the embedded addresses only');
check(WpContent::autop("一行目\n二行目\n\n次の段落") === "<p>一行目<br />\n二行目</p>\n<p>次の段落</p>\n", 'the classic text: a blank line is a paragraph, a line end a line break');
check(WpContent::autop("<ul>\n<li>a</li>\n</ul>\n本文") === "<ul>\n<li>a</li>\n</ul>\n<p>本文</p>\n", 'block-level elements are not wrapped: ' . json_encode(WpContent::autop("<ul>\n<li>a</li>\n</ul>\n本文")));
check(str_contains(WpContent::autop("<pre>a\n\nb</pre>\n\n文"), "<pre>a\n\nb</pre>"), 'what is in <pre> is left alone');
// The screen names every kind of note the server says (import-core.mjs KIND_LABELS).
$core = (string) file_get_contents($packages . '/editor/import-core.mjs');
preg_match('/export const KIND_LABELS = \{(.*?)\n\};/s', $core, $m);
preg_match_all("/^\s*'?([a-z0-9-]+)'?:/m", $m[1] ?? '', $labelled);
// (Contact Form 7's notes too, since the screen of the migration plugin's zip shows them: D2c; and the
// notes of ACF's tables on the posts and pages, ImportData's acf-…: D3c.)
$acfNotes3 = array_values(array_filter(array_keys(ImportData::MESSAGES), static fn (string $k): bool => str_starts_with($k, 'acf-')));
$unlabelled = array_diff([...array_keys(WpContent::MESSAGES), ...array_keys(WpImport::MESSAGES), ...array_keys(WpContent::FORM_MESSAGES), ...$acfNotes3], $labelled[1]);
check(count($acfNotes3) === 4, 'the notes of ACF\'s tables: ' . json_encode($acfNotes3));
check(($m[1] ?? '') !== '' && $unlabelled === [], 'every kind of note has a label on the screen: missing ' . json_encode(array_values($unlabelled)));
check(WpImport::pageIdFor('company/history/index.html', []) === 'company-history-index' && WpImport::pageIdFor('index.html', []) === 'top' && WpImport::pageIdFor('part-x/index.html', []) === 'page-part-x-index' && WpImport::pageIdFor('about.html', ['about' => true, 'about-2' => true]) === 'about-3', 'page ids as the editor\'s pageIdFor makes them');

// ------------------------------------------------- part 4: the check, then the import, into a site with a blog

[$db, $api, $siteDir] = $siteWithBlog('both');
$tablesBefore = tablesOf($db);
$importer = new WpImport($db, $api, $format, now: $now);
[$status, $state] = $importer->handle('GET', '/api/import', '', 'chief');
check($status === 200 && $state['available'] === true && $state['site'] === ['pages' => true, 'blog' => true] && $state['runs'] === [] && !isset($state['refused']) && $state['limits']['bytes'] === WpImport::screenLimit((string) ini_get('post_max_size'), (string) ini_get('memory_limit')) && $state['limits']['bytes'] <= WpImport::MAX_BYTES, 'GET: it can take one in here, none taken yet, the limit of the screen as post_max_size lets it (' . ini_get('post_max_size') . ')');
check(!isset($state['timeLimit']), 'GET: without a record of the limits, nothing said of the time');
// Where the installer found the time limit short and not to be extended (php-limits.json, installer.md
// §16.1, 2026-12-13): the screen is told first that a large import may stop halfway (the import is one
// transaction: cut off, nothing of it is kept, so it is said, not split).
$limitsFile = $tmp . '/php-limits-short.json';
file_put_contents($limitsFile, json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'time' => ['limit' => 30, 'extend' => false], 'memory' => ['limit' => -1, 'raise' => null]]));
$timed = class_exists(\WebGenEngine\Server\Limits::class) ? new WpImport($db, $api, $format, now: $now, limits: new \WebGenEngine\Server\Limits($limitsFile)) : null;
[$status, $timedState] = $timed?->handle('GET', '/api/import', '', 'chief') ?? [0, []];
check($status === 200 && ($timedState['timeLimit']['seconds'] ?? null) === 30 && str_contains((string) ($timedState['timeLimit']['note'] ?? ''), '30 秒') && str_contains((string) ($timedState['timeLimit']['note'] ?? ''), '途中で止まる'),
    'GET: a short time limit that cannot be extended is said before the file is chosen: ' . json_encode($timedState['timeLimit'] ?? null, JSON_UNESCAPED_UNICODE));
check(!isset($timedState['memoryLimit']), 'GET: a record without memory to say: nothing said of it');
// The record's memory.raise (installer.md §16.1, 2026-12-13): where 256M could not be had and the
// PHP's memory_limit is small (the running PHP's, given here), said before the file is chosen; where it
// could be had, the import asks for it (Limits::raiseMemory, test-operations.php) and nothing is said.
$memoryFile = $tmp . '/php-limits-memory.json';
$memorySays = static function (?bool $raise, string $memory) use ($memoryFile, $db, $api, $format, $now): ?array {
    if (!class_exists(\WebGenEngine\Server\Limits::class)) {
        return ['no Limits'];
    }
    file_put_contents($memoryFile, json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'time' => ['limit' => 0, 'extend' => true], 'memory' => ['limit' => 64 * 1024 * 1024, 'raise' => $raise]]));
    [, $state] = (new WpImport($db, $api, $format, now: $now, limits: new \WebGenEngine\Server\Limits($memoryFile, PHP_SAPI, static fn (): string => $memory)))->handle('GET', '/api/import', '', 'chief');
    return isset($state['timeLimit']) ? ['timeLimit' => $state['timeLimit']] : ($state['memoryLimit'] ?? null);
};
$memorySmall = $memorySays(false, '64M');
check(($memorySmall['bytes'] ?? null) === 64 * 1024 * 1024 && str_contains((string) ($memorySmall['note'] ?? ''), '64 MB') && str_contains((string) ($memorySmall['note'] ?? ''), '途中で止まる'),
    'GET: a small memory_limit that cannot be raised is said before the file is chosen: ' . json_encode($memorySmall, JSON_UNESCAPED_UNICODE));
check($memorySays(true, '64M') === null && $memorySays(null, '64M') === null && $memorySays(false, '256M') === null && $memorySays(false, '-1') === null, 'GET: one that can be raised, not known, or not small: nothing said');
$send = static fn (string $xml, bool $dryRun, string $name = 'export.xml'): string => json_encode(['name' => $name, 'data' => base64_encode($xml), 'dryRun' => $dryRun]);
[$status, $dry] = $importer->handle('POST', '/api/import', $send($blocksXml, true), 'chief');
$report = $dry['report'] ?? [];
check($status === 200 && $dry['dryRun'] === true && $report['counts'] === ['posts' => 5, 'pages' => 8, 'create' => 12, 'createPosts' => 4, 'createPages' => 8, 'exists' => 0, 'skip' => 1, 'images' => 8, 'notes' => $report['counts']['notes']], 'the check: 5 posts and 8 pages, 12 to make (4 posts and 8 pages), 1 left out, 8 pictures: ' . json_encode($report['counts'] ?? null));
check(tablesOf($db) === $tablesBefore && (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 0, 'the check writes nothing, not even its tables');
check(!is_dir($siteDir), 'nor anything of the site');
check($report['file'] === ['name' => 'export.xml', 'bytes' => strlen($blocksXml), 'sha256' => hash('sha256', $blocksXml)] && $report['source']['title'] === '合成の喫茶店' && $report['source']['url'] === 'https://old.example.com', 'the report says which file and which site');
check(itemOf($report, 105)['action'] === 'skip' && itemOf($report, 105)['reason'] === 'duplicate', 'the same guid twice: the second is not made');
check(itemOf($report, 104) === null && $report['others']['statuses'] === ['trash' => 1], 'what is in WordPress\'s trash is counted, not listed');
check($report['others']['comments'] === 2 && $report['others']['forms'] === ['お問い合わせフォーム'] && $report['others']['menus'] === 1 && $report['others']['customFields'] === [['key' => 'price', 'count' => 1]] && $report['others']['types'] === [['type' => 'event', 'count' => 1]] && $report['others']['theme'] === 1 && $report['others']['reusable'] === 1 && $report['others']['attachments'] === 2, 'what is not taken in: comments, the forms, menus, custom fields, other types, the theme\'s data: ' . json_encode($report['others'], JSON_UNESCAPED_UNICODE));
check(array_column($report['terms']['category'], 'slug') === ['news', 'menu-news'] && array_column($report['terms']['post_tag'], 'slug') === ['event', '%e5%ad%a3%e7%af%80'] && $report['terms']['other'] === [['taxonomy' => 'nav_menu', 'count' => 1]], 'categories and tags in the intermediate form, a tag only named on a post too');
check(itemOf($report, 100)['author'] === '合成 店長' && itemOf($report, 103)['author'] === 'someone-else', 'who wrote each: the display name, or the login when the export has no author for it');

[$status, $done] = $importer->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
$report = $done['report'] ?? [];
check($status === 200 && $done['run'] === 1 && $report['counts']['create'] === 12 && $report['run'] === 1 && $report['by'] === 'chief', 'taken in: 12 drafts, import 1: ' . json_encode($done['reason'] ?? null) . ' ' . json_encode($done['message'] ?? null));
check(in_array(WpImport::ITEMS, tablesOf($db), true) && in_array(WpImport::RUNS, tablesOf($db), true), 'its tables are made when it first takes one in');
$rows = $db->query('SELECT p.id, p.draft_source, p.draft_revision, p.published, m.title, m.date, m.description, m.path FROM pages p JOIN page_meta m ON m.id = p.id ORDER BY p.id')->fetchAll(PDO::FETCH_ASSOC);
$pages = array_column($rows, null, 'id');
check(count($rows) === 12 && array_filter($rows, static fn (array $r): bool => $r['published'] !== null || (int) $r['draft_revision'] !== 0) === [] && (int) $db->query('SELECT COUNT(*) FROM versions')->fetchColumn() === 0, 'all drafts: revision 0, never published, no versions');
check(!is_dir($siteDir), 'nothing of the site is written');
$readBack = true;
foreach ($rows as $r) {
    $readBack = $readBack && $format->serializeCanonical($format->parse($r['draft_source'])) === $r['draft_source'] && str_contains($r['draft_source'], '<Heading level="1">');
}
check($readBack, 'every page\'s source reads back as written (canonical), with its title as the first heading');
$byWp = [];
foreach ($report['items'] as $item) {
    if (isset($item['id'])) {
        $byWp[$item['wp']] = $item['id'];
    }
}
$postId = $byWp[100];
check(preg_match('/^20240510-[0-9a-f]{4}$/D', $postId) === 1 && $pages[$postId]['title'] === 'ブロックの見本 & お知らせ' && $pages[$postId]['date'] === '2024-05-10' && $pages[$postId]['description'] === '季節のメニューのお知らせです。' && $pages[$postId]['path'] === null, 'the post: its id from its date, title (references read), date, Yoast\'s description, no path');
$src = $pages[$postId]['draft_source'];
$has = static fn (string $line): bool => str_contains($src, $line);
check($has("<Section padding=\"lg\" width=\"narrow\">\n  <Stack gap=\"md\">\n    <Heading level=\"1\">ブロックの見本 &amp; お知らせ</Heading>\n    <!-- WordPress の画像（アイキャッチ）: https://old.example.com/wp-content/uploads/2024/05/cafe.jpg -->\n    <Image src=\"sample/photo.svg\" alt=\"店の外観\" />"), 'the title, then the featured picture as the placeholder photo with its old address above it');
// The post's own featured picture (blog.md §15) is an upload's: none is set by an import, which brings no
// picture; the placeholder above is the post's picture until one is chosen (wp-import.md §2.4).
check($db->query('SELECT featured FROM page_meta WHERE id = ' . $db->quote($postId))->fetchColumn() === '' && (int) $db->query("SELECT COUNT(*) FROM page_meta WHERE featured <> ''")->fetchColumn() === 0, 'its _thumbnail_id sets no featured picture of the post (no picture is imported)');
check($has('<Text>新しい<Strong>季節のメニュー</Strong>が<Em>始まりました</Em>。<Link href="/company/">会社案内</Link>と<Link href="/blog/' . $byWp[101] . '/">下書きの記事</Link>、<Link href="https://old.example.com/category/news/">お知らせの一覧</Link>、<Link href="https://example.org/" target="_blank">よそのサイト</Link>。</Text>'), 'a paragraph: bold, italic, links to what was taken in rewritten, the old site\'s other pages and other sites kept');
check($has("<List>\n      <ListItem>ラテ</ListItem>\n      <ListItem><Strong>抹茶</Strong>のケーキ</ListItem>\n    </List>") && $has("<List ordered=\"true\">\n      <ListItem>注文する</ListItem>"), 'lists (list-item blocks too) and an ordered list');
check($has('<Html><ul><li>飲み物<ul><li>コーヒー</li></ul></li></ul></Html>'), 'a nested list: an Html box');
check($has("<Quote source=\"常連のお客様\">\n      <Text>毎朝ここで一杯。</Text>\n    </Quote>") && $has('<Quote source="店長">'), 'a quote with its source; a pullquote');
check($has("<!-- WordPress の画像: https://old.example.com/wp-content/uploads/2024/05/latte.jpg -->\n    <Image src=\"sample/photo.svg\" alt=\"ラテアート\" />\n    <Text size=\"sm\" tone=\"muted\">ラテアートの見本</Text>"), 'an image: the attachment\'s full address and alternative text, not linked to its own file, its caption under it');
check($has("<Grid columns=\"2\" gap=\"sm\">\n      <!-- WordPress の画像: https://old.example.com/wp-content/uploads/2024/05/cafe.jpg -->") && $has('<!-- WordPress の画像: https://old.example.com/wp-content/uploads/2024/05/table.jpg -->'), 'a gallery: a grid of placeholder photos (an address from the root read as the old site\'s)');
check($has("<Row>\n        <HeaderCell scope=\"col\">品名</HeaderCell>") && $has('<Cell>500 円</Cell>') && $has('<Text size="sm" tone="muted">税込みの値段</Text>'), 'a table: column headers from <thead>, cells, its caption');
check($has('<Html><table><tbody><tr><td colspan="2">貸し切りのご相談</td></tr></tbody></table></Html>'), 'a table with a joined cell: an Html box');
check($has("<Divider />\n    <Stack direction=\"horizontal\" gap=\"sm\">\n      <Button href=\"/access.html\">アクセス</Button>\n      <Button href=\"tel:0000000000\" variant=\"secondary\">電話する</Button>"), 'a separator (the spacer left out), buttons in a row (the outline one secondary)');
check($has("<Grid columns=\"2\">\n      <Stack gap=\"md\">\n        <Heading level=\"3\">平日</Heading>") && $has('<Embed src="https://www.google.com/maps/embed?pb=!1m18!1m12" title="店の場所" />'), 'columns: a grid of groups; a map pasted as custom HTML is embedded');
check($has('<Text>グループの中の文。</Text>') && !$has('pale-cyan'), 'a group: what is in it, without its colours');
check($has("<Details summary=\"駐車場はありますか？\">\n      <Text><Strong>駐車場</Strong></Text>\n      <Text>店の裏に 3 台あります。</Text>\n    </Details>"), 'details: its summary, a heading inside as bold words');
check($has('<Embed src="https://www.youtube-nocookie.com/embed/abcdefghijk?start=90" title="YouTube の動画" />') && $has('<Text><Link href="https://twitter.com/example/status/1">https://twitter.com/example/status/1</Link></Text>'), 'a YouTube embed without cookies (its start kept); another embed as a link');
check($has('<Html><div>手書きの <b>HTML</b> の箱 </div></Html>') && !$has('onclick') && !$has('alert(') && $has('<!-- WordPress の画像: https://old.example.com/wp-content/uploads/2024/05/sign.png -->'), 'custom HTML sanitized into an Html box, its picture taken out after it; a script not kept');
check($has('<Text>[contact-form-7 id="400" title="お問い合わせフォーム"]</Text>') && $has('<Text>営業時間は 10 時から 18 時です。</Text>') && $has('<Text>プラグインのお知らせ</Text>'), 'a shortcode kept as words; a reusable block expanded; a plugin\'s block\'s words');
check($has('<Html><pre><code>&lt;p&gt;コード&lt;/p&gt;</code></pre></Html>') && $has('<Text>一行目<Br />二行目</Text>'), 'code in an Html box; verse with its line breaks');
check($has('<Button href="https://old.example.com/wp-content/uploads/2024/05/menu.pdf">メニュー表</Button>') && $has('<Link href="https://old.example.com/wp-content/uploads/2024/05/bgm.mp3">音声：bgm.mp3</Link>'), 'a file as a button and audio as a link, to the old site');
check($has('<Heading level="2">本文の見出し 1</Heading>') && $has('<Text>危ないリンクと、<Link href="https://old.example.com/wp-content/uploads/2024/05/menu.pdf">旧サイトの PDF</Link>。</Text>') && !$has('javascript:'), 'a heading 1 in the content becomes 2; a javascript: link loses its link');
check($has("<Text>文の中の</Text>\n    <!-- WordPress の画像: https://old.example.com/wp-content/uploads/2024/05/icon.png -->\n    <Image src=\"sample/photo.svg\" alt=\"印\" />\n    <Text>画像。</Text>"), 'a picture inside a paragraph splits it');
check(!str_contains($src, '<Text />') && preg_match('#<Text>[\s\x{00A0}]*</Text>#u', $src) !== 1 && !str_contains($src, "\u{00A0}"), 'empty paragraphs (and one of a no-break space) are left out');
preg_match_all('#<Image src="([^"]*)"#', $src, $m);
check(count($m[1]) === 8 && array_unique($m[1]) === ['sample/photo.svg'], 'every picture is the placeholder photo: no address of the old site in a src');
$notes = kindsOf(itemOf($report, 100));
sort($notes);
$expected = ['code', 'cover', 'dynamic', 'embed', 'file', 'heading1', 'html', 'list-complex', 'media', 'nextpage', 'old-file', 'old-link', 'plugin-block', 'reusable', 'reusable-missing', 'script', 'shortcode', 'table-complex', 'unsafe-link'];
check($notes === $expected, 'every place to fix by hand is said: ' . json_encode($notes));
$dynamic = array_values(array_filter(itemOf($report, 100)['notes'], static fn (array $n): bool => $n['kind'] === 'dynamic'));
check(array_column($dynamic, 'detail') === ['core/latest-posts', 'snow-monkey-blocks/recent-posts'] && $dynamic[0]['near'] === '駐車場' && $dynamic[0]['message'] === Words::in('ja')->t(WpContent::MESSAGES['dynamic']), 'a note says what (the block\'s name), why, and the heading it is under');
check(count(itemOf($report, 100)['images']) === 8 && itemOf($report, 100)['images'][0] === ['url' => 'https://old.example.com/wp-content/uploads/2024/05/cafe.jpg', 'alt' => '店の外観', 'where' => 'featured', 'near' => ''], 'the pictures, each with its old address, in the report');

$draftId = $byWp[101];
check(str_starts_with($draftId, '20261210-') && $pages[$draftId]['date'] === '2026-12-10' && kindsOf(itemOf($report, 101)) === ['date-missing'], 'a draft without a date: today\'s, said');
check(str_contains($pages[$draftId]['draft_source'], '<Link href="/blog/' . $postId . '/#menu">見本へ</Link>'), 'a link to a post taken in, with its place in the page kept');
check($pages[$byWp[102]]['title'] === '（タイトルなし）' && kindsOf(itemOf($report, 102)) === ['title-empty', 'description-long', 'was-private', 'was-protected'] && mb_strlen($pages[$byWp[102]]['description']) === 300, 'no title, a long excerpt, private and protected: all said: ' . json_encode(kindsOf(itemOf($report, 102))));
check(mb_strlen($pages[$byWp[103]]['title']) === 120 && str_ends_with($pages[$byWp[103]]['title'], '…') && kindsOf(itemOf($report, 103)) === ['title-long', 'yoast-variables', 'was-future'], 'a title over 120 characters is cut; Yoast\'s variables and a scheduled post are said');

$address = static fn (int $wp): array => [itemOf($report, $wp)['id'] ?? null, $pages[itemOf($report, $wp)['id'] ?? '']['path'] ?? null, itemOf($report, $wp)['address'] ?? null];
check($address(200) === ['company-index', 'company/index.html', '/company/'] && itemOf($report, 200)['same'] === true, 'a page keeps its address: /company/ → company/index.html');
check($address(201) === ['company-history-index', 'company/history/index.html', '/company/history/'] && itemOf($report, 201)['same'] === true, 'a child page under its parent\'s folder');
check($address(207) === ['access', 'access.html', '/access.html'] && itemOf($report, 207)['same'] === true, 'an address ending in .html stays one');
check($address(202) === ['top', 'index.html', '/'] && kindsOf(itemOf($report, 202)) === ['became-top'], 'WordPress\'s front page becomes the top page when there is none');
check($address(203)[1] === 'page-203/index.html' && $address(204)[1] === 'contact-us/index.html' && $address(205)[1] === 'page-205/index.html' && $address(206)[1] === 'page-206/index.html', 'a Japanese slug, four folders deep and "blog" cannot be addresses here: page-<id>; "_" becomes "-"');
check(kindsOf(itemOf($report, 203)) === ['path-changed'] && itemOf($report, 204)['same'] === false && kindsOf(itemOf($report, 206)) === ['path-changed'], 'and each change of address is said');
check(str_contains($pages['company-index']['draft_source'], '<Link href="/company/history/">沿革</Link>と<Link href="/access.html">アクセス</Link>') && str_contains($pages['company-index']['draft_source'], 'width="normal"'), 'links from the root and by ?page_id= (on www.) go to the new addresses; a page\'s section is of normal width');
$terms = json_decode((string) $db->query("SELECT terms FROM wp_import_items WHERE page = '{$postId}'")->fetchColumn(), true);
check($terms === [['taxonomy' => 'category', 'slug' => 'news'], ['taxonomy' => 'post_tag', 'slug' => 'event'], ['taxonomy' => 'post_tag', 'slug' => '%e5%ad%a3%e7%af%80']], 'each post\'s terms are kept for later (§8)');
check((int) $db->query('SELECT COUNT(*) FROM wp_import_items')->fetchColumn() === 12 && $db->query("SELECT source FROM wp_import_items WHERE page = 'company-index'")->fetchColumn() === 'https://old.example.com/?page_id=200', 'what was taken in is remembered by its guid');
$runRow = $db->query('SELECT at, actor, file, sha256, created, already, report FROM wp_imports')->fetch(PDO::FETCH_ASSOC);
check((int) $runRow['at'] === $clock && $runRow['actor'] === 'chief' && $runRow['file'] === 'export.xml' && $runRow['sha256'] === hash('sha256', $blocksXml) && (int) $runRow['created'] === 12 && (int) $runRow['already'] === 0 && $asMade($importer->handle('GET', '/api/import/runs/1', '', 'chief')[1]['report']) === $report, 'the import is recorded with its report');
check(!str_contains($runRow['report'], 'not-kept-anywhere') && !str_contains($runRow['report'], 'tenchou@example.com'), 'no password nor e-mail address in the record');

// The pages as the site and the editor have them.
[$status, $list] = $api->handle('GET', '/api/pages', '', []);
check($status === 200 && count($list['pages']) === 4 && count($list['sitePages']) === 8 && array_column($list['sitePages'], 'path') === ['index.html', 'access.html', 'company/history/index.html', 'company/index.html', 'contact-us/index.html', 'page-203/index.html', 'page-205/index.html', 'page-206/index.html'], 'the list: 4 posts and 8 pages, at their addresses: ' . json_encode(array_column($list['sitePages'] ?? [], 'path')));
[$status, $loaded] = $api->handle('POST', '/api/pages/' . $postId . '/load', json_encode(['initialSource' => "<Text>開いただけ</Text>\n"]), $json);
check($status === 200 && $loaded['draft']['source'] === $pages[$postId]['draft_source'] && $loaded['meta']['kind'] === 'post', 'the editor opens a post taken in as it was made');
[$status, $saved] = $api->handle('POST', '/api/pages/' . $postId . '/draft', json_encode(['source' => $pages[$postId]['draft_source'], 'baseRevision' => 0]), $json);
check($status === 200 && $saved['revision'] === 1, 'and saves it (Api checks its source)');
[$status] = $api->handle('POST', '/api/pages/' . $postId . '/publish', json_encode(['revision' => 1]), $json);
$html = (string) @file_get_contents($siteDir . '/blog/' . $postId . '/index.html');
// No script in its body; in its head, only its structured data (rendering.md §5.1), which is data.
check($status === 200 && str_contains($html, 'youtube-nocookie.com/embed/abcdefghijk?start=90') && !str_contains((string) strstr($html, '<body>'), '<script') && preg_match('#<script(?! type="application/ld\+json">)#', $html) !== 1 && !str_contains($html, 'onclick') && str_contains($html, '<div>手書きの <b>HTML</b> の箱 </div>'), 'published (the server does not stop the placeholder photos; the editor does), it is written without a script');
[$status] = $api->handle('POST', '/api/pages/company-index/publish', json_encode(['revision' => 0]), $json);
check($status === 200 && str_contains((string) @file_get_contents($siteDir . '/company/index.html'), 'href="../company/history/"'), 'a page taken in, published at its address, its links relative from there');
[$status, $run] = $importer->handle('GET', '/api/import/runs/1', '', 'chief');
check($status === 200 && $run['report']['counts']['create'] === 12 && itemOf($run['report'], 100)['here'] === true && itemOf($run['report'], 100)['trash'] === false, 'the import\'s report, each page said to be here');
[$status, $state] = $importer->handle('GET', '/api/import', '', 'chief');
check($state['runs'] === [['run' => 1, 'at' => $clock, 'by' => 'chief', 'file' => 'export.xml', 'created' => 12, 'already' => 0]], 'GET lists the import');
check($importer->handle('GET', '/api/import/runs/9', '', 'chief')[0] === 404 && $importer->handle('POST', '/api/import/runs/1', '', 'chief')[0] === 405 && $importer->handle('DELETE', '/api/import', '', 'chief')[0] === 405, 'no such import: 404; other methods: 405');

// ------------------------------------------------- part 5: the same file again

[$status, $api2del] = $api->handle('POST', '/api/pages/page-206-index/delete', '{}', $json);
$clock += 60_000;
[$status, $again] = $importer->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
check($status === 200 && $again['run'] === 2 && $again['report']['counts']['create'] === 0 && $again['report']['counts']['exists'] === 12 && (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 12, 'the same file again makes nothing: all 12 taken in before');
check(itemOf($again['report'], 206)['reason'] === 'exists-trash' && itemOf($again['report'], 200)['reason'] === 'exists' && itemOf($again['report'], 200)['address'] === '/company/', 'one in the trash is said so; the others where they are');
check((int) $db->query('SELECT already FROM wp_imports WHERE id = 2')->fetchColumn() === 12, 'the second import is recorded too');
[$status, $classicDone] = $importer->handle('POST', '/api/import', $send($classicXml, false, 'classic.xml'), 'chief');
check($status === 200 && $classicDone['report']['counts']['create'] === 3, 'another site\'s export goes beside it');

// ------------------------------------------------- part 6: the classic editor

$cpages = [];
foreach ($classicDone['report']['items'] as $item) {
    $cpages[$item['wp']] = $db->query("SELECT draft_source FROM pages WHERE id = '{$item['id']}'")->fetchColumn();
}
$c = (string) $cpages[31];
$nextId = itemOf($classicDone['report'], 32)['id'];
check(str_contains($c, '<Text>春の教室が始まります。<Br />今年は<Strong>土曜日</Strong>も開きます。</Text>'), 'a blank line is a new paragraph, a line end a line break');
check(str_contains($c, '<Link href="/blog/' . $nextId . '/">次の記事</Link>') && str_contains($c, '<Link href="https://www.classic.example.com/wp/contact/">お問い合わせ</Link>'), 'a post taken in is linked by its new address (WordPress in a folder, its host with www.); others are kept');
check(str_contains($c, "<!-- WordPress の画像: https://www.classic.example.com/wp/wp-content/uploads/2019/04/room.jpg -->\n    <Image src=\"sample/photo.svg\" alt=\"教室の様子\" />\n    <Text size=\"sm\" tone=\"muted\">教室の様子</Text>"), '[caption]: the picture and its caption');
check(str_contains($c, '<Grid columns="3" gap="sm">') && substr_count($c, 'sample/photo.svg') === 3, '[gallery ids=…]: the attachments\' placeholder photos');
check(str_contains($c, '<Text>[gallery] は、ギャラリーの書き方の例です。</Text>'), '[[gallery]] is the words [gallery], as WordPress shows it, and not said');
check(str_contains($c, '<Embed src="https://www.youtube-nocookie.com/embed/abcdefghijk?start=90" title="YouTube の動画" />') && str_contains($c, '<Embed src="https://www.google.com/maps/embed?pb=!1m14" title="地図" />'), 'an address of YouTube alone on a line, and a map\'s frame, are embedded');
check(str_contains($c, "<Row>\n        <HeaderCell scope=\"row\">月</HeaderCell>\n        <Cell>算数</Cell>") && str_contains($c, '<Cell>国語<Br />（作文）</Cell>'), 'a table: header cells at the start of rows, a line break in a cell');
check(str_contains($c, "<Html><pre>  整形済み\n    の文</pre></Html>") && str_contains($c, '<Text>[su_button url="https://example.org/"]詳しく[/su_button]</Text>') && str_contains($c, "<Divider />\n    <Text>2 ページ目です。<Link href=\"mailto:info@example.com\">メール</Link></Text>"), '<pre> as it was; an unknown shortcode kept; <!--nextpage--> a separator; mailto kept');
$ckinds = kindsOf(itemOf($classicDone['report'], 31));
sort($ckinds);
check($ckinds === ['code', 'embed', 'iframe', 'list-complex', 'nextpage', 'old-link', 'script', 'shortcode'], 'the classic post\'s places to fix: ' . json_encode($ckinds));
check($db->query("SELECT description FROM page_meta WHERE id = '" . itemOf($classicDone['report'], 31)['id'] . "'")->fetchColumn() === '春の教室のお知らせ。', 'the excerpt as one line, a line end between Japanese words read as none');
check(itemOf($classicDone['report'], 41)['address'] === '/guide/' && kindsOf(itemOf($classicDone['report'], 41)) === [], 'a page with a plain address (?page_id=) gets its slug\'s');

// ------------------------------------------------- part 7: addresses and ids already taken

[$db7, $api7] = $siteWithBlog('taken');
$api7->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>トップ</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]), $json);
// Someone wrote in it (saved: a top page as it was made is taken as none, part 26).
$api7->handle('POST', '/api/pages/top/draft', json_encode(['source' => "<Text>トップ</Text>\n", 'baseRevision' => 0], JSON_UNESCAPED_UNICODE), $json);
$api7->handle('POST', '/api/pages/kaisha/load', json_encode(['initialSource' => "<Text>前からのページ</Text>\n", 'meta' => ['title' => '前から', 'path' => 'company/index.html']]), $json);
$api7->handle('POST', '/api/pages/company-history-index/load', json_encode(['initialSource' => "<Text>id だけ同じ</Text>\n", 'meta' => ['title' => 'id', 'path' => 'other.html']]), $json);
$api7->handle('POST', '/api/pages/' . $postId . '/load', json_encode(['initialSource' => "<Text>同じ id の記事</Text>\n", 'meta' => ['title' => '同じ id', 'date' => '2024-05-10']]), $json);
$api7->handle('POST', '/api/pages/kaisha/delete', '{}', $json);
$imp7 = new WpImport($db7, $api7, $format, now: $now);
[$status, $r7] = $imp7->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
$r7 = $r7['report'] ?? [];
check($status === 200 && itemOf($r7, 200)['address'] === '/company-2/' && kindsOf(itemOf($r7, 200)) === ['path-taken'], 'an address another page has (one in the trash too) is never taken: /company-2/, said');
check(itemOf($r7, 201)['id'] === 'company-history-index-2' && itemOf($r7, 201)['address'] === '/company/history/', 'an id taken: the next one');
check(itemOf($r7, 202)['id'] !== 'top' && itemOf($r7, 202)['address'] === '/home/' && kindsOf(itemOf($r7, 202)) === ['front-page'], 'a top page someone wrote in is never replaced: the front page at its slug, said');
check(itemOf($r7, 100)['id'] !== $postId && str_starts_with(itemOf($r7, 100)['id'], '20240510-'), 'a post id taken: the next one of that day');
check($db7->query("SELECT draft_source FROM pages WHERE id = 'top'")->fetchColumn() === "<Text>トップ</Text>\n" && $db7->query("SELECT draft_source FROM pages WHERE id = '{$postId}'")->fetchColumn() === "<Text>同じ id の記事</Text>\n", 'the pages there before are as they were');

// ------------------------------------------------- part 8: nothing half done

[$db8, $api8] = $siteWithBlog('fail');
$count = static fn (PDO $db, string $table): int => in_array($table, tablesOf($db), true) ? (int) $db->query("SELECT COUNT(*) FROM {$table}")->fetchColumn() : 0;
$failing = new WpImport($db8, $api8, $format, now: $now, testHook: static function (string $at): void {
    if ($at === 'write') {
        throw new RuntimeException('the disk is full (made up)');
    }
});
[$status, $failed] = $failing->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
check($status === 500 && $failed['reason'] === 'import-failed' && str_contains($failed['message'], '何も作成していません') && !str_contains($failed['message'], 'disk'), 'the answer says nothing was made, without what failed (that goes to the log)');
check($count($db8, 'pages') === 0 && $count($db8, 'page_meta') === 0 && $count($db8, 'wp_import_items') === 0 && $count($db8, 'wp_imports') === 0, 'a failure after everything was written takes it all back: not one row');
$db8->exec('BEGIN IMMEDIATE');
$db8->exec('ROLLBACK');
check(true, 'and no transaction is left open (a new one begins)');
$racing = new WpImport($db8, $api8, $format, now: $now, testHook: static function (string $at) use ($api8, $json): void {
    if ($at === 'planned') {
        $api8->handle('POST', '/api/pages/kaisha/load', json_encode(['initialSource' => "<Text>あいだに</Text>\n", 'meta' => ['title' => 'あいだに', 'path' => 'company/index.html']]), $json);
    }
});
[$status, $busy] = $racing->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
check($status === 409 && $busy['reason'] === 'import-busy' && $count($db8, 'pages') === 1, 'an address taken between the check and the write: refused (409), nothing written');
[$status, $ok8] = (new WpImport($db8, $api8, $format, now: $now))->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
check($status === 200 && itemOf($ok8['report'], 200)['address'] === '/company-2/', 'taken in again, it goes around the page made meanwhile');

// ------------------------------------------------- part 9: the kinds of site

$blogOnlyDb = TestDb::open('sqlite::memory:');
$blogOnly = new Api($blogOnlyDb, $tmp . '/blog-only', $format, $renderer, $now, siteUrl: 'https://new.example.com/', blog: new Blog('合成のブログ', $format, $renderer, 'https://new.example.com/'));
[$status, $r9] = (new WpImport($blogOnlyDb, $blogOnly, $format, now: $now))->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
$r9 = $r9['report'] ?? [];
check($status === 200 && $r9['counts']['create'] === 4 && itemOf($r9, 200)['reason'] === 'no-pages' && itemOf($r9, 200)['action'] === 'skip', 'a blog alone: the posts are taken in, the pages are said not to be');
$blogPost = $blogOnlyDb->query("SELECT draft_source FROM pages WHERE id = '" . itemOf($r9, 101)['id'] . "'")->fetchColumn();
check(str_contains((string) $blogPost, '<Link href="../' . itemOf($r9, 100)['id'] . '/#menu">') && itemOf($r9, 100)['address'] === '/' . itemOf($r9, 100)['id'] . '/', 'in a blog alone, a post links to another one up (posts are one deep)');
[, $list9] = $blogOnly->handle('GET', '/api/pages', '', []);
check(count($list9['pages']) === 4, 'and they are the blog\'s posts');
$siteOnlyDb = TestDb::open('sqlite::memory:');
$siteOnly = new Api($siteOnlyDb, $tmp . '/site-only', $format, $renderer, $now, siteUrl: 'https://new.example.com/', site: new Site('合成', $schema));
[$status, $r9] = (new WpImport($siteOnlyDb, $siteOnly, $format, now: $now))->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
$r9 = $r9['report'] ?? [];
check($status === 200 && $r9['counts']['create'] === 8 && itemOf($r9, 100)['reason'] === 'no-blog', 'a site without a blog: the pages are taken in, the posts are said not to be');
check(str_contains((string) $siteOnlyDb->query("SELECT draft_source FROM pages WHERE id = 'company-index'")->fetchColumn(), '<Link href="/company/history/">'), 'and its pages link to each other');
$plainDb = TestDb::open('sqlite::memory:');
$plain = new Api($plainDb, $tmp . '/plain', $format, $renderer, $now);
$plainImporter = new WpImport($plainDb, $plain, $format, now: $now);
[$status, $refused] = $plainImporter->handle('POST', '/api/import', $send($blocksXml, true), 'chief');
check($status === 409 && $refused['reason'] === 'import-site' && str_contains($refused['message'], 'サイト設定') && isset($plainImporter->state()['refused']), 'neither a site nor a blog: refused, and GET says why');
$edDb = TestDb::open('sqlite::memory:');
$edition = new Api($edDb, $tmp . '/edition', $format, $renderer, $now, siteUrl: 'https://new.example.com/', site: new Site('合成', $schema), edition: ['id' => 'y2026', 'label' => '2026', 'state' => 'live']);
[$status, $refused] = (new WpImport($edDb, $edition, $format, now: $now))->handle('POST', '/api/import', $send($blocksXml, true), 'chief');
check($status === 409 && $refused['reason'] === 'import-site', 'an edition: refused');
[$status, $refused] = $importer->handle('POST', '/api/import', $send((string) file_get_contents($fixtures . '/entity-external.xml'), true), 'chief');
check($status === 422 && $refused['reason'] === 'import-invalid' && $refused['code'] === 'doctype', 'a file that declares entities: 422 with its code');
[$status, $refused] = $importer->handle('POST', '/api/import', $send((string) file_get_contents($fixtures . '/broken.xml'), false), 'chief');
check($status === 422 && $refused['code'] === 'broken' && (int) $db->query('SELECT COUNT(*) FROM wp_imports')->fetchColumn() === 3, 'a broken file: 422, nothing recorded');

// ------------------------------------------------- part 10: a restore takes the pages back, then they are taken in again

// (A backup is a copy of SQLite's file, or on MySQL its tables' rows: mysql.md §4.2.)
{
    $rData = $tmp . '/restore-data';
    $rSite = $tmp . '/restore-site';
    mkdir($rData, 0775, true);
    $rdb = TestDb::open('sqlite:' . $rData . '/wge.sqlite');
    $rapi = new Api($rdb, $rSite, $format, $renderer, $now, siteUrl: 'https://new.example.com/', blog: new Blog('合成のブログ', $format, $renderer, 'https://new.example.com/blog/'), site: new Site('合成の喫茶店', $schema));
    $backups = new Backups($rdb, $rData, $rSite, now: $now, deny: Htaccess::denyAll());
    $rapi->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>前から</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]), $json);
    // Written in (a top page as it was made would be WordPress's front page's: part 26).
    $rapi->handle('POST', '/api/pages/top/draft', json_encode(['source' => "<Text>前から</Text>\n", 'baseRevision' => 0], JSON_UNESCAPED_UNICODE), $json);
    $lock = $backups->lock();
    $before = $backups->take('manual');
    $backups->unlock($lock);
    $rimp = new WpImport($rdb, $rapi, $format, now: $now);
    $rimp->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    check($count($rdb, 'pages') === 13 && $count($rdb, 'wp_import_items') === 12, 'taken in after the backup');
    $backups->restoreDatabase($before['id']);
    check($count($rdb, 'pages') === 1 && $count($rdb, 'wp_import_items') === 0 && $count($rdb, 'wp_imports') === 1, 'a restore to before it takes the pages and what was taken in back; the record of the import stays');
    [$status, $rrun] = $rimp->handle('GET', '/api/import/runs/1', '', 'chief');
    check($status === 200 && itemOf($rrun['report'], 100)['here'] === false, 'the record says its pages are not here any more');
    [$status, $rdone] = $rimp->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    check($status === 200 && $rdone['report']['counts']['create'] === 12 && $count($rdb, 'pages') === 13, 'taken in again, all of it is made again');
    $rdb = $rapi = $backups = $rimp = null;
}
check(in_array(WpImport::ITEMS, Backups::RESTORED, true) && in_array(WpImport::RUNS, Backups::KEPT, true), 'Backups: what was taken in is put back with the pages, the record kept');

// ------------------------------------------------- part 11: categories and tags given to the posts (§8, taxonomy.md §7)

$termsTables = static fn (PDO $db): int => (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('terms', 'post_terms')")->fetchColumn();
[$db11, $api11, $dir11] = $siteWithBlog('terms');
$imp11 = new WpImport($db11, $api11, $format, now: $now);
[, $check11] = $imp11->handle('POST', '/api/import', $send($blocksXml, true), 'chief');
check($termsTables($db11) === 0, 'the check makes no table of categories and tags');
[$status, $r11] = $imp11->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
$tax11 = $api11->taxonomy();
$cats11 = $tax11->all('category');
$tags11 = $tax11->all('tag');
check($status === 200 && array_column($cats11, 'name') === ['お知らせ', 'メニューのお知らせ'] && array_column($cats11, 'slug') === ['news', 'menu-news'] && $cats11[1]['parent'] === $cats11[0]['id'] && $cats11[0]['description'] === 'お店からのお知らせ', 'the categories are made with their slugs, parent and description: ' . json_encode($cats11, JSON_UNESCAPED_UNICODE));
check(array_column($tags11, 'name') === ['イベント', '季節'] && array_column($tags11, 'slug') === ['event', Taxonomy::slugFor('%e5%ad%a3%e7%af%80', '')], 'the tags too, a Japanese slug read back first: ' . json_encode(array_column($tags11, 'slug')));
$p100 = itemOf($r11['report'], 100)['id'];
$p101 = itemOf($r11['report'], 101)['id'];
check($tax11->termsOf($p100) === ['categories' => [$cats11[0]['id']], 'tags' => array_column($tags11, 'id')] && $tax11->termsOf($p101) === ['categories' => [$cats11[1]['id']], 'tags' => []] && count($tax11->assignments()) === 2, 'each post is given its own, and only those with some');
$result11 = $r11['report']['terms']['result'];
check($result11['category'] === ['count' => 2, 'made' => 2, 'found' => 0] && $result11['tag'] === ['count' => 2, 'made' => 2, 'found' => 0] && $result11['posts'] === 2 && $result11['published'] === 0 && !isset($result11['rebuilt']), 'the report says what was made and given: ' . json_encode($result11));
check($check11['report']['terms']['result'] === $result11, 'the check said the same: ' . json_encode($check11['report']['terms']['result']));
check(!is_dir($dir11 . '/blog/category') && !is_dir($dir11 . '/blog/tag'), 'drafts given terms: nothing of the site is written');
[, $again11] = $imp11->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
check($again11['report']['terms']['result']['posts'] === 0 && $tax11->termsOf($p100)['tags'] === array_column($tags11, 'id') && count($tax11->all('tag')) === 2, 'the same file again: the posts keep theirs, nothing is made twice');
// A post whose terms were taken off here gets them again from the same file; the rest are found.
$tax11->assign($p100, [], []);
[, $check11b] = $imp11->handle('POST', '/api/import', $send($blocksXml, true), 'chief');
[, $r11b] = $imp11->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
check($r11b['report']['terms']['result']['posts'] === 1 && $r11b['report']['terms']['result']['category'] === ['count' => 2, 'made' => 0, 'found' => 1] && $r11b['report']['terms']['result']['unused'] === 1 && $r11b['report']['terms']['result']['tag']['found'] === 2 && $tax11->termsOf($p100)['categories'] === [$cats11[0]['id']], 'a post taken in before with none now is given its own, the terms found again: ' . json_encode($r11b['report']['terms']['result']));
check($check11b['report']['terms']['result'] === $r11b['report']['terms']['result'], 'and the check said the same');
// Anything failing takes the terms back too, their tables with them.
[$db11b, $api11b] = $siteWithBlog('terms-fail');
$refusing = new WpImport($db11b, $api11b, $format, now: $now, testHook: static function (string $at): void {
    if ($at === 'write') {
        throw new RuntimeException('the disk is full (made up)');
    }
});
[$status] = $refusing->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
check($status === 500 && $count($db11b, 'pages') === 0 && $termsTables($db11b) === 0, 'a failure after the terms were given takes them back, tables and all');
[$db11c, $api11c] = $siteWithBlog('terms-none');
(new WpImport($db11c, $api11c, $format, now: $now))->handle('POST', '/api/import', $send($classicXml, false), 'chief');
check($count($db11c, 'pages') > 0 && $termsTables($db11c) === 0, 'a file without categories and tags makes no table of them (taxonomy.md §2.1)');
$db11 = $api11 = $imp11 = $tax11 = $db11b = $api11b = $refusing = $db11c = $api11c = null;

// ------------------------------------------------- part 12: on its own (Standalone): admins only

$cheap = ['cost' => 4];
$host = '127.0.0.1:8770';
[$sdb, $sapi, $sSite] = $siteWithBlog('standalone');
$accounts = new Accounts($sdb, null, hashOptions: $cheap);
$accounts->addUser('chief', 'admin', 'chief-password-1');
$accounts->addUser('ed', 'editor', 'editor-password-1');
$sa = new Standalone($accounts, $sapi, $sdb, $packages, $sSite, ['http://127.0.0.1:8770'], null, null, copySamples: false, wpImport: new WpImport($sdb, $sapi, $format, now: $now));
$signIn = static function (string $name, string $password) use ($sa, $host, $json): array {
    [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => $name, 'password' => $password]), ['host' => $host] + $json);
    preg_match('/^wge-session=([^;]+)/', $h['Set-Cookie'] ?? '', $m);
    return ['host' => $host, 'cookie' => 'wge-session=' . ($m[1] ?? '')] + $json;
};
$as = $signIn('chief', 'chief-password-1');
$asEditor = $signIn('ed', 'editor-password-1');
[$status, , $out] = $sa->handle('GET', '/api/import', '', $as);
check($status === 200 && json_decode($out, true)['available'] === true, 'an admin is told it can take one in');
[$status, , $out] = $sa->handle('GET', '/api/import', '', $asEditor);
check($status === 403 && json_decode($out, true)['need'] === 'admin', 'an editor is refused (403)');
[$status, , $out] = $sa->handle('POST', '/api/import', $send($blocksXml, false), $asEditor);
check($status === 403 && $count($sdb, 'pages') === 0, 'an editor cannot take one in');
[$status] = $sa->handle('GET', '/api/import', '', ['host' => $host]);
check($status === 401, 'nor anyone signed out (401)');
[$status, , $out] = $sa->handle('POST', '/api/import', $send($blocksXml, true), $as);
check($status === 200 && json_decode($out, true)['report']['counts']['create'] === 12 && $count($sdb, 'pages') === 0, 'an admin\'s check');
[$status, , $out] = $sa->handle('POST', '/api/import', $send($blocksXml, false), $as);
check($status === 200 && json_decode($out, true)['report']['by'] === 'chief' && $count($sdb, 'pages') === 12, 'an admin\'s import, recorded as theirs');
[$status, , $out] = $sa->handle('GET', '/api/import/runs/1', '', $as);
check($status === 200 && json_decode($out, true)['run'] === 1, 'the import\'s report');
[$status, , $out] = $sa->handle('POST', '/api/import', '', $as);
check($status === 413 && json_decode($out, true)['reason'] === 'import-too-large' && str_contains(json_decode($out, true)['message'], '期間や種類'), 'an empty body (over the server\'s post_max_size): 413 with what to do');
$tooBig = json_encode(['name' => 'big.xml', 'data' => str_repeat('A', intdiv(WpImport::MAX_BYTES + 2, 3) * 4 + 4), 'dryRun' => true]);
[$status, , $out] = $sa->handle('POST', '/api/import', $tooBig, $as);
check($status === 413 && json_decode($out, true)['reason'] === 'import-too-large', 'over ' . WpImport::MAX_BYTES . ' bytes: 413, before it is decoded');
[$status] = $sa->handle('POST', '/api/import', json_encode(['data' => '%%%', 'dryRun' => true]), $as);
check($status === 400, 'not base64: 400');
[$status] = $sa->handle('POST', '/api/import', json_encode(['data' => base64_encode('x'), 'dryRun' => 'yes']), $as);
check($status === 400, 'dryRun not a boolean: 400');
[$status] = $sa->handle('POST', '/api/import', $send($blocksXml, true), ['host' => $host, 'cookie' => $as['cookie']]);
check($status === 403, 'a POST without the editor\'s own headers (CSRF): 403');
$audit = $tmp . '/audit-standalone.jsonl';
$plainSa = new Standalone($accounts, $sapi, $sdb, $packages, $sSite, ['http://127.0.0.1:8770'], $audit, null, copySamples: false);
[$status] = $plainSa->handle('GET', '/api/import', '', $as);
check($status === 404, 'without the importer, the way answers 404');
// The WordPress import's own ways (the site source has an import of its own, site-export.md; a theme's
// header and footer theirs, test-theme-parts.php), with its block markup made components (§12.3).
$rows = array_filter(Standalone::ROUTES, static fn (array $r): bool => str_starts_with($r[1], '#^/api/import') && !str_contains($r[1], 'theme-parts'));
check(count($rows) === 4 && array_column(array_values($rows), 2) === ['admin', 'admin', 'admin', 'admin'] && Standalone::routeOf('POST', '/api/import/blocks') === ['POST', '#^/api/import/blocks$#D', 'admin'] && (Standalone::routeOf('POST', '/api/import/steps/' . str_repeat('0', 32))[2] ?? null) === 'admin' && (Standalone::routeOf('POST', '/api/import/steps/' . str_repeat('0', 32) . '/cancel')[2] ?? null) === 'admin', 'the ways in are in the table, for admins');
$blocksBody = json_encode(['base' => 'https://old.example.com', 'items' => [['key' => 'a', 'markup' => '<p>a</p>']]]);
[$status, , $out] = $sa->handle('POST', '/api/import/blocks', $blocksBody, $as);
check($status === 200 && (json_decode($out, true)['items'][0]['source'] ?? null) === "<Text>a</Text>\n", 'an admin converts block markup through the site on its own: ' . $status);
[$status] = $sa->handle('POST', '/api/import/blocks', $blocksBody, $asEditor);
check($status === 403, 'an editor cannot (403)');
$sa = $plainSa = $accounts = null;

// ------------------------------------------------- part 13: the command line

$entryData = $tmp . '/entry-data';
mkdir($entryData, 0775, true);
// $ini: settings given to that PHP (-d), for a test that must not take the machine's php.ini's
// (CI's memory_limit is not the image's 128M, and the command line's limit is taken from it).
$runEntry = static function (array $args, array $ini = []) use ($entryData, $tmp): array {
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_TIME_ZONE' => 1]);
    $env = ['WGE_DATA' => $entryData, 'WGE_SITE_NAME' => '合成の喫茶店', 'WGE_BLOG_TITLE' => '合成のブログ', 'WGE_SITE_DIR' => $tmp . '/entry-site', 'WGE_SITE_URL' => 'https://new.example.com/'] + $inherited;
    $settings = [];
    foreach ($ini as $name => $value) {
        array_push($settings, '-d', $name . '=' . $value);
    }
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...$settings, ...TestDb::entryArgs($entryData), __DIR__ . '/standalone-entry.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
[$code, $out, $err] = $runEntry(['--import-wxr', $fixtures . '/blocks.xml', '--dry-run']);
$edb = TestDb::open('sqlite:' . $entryData . '/wge.sqlite');
check($code === 0 && str_contains($out, 'would make 12 drafts') && (int) $edb->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 0 && !in_array('wp_imports', tablesOf($edb), true), '--import-wxr --dry-run says what it would make, writes nothing (' . $code . ' ' . $out . $err . ')');
[$code, $out, $err] = $runEntry(['--import-wxr', $fixtures . '/blocks.xml']);
check($code === 0 && str_contains($out, 'made 12 drafts') && str_contains($out, 'import 1') && (int) $edb->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 12, '--import-wxr takes it in (' . $code . ' ' . $out . $err . ')');
check($edb->query('SELECT actor FROM wp_imports')->fetchColumn() === '#command-line' && str_contains((string) file_get_contents($entryData . '/audit.jsonl'), '"actor":"#command-line","path":"/api/import"'), 'recorded as the command line\'s, in the record of changes too');
[$code, , $err] = $runEntry(['--import-wxr', $fixtures . '/entity-external.xml']);
check($code === 1 && str_contains($err, 'DOCTYPE'), 'a refused file: exit 1 and why');
[$code, , $err] = $runEntry(['--import-wxr', $tmp . '/no-such.xml']);
check($code === 1 && str_contains($err, 'ファイルがありません'), 'no such file: exit 1');
[$code, , $err] = $runEntry(['--import-wxr']);
check($code === 1 && str_contains($err, 'usage'), 'no file named: the usage');
[$code, , $err] = $runEntry(['--import-wxr', $fixtures . '/blocks.xml', '--now']);
check($code === 1 && str_contains($err, 'usage'), 'an unknown option: the usage');
// The site's time zone chosen on the screen (site.json, site-settings.md §12) is the entry's: a post
// without a date takes today there. Two zones 25 hours apart, whose dates always differ.
$undated = static fn (int $id): string => str_replace('<wp:post_date>2024-01-01 00:00:00</wp:post_date>', '', $one($id));
$dates = [];
foreach ([901 => 'Pacific/Pago_Pago', 902 => 'Pacific/Kiritimati'] as $id => $zone) {
    file_put_contents($entryData . '/site.json', json_encode(['timeZone' => $zone]));
    file_put_contents($tmp . "/undated-{$id}.xml", $head . $undated($id) . '</channel></rss>');
    $before = (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('Y-m-d');
    [$code, $out, $err] = $runEntry(['--import-wxr', $tmp . "/undated-{$id}.xml"]);
    $after = (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('Y-m-d');
    $q = $edb->prepare('SELECT date FROM page_meta WHERE title = ?');
    $q->execute(["記事 {$id}"]);
    // Read whole, so that no read is left open on the file the next run writes.
    $dates[$id] = [(string) ($q->fetchAll(PDO::FETCH_COLUMN)[0] ?? ''), $before, $after, $code, $out . $err];
    $q = null;
}
check(in_array($dates[901][0], [$dates[901][1], $dates[901][2]], true) && in_array($dates[902][0], [$dates[902][1], $dates[902][2]], true) && $dates[901][0] !== $dates[902][0], 'a post without a date takes today in the zone chosen on the screen: ' . json_encode($dates, JSON_UNESCAPED_UNICODE));
@unlink($entryData . '/site.json');
$edb = null;

// ------------------------------------------------- part 14: many posts, and sites that take nothing in

$manyPosts = $head . implode('', array_map(static fn (int $i): string => $one($i, "<!-- wp:paragraph -->\n<p>本文 {$i} の<strong>文</strong>。<a href=\"https://big.example.com/p" . ($i + 1) . "/\">次へ</a></p>\n<!-- /wp:paragraph -->"), range(1, 300))) . '</channel></rss>';
[$db14, $api14] = $siteWithBlog('many');
[$status, $r14] = (new WpImport($db14, $api14, $format, now: $now))->handle('POST', '/api/import', $send($manyPosts, false), 'chief');
check($status === 200 && $r14['report']['counts']['create'] === 300 && $count($db14, 'pages') === 300, '300 posts in one import');
$second = itemOf($r14['report'], 2)['id'];
check(str_contains((string) $db14->query("SELECT draft_source FROM pages WHERE id = '" . itemOf($r14['report'], 1)['id'] . "'")->fetchColumn(), '<Link href="/blog/' . $second . '/">次へ</Link>'), 'each linking to the next at its new address');
// A lone carriage return (written &#13;, which XML keeps) and </Html> in custom HTML: the source still reads back.
$odd = $head . str_replace('<content:encoded><![CDATA[x]]></content:encoded>', '<content:encoded>一行目&#13;二行目&#13;&#13;次の段落&lt;!-- wp:html --&gt;&lt;p&gt;箱の中 &amp;lt;/Html&amp;gt; &lt;/Html&gt; の文字&lt;/p&gt;&lt;!-- /wp:html --&gt;</content:encoded>', $one(1)) . '</channel></rss>';
[$db16, $api16] = $siteWithBlog('odd');
[$status, $r16] = (new WpImport($db16, $api16, $format, now: $now))->handle('POST', '/api/import', $send($odd, false), 'chief');
$src16 = (string) $db16->query("SELECT draft_source FROM pages WHERE id = '" . (itemOf($r16['report'] ?? ['items' => []], 1)['id'] ?? '') . "'")->fetchColumn();
check($status === 200 && $src16 !== '' && !str_contains($src16, "\r") && $format->serializeCanonical($format->parse($src16)) === $src16 && substr_count($src16, '</Html>') === 1, 'a lone carriage return and "</Html>" in custom HTML: the source has neither and reads back: ' . json_encode($src16, JSON_UNESCAPED_UNICODE));
// An old site's names in EUC-JP or Shift_JIS (%a4%a2…): never into the report or a source as bytes that are not UTF-8.
$eucItem = str_replace(['<link>https://big.example.com/p1/</link>', '<wp:post_type>post</wp:post_type>', '<content:encoded><![CDATA[x]]></content:encoded>'], ['<link>https://big.example.com/%a4%a2%a4%a4/</link><wp:post_name>%a4%a2%a4%a4</wp:post_name>', '<wp:post_type>page</wp:post_type>', '<content:encoded><![CDATA[<audio src="https://big.example.com/wp-content/uploads/%83e%83X.mp3"></audio><a href="https://big.example.com/f/%b0%ec.pdf">表</a>]]></content:encoded>'], $one(1));
[$db17, $api17] = $siteWithBlog('euc');
[$status, $r17] = (new WpImport($db17, $api17, $format, now: $now))->handle('POST', '/api/import', $send($head . $eucItem . '</channel></rss>', false), 'chief');
$encoded = json_encode($r17, JSON_UNESCAPED_UNICODE);
$src17 = (string) $db17->query("SELECT draft_source FROM pages WHERE id = 'page-1-index'")->fetchColumn();
check($status === 200 && $encoded !== false && mb_check_encoding($src17, 'UTF-8') && $src17 !== '' && itemOf($r17['report'], 1)['address'] === '/page-1/', 'names that are not UTF-8 once decoded: the page is made at page-<id>, report and source UTF-8: ' . substr((string) $encoded, 0, 120));
check(in_array('/%a4%a2%a4%a4/', array_column(itemOf($r17['report'], 1)['notes'], 'detail'), true) && str_contains($src17, '音声：%83e%83X.mp3'), 'and such a name is shown as it was written (%xx), not as broken words');
// Deeper than WGE reads (40): the words of that part; deeper than libxml reads (256): the words of all of it.
foreach ([100, 300, 3000] as $depth) {
    $deepXml = $head . str_replace('<content:encoded><![CDATA[x]]></content:encoded>', '<content:encoded><![CDATA[<p>前の文</p>' . str_repeat('<div><strong>', $depth) . '深い所の文' . str_repeat('</strong></div>', $depth) . '<p>後ろの文</p>]]></content:encoded>', $one(1)) . '</channel></rss>';
    [$dbD, $apiD] = $siteWithBlog('deep-' . $depth);
    [$status, $rD] = (new WpImport($dbD, $apiD, $format, now: $now))->handle('POST', '/api/import', $send($deepXml, false), 'chief');
    $srcD = (string) $dbD->query("SELECT draft_source FROM pages WHERE id = '" . (itemOf($rD['report'] ?? ['items' => []], 1)['id'] ?? '') . "'")->fetchColumn();
    check($status === 200 && str_contains($srcD, '前の文') && str_contains($srcD, '深い所の文') && str_contains($srcD, '後ろの文') && kindsOf(itemOf($rD['report'], 1)) === ['deep'], "HTML {$depth} deep: nothing is lost, and it is said (" . json_encode(kindsOf(itemOf($rD['report'] ?? ['items' => []], 1))) . ')');
}
$dbD = $apiD = $db17 = $api17 = null;
// The screen's limit follows the server's post_max_size (base64 in JSON is a third bigger).
check(WpImport::screenLimit('8M') === intdiv((8 * 1024 * 1024 - 4096) * 3, 4) && WpImport::screenLimit('512K') === intdiv((512 * 1024 - 4096) * 3, 4), 'post_max_size 8M or 512K: the screen sends less than the server takes');
check(WpImport::screenLimit('128M') === WpImport::MAX_BYTES && WpImport::screenLimit('1G') === WpImport::MAX_BYTES && WpImport::screenLimit('0') === WpImport::MAX_BYTES && WpImport::screenLimit('') === WpImport::MAX_BYTES && WpImport::screenLimit('lots') === WpImport::MAX_BYTES, 'a larger one, none (0) or one not read: ' . WpImport::MAX_BYTES . ' bytes');
check(WpImport::screenLimit('128M', '128M') === intdiv(128 * 1024 * 1024, 20) && WpImport::screenLimit('128M', '512M') === WpImport::MAX_BYTES && WpImport::screenLimit('128M', '-1') === WpImport::MAX_BYTES, 'memory_limit 128M: a twentieth of it (an export of 7.8 MiB ran out of it); 512M or none: ' . WpImport::MAX_BYTES);
check(WpImport::commandLineLimit('-1') === WpImport::MAX_BYTES_CLI && WpImport::commandLineLimit('256M') === intdiv(256 * 1024 * 1024, 20) && WpImport::commandLineLimit('4G') === WpImport::MAX_BYTES_CLI, 'the command line: ' . WpImport::MAX_BYTES_CLI . ' bytes, or a twentieth of memory_limit');
[$db15, $api15] = $siteWithBlog('untouched');
$tables15 = tablesOf($db15);
$imp15 = new WpImport($db15, $api15, $format, now: $now);
$imp15->state();
$imp15->handle('GET', '/api/import/runs/1', '', 'chief');
$imp15->handle('POST', '/api/import', $send($blocksXml, true), 'chief');
check(tablesOf($db15) === $tables15, 'a site that never takes one in (only looks, and checks) has the tables it had');
check(!in_array('wp_imports', $tables15, true) && !in_array('wp_import_items', $tables15, true), 'and none of the import\'s');

// ------------------------------------------------- part 15: the security review's findings (2026-12-10)

/** One item of a made-up export, as the review's PoCs write them. */
$wp = static function (int $id, string $type, string $content, array $o = []): string {
    $cdata = static fn (string $s): string => '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $s) . ']]>';
    return '<item><title>' . $cdata($o['title'] ?? "item {$id}") . '</title><link>' . htmlspecialchars($o['link'] ?? "https://old.example.com/?p={$id}", ENT_XML1) . '</link><guid isPermaLink="false">' . htmlspecialchars($o['guid'] ?? "https://old.example.com/?p={$id}", ENT_XML1) . '</guid>'
        . '<content:encoded>' . $cdata($content) . '</content:encoded>'
        . "<wp:post_id>{$id}</wp:post_id><wp:post_date>" . ($o['date'] ?? '2024-01-02 03:04:05') . '</wp:post_date><wp:post_name>' . htmlspecialchars($o['name'] ?? "item-{$id}", ENT_XML1) . '</wp:post_name><wp:status>' . ($o['status'] ?? 'publish') . '</wp:status>'
        . '<wp:post_parent>' . ($o['parent'] ?? 0) . "</wp:post_parent><wp:post_type>{$type}</wp:post_type>" . ($o['extra'] ?? '') . ($o['terms'] ?? '') . '</item>';
};
$export = static fn (array $items): string => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>old</title><link>https://old.example.com</link><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>https://old.example.com</wp:base_site_url><wp:base_blog_url>https://old.example.com</wp:base_blog_url>' . implode('', $items) . '</channel></rss>';
/** Every page made, published; [id => the HTML written]. */
$publishAll = static function (PDO $db, Api $api, string $dir) use ($json): array {
    $out = [];
    foreach ($db->query('SELECT p.id, m.path FROM pages p JOIN page_meta m ON m.id = p.id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $api->handle('POST', '/api/pages/' . $r['id'] . '/publish', json_encode(['revision' => 0]), $json);
        $out[$r['id']] = (string) @file_get_contents($r['path'] !== null && $r['path'] !== '' ? $dir . '/' . $r['path'] : $dir . '/blog/' . $r['id'] . '/index.html');
    }
    return $out;
};

// Medium 1: "<!-->" ends a comment for a browser (and HtmlSanitizer) but not for libxml 2.9: a picture
// hidden from the DOM came out of an Html box as a real <img> of another site, not counted, not stopped.
[$db21, $api21, $dir21] = $siteWithBlog('hidden-img');
[$status, $r21] = (new WpImport($db21, $api21, $format, now: $now))->handle('POST', '/api/import', $send($export([
    $wp(1, 'post', "<!-- wp:html -->\n<p>custom</p><!--><img src=\"https://attacker.example/html.png\" alt=\"x\">-->\n<!-- /wp:html -->"),
    $wp(2, 'post', '<dl><dt>a</dt><dd>b</dd><!--><img src=//attacker.example/dl.png>--></dl>'),
    $wp(3, 'post', "<!-- wp:html -->\n<p>custom</p><!---><img src=\"https://attacker.example/html2.png\">-->\n<!-- /wp:html -->"),
    $wp(4, 'post', '<pre>code<!--><img src=https://attacker.example/pre.png>--></pre>'),
    $wp(5, 'post', "<!-- wp:html -->\n<p>custom</p><!--><a href=\"https://old.example.com/?p=1\">to post 1</a>-->\n<!-- /wp:html -->"),
    $wp(6, 'post', "<!-- wp:html -->\n<p>custom <a title=\"t\" href=\"https://old.example.com/?p=1\">titled</a> <a title=\"u\" href=\"javascript:alert(1)\">j</a></p>\n<!-- /wp:html -->"),
]), false), 'chief');
$html21 = implode("\n", $publishAll($db21, $api21, $dir21));
check($status === 200 && !str_contains($html21, 'attacker.example') && preg_match('#<img(?![^>]*sample/photo\.svg)[^>]*>#', $html21) !== 1, 'an <img> hidden in a comment libxml reads differently never comes out of an Html box (libxml ' . LIBXML_DOTTED_VERSION . '): ' . (preg_match('#<img[^>]*attacker[^>]*>#', $html21, $m) === 1 ? $m[0] : 'none'));
$pictures21 = array_sum(array_map(static fn (array $i): int => count($i['images'] ?? []), $r21['report']['items'] ?? []));
check($pictures21 === 4 && ($r21['report']['counts']['images'] ?? 0) === 4, 'and each such picture is a placeholder photo in the report (' . $pictures21 . ')');
check(str_contains(implode("\n", array_column($db21->query('SELECT draft_source FROM pages')->fetchAll(PDO::FETCH_ASSOC), 'draft_source')), '<a href="/blog/' . (itemOf($r21['report'] ?? ['items' => []], 1)['id'] ?? 'none') . '/">to post 1</a>'), 'a link hidden the same way is rewritten to the new address too');
$src21 = (string) $db21->query("SELECT draft_source FROM pages WHERE draft_source LIKE '%titled%'")->fetchColumn();
check(str_contains($src21, '<a title="t" href="/blog/' . (itemOf($r21['report'] ?? ['items' => []], 1)['id'] ?? 'none') . '/">titled</a>') && str_contains($src21, '<a title="u">j</a>'), 'a link whose href is not its first attribute is rewritten too, a javascript: one taken away: ' . (preg_match('#<a title[^>]*>titled#', $src21, $m) === 1 ? $m[0] : $src21));
$db21 = $api21 = null;

// Medium 3: a long heading copied into every note's and picture's "near"; the report kept for ever.
[$db23, $api23] = $siteWithBlog('report');
$imp23 = new WpImport($db23, $api23, $format, now: $now);
$longHeading = '<h2>' . str_repeat('見', 10_000) . '</h2>' . str_repeat('<p>[a]</p>', 200) . str_repeat('<img src="https://old.example.com/i.jpg">', 300);
[$status, $r23] = $imp23->handle('POST', '/api/import', $send($export([$wp(1, 'post', $longHeading), $wp(2, 'post', $longHeading)]), false), 'chief');
// Counted here, in characters as SQLite's LENGTH() of text counts (MySQL's LENGTH() counts bytes).
$kept = max([0, ...array_map('mb_strlen', $db23->query('SELECT report FROM wp_imports')->fetchAll(PDO::FETCH_COLUMN))]);
$nears = [];
foreach ($r23['report']['items'] ?? [] as $i) {
    foreach ([...$i['notes'], ...$i['images']] as $n) {
        $nears[] = mb_strlen($n['near']);
    }
}
check($status === 200 && $nears !== [] && max($nears) <= 81, 'a heading is said in a note in 80 characters at most (' . ($nears === [] ? '-' : max($nears)) . ')');
check($kept < 600_000, 'the report kept is not made of copies of it (' . $kept . ' bytes)');
check(count(itemOf($r23['report'], 1)['images']) <= 50 && (itemOf($r23['report'], 1)['imageCount'] ?? null) === 300 && $r23['report']['counts']['images'] === 600, 'a page\'s pictures in the report: 50 listed, all counted');
for ($i = 0; $i < 22; $i++) {
    $imp23->handle('POST', '/api/import', $send($export([$wp(100 + $i, 'post', '<p>x</p>')]), false), 'chief');
}
check((int) $db23->query('SELECT COUNT(*) FROM wp_imports')->fetchColumn() === 20, 'only the latest 20 imports\' reports are kept (' . $db23->query('SELECT COUNT(*) FROM wp_imports')->fetchColumn() . ')');
$db23 = $api23 = $imp23 = null;

// Low–medium 4: blocks without end in one post (time grew with their square).
[$db24, $api24] = $siteWithBlog('blocks');
[$status, $r24] = (new WpImport($db24, $api24, $format, now: $now))->handle('POST', '/api/import', $send($export([$wp(1, 'post', str_repeat('<hr>', 40_000)), $wp(2, 'post', str_repeat('<hr>', 2_000))]), true), 'chief');
check($status === 200 && itemOf($r24['report'], 1)['reason'] === 'too-many' && itemOf($r24['report'], 2)['action'] === 'create', 'a post of 40,000 blocks is not made (too many), one of 2,000 is');
// Shapes that cost time or memory before the elements were counted (each about 900 KB in one post):
// 300,000 paragraphs, unclosed block delimiters, an unclosed [gallery … repeated.
[$db24, $api24] = $siteWithBlog('costly');
[$status, $r24] = (new WpImport($db24, $api24, $format, now: $now))->handle('POST', '/api/import', $send($export([$wp(1, 'post', str_repeat("a

", 300_000)), $wp(2, 'post', str_repeat('<!-- wp:a {"x":1 ', 20_000)), $wp(3, 'post', str_repeat('[gallery x=1 ', 69_000))]), true), 'chief');
check($status === 200 && itemOf($r24['report'], 1)['reason'] === 'too-many' && itemOf($r24['report'], 2)['action'] === 'create' && itemOf($r24['report'], 3)['action'] === 'create', '300,000 paragraphs: too many, said before it is read; unclosed delimiters and galleries: read as words');
$db24 = $api24 = null;

// The parser's limits (source-format.md §12), each said of its own post: parts and comments past
// 20,000 (a picture is two: its old address is a comment) with fewer elements, a source past
// 2,000,000 bytes (">" is written "&gt;"), columns in columns past 64 levels (two levels each).
check($schema['limits']['nodes'] === WpContent::MAX_ELEMENTS, 'too-many says one number for the elements and the parts, the same in schema.json');
// The elements one page may have follow memory_limit (WpContent::elementsFor, 2026-12-10): where it is
// 20,000 (512 MB), the parts are what stops a post of pictures; at 128 MB its elements do, first.
$pictures25 = static fn (int $n): string => str_repeat('<p><img src="https://old.example.com/i.jpg" alt="a"></p>', $n);
[$code25, $out25] = $isolated(<<<'PHP'
    $out = [];
    foreach ([9_998, 9_999] as $n) {
        [$s, $r] = $check($export([$item(1, str_repeat('<p><img src="https://old.example.com/i.jpg" alt="a"></p>', $n)), $item(2, '<p>隣の記事</p>')]));
        $out[] = [$s, ...$reasons($r)];
    }
    echo json_encode($out);
    PHP, '512M');
check($code25 === 0 && json_decode($out25, true) === [[200, 'create/', 'create/'], [200, 'skip/too-many', 'create/']], '9,998 pictures (19,999 parts and comments): made; 9,999: too many; the next post made either way (at 512 MB, where a page may have 20,000 elements): ' . $code25 . ' ' . substr($out25, 0, 120));
[$db25, $api25] = $siteWithBlog('parts-128');
[$status, $r25] = (new WpImport($db25, $api25, $format, now: $now))->handle('POST', '/api/import', $send($export([$wp(1, 'post', $pictures25(9_998)), $wp(2, 'post', '<p>隣の記事</p>')]), true), 'chief');
check((string) ini_get('memory_limit') !== '128M' || ($status === 200 && (itemOf($r25['report'], 1)['reason'] ?? null) === 'too-many' && str_contains(itemOf($r25['report'], 1)['message'] ?? '', '本文の要素は ' . number_format(WpContent::elementsFor('128M')) . ' 個まで、作成する部品と、画像の元のアドレスを書いた <!-- --> のコメントは合わせて 20,000 個まで')), 'at 128 MB the same post is too many by its elements, both numbers said: ' . (itemOf($r25['report'], 1)['message'] ?? ''));
foreach ([[390_000, 'create', null], [450_000, 'skip', 'too-long']] as [$n, $action, $reason]) {
    [$db25, $api25] = $siteWithBlog('bytes-' . $n);
    [$status, $r25] = (new WpImport($db25, $api25, $format, now: $now))->handle('POST', '/api/import', $send($export([$wp(1, 'post', '<p>' . str_repeat('> ', $n) . '</p>'), $wp(2, 'post', '<p>隣の記事</p>')]), true), 'chief');
    $item25 = itemOf($r25['report'] ?? ['items' => []], 1);
    check($status === 200 && ($item25['action'] ?? null) === $action && ($item25['reason'] ?? null) === $reason && (itemOf($r25['report'], 2)['action'] ?? null) === 'create', "{$n} \">\" (a source of about " . round(5 * $n / 1e6, 2) . " MB): {$action}" . ($reason === null ? '' : " ({$reason}, as before the parser's limit, not unconvertible)") . ': ' . json_encode([$item25['action'] ?? null, $item25['reason'] ?? null]));
}
$columns25 = static fn (int $n): string => '<p>前の文</p>' . str_repeat('<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">', $n) . '<p>深い所の文</p>' . str_repeat('</div><!-- /wp:column --></div><!-- /wp:columns -->', $n) . '<p>後ろの文</p>';
$height25 = static function (array $list) use (&$height25): int {
    $m = 0;
    foreach ($list as $node) {
        if ($node->type !== 'text' && $node->type !== 'comment') {
            $m = max($m, 1 + $height25($node->children ?? []));
        }
    }
    return $m;
};
foreach ([[30, 63, []], [31, 64, ['deep']]] as [$n, $levels, $kinds]) {
    [$db25, $api25] = $siteWithBlog('levels-' . $n);
    [$status, $r25] = (new WpImport($db25, $api25, $format, now: $now))->handle('POST', '/api/import', $send($export([$wp(1, 'post', $columns25($n))]), false), 'chief');
    $src25 = (string) $db25->query('SELECT draft_source FROM pages')->fetchColumn();
    $got25 = $src25 === '' ? 0 : $height25($format->parse($src25)->children);
    check($status === 200 && (itemOf($r25['report'] ?? ['items' => []], 1)['action'] ?? null) === 'create' && $got25 === $levels && str_contains($src25, '前の文') && str_contains($src25, '深い所の文') && str_contains($src25, '後ろの文') && kindsOf(itemOf($r25['report'], 1)) === $kinds, "{$n} columns in columns: made, {$levels} levels, no words lost" . ($kinds === [] ? '' : ', the outer columns taken off and said as deep') . ': ' . json_encode([$got25, kindsOf(itemOf($r25['report'] ?? ['items' => []], 1))]));
}
$db25 = $api25 = $r25 = null;
check(!str_contains((string) file_get_contents(__DIR__ . '/standalone-entry.php'), 'settings|theme|types|import'), 'the check and the import keep the server\'s time limit (only the writing lifts it)');

// Low 1: words after </html> or </body> in a post.
foreach (['top </html>' => '<p>BEFORE</p></html><p>AFTER</p>', 'top </body></html>' => '<p>BEFORE</p></body></html><p>AFTER</p>', 'custom HTML </html>' => "<!-- wp:html -->\n<p>BEFORE</p></html><p>AFTER</p>\n<!-- /wp:html -->", 'classic </body>' => "BEFORE\n\n</body>\n\nAFTER"] as $what => $content) {
    [$dbL, $apiL] = $siteWithBlog('after-html');
    [$status, $rL] = (new WpImport($dbL, $apiL, $format, now: $now))->handle('POST', '/api/import', $send($export([$wp(1, 'post', $content)]), false), 'chief');
    $srcL = (string) $dbL->query('SELECT draft_source FROM pages')->fetchColumn();
    check(str_contains($srcL, 'BEFORE') && str_contains($srcL, 'AFTER'), "{$what}: what comes after it is kept");
    $dbL = $apiL = null;
}

// Low 2: /404.html, /index.html and /top.html in WordPress.
[$db25, $api25] = $siteWithBlog('special');
[$status, $r25] = (new WpImport($db25, $api25, $format, now: $now))->handle('POST', '/api/import', $send($export([
    $wp(7, 'page', '<p>x</p>', ['link' => 'https://old.example.com/404.html']),
    $wp(8, 'page', '<p>y</p>', ['link' => 'https://old.example.com/top.html']),
    $wp(9, 'page', '<p>z</p>', ['link' => 'https://old.example.com/index.html']),
]), false), 'chief');
check(itemOf($r25['report'], 7)['path'] === 'page-7/index.html' && kindsOf(itemOf($r25['report'], 7)) === ['path-changed'], '/404.html (the page for addresses not found): another address, said');
check(itemOf($r25['report'], 8)['id'] !== 'top' && itemOf($r25['report'], 8)['path'] === 'top.html', '/top.html never takes the top page\'s id');
check(itemOf($r25['report'], 9)['id'] === 'top' && kindsOf(itemOf($r25['report'], 9)) === ['became-top'], '/index.html becomes the top page, said so');
[$status, $made404] = $api25->handle('POST', '/api/pages/part-404/load', json_encode(['initialSource' => "<Text>見つかりません</Text>\n", 'meta' => ['title' => 'ページが見つかりません', 'path' => '404.html']]), $json);
check($status === 200, 'the site\'s page for addresses not found can be made after (' . $status . ' ' . json_encode($made404['reason'] ?? null) . ')');
$db25 = $api25 = null;

// Low 3: a picture's old address with "--", a line end and ">".
[$db26, $api26] = $siteWithBlog('comment');
[$status, $r26] = (new WpImport($db26, $api26, $format, now: $now))->handle('POST', '/api/import', $send($export([
    $wp(10, 'attachment', '', ['extra' => "<wp:attachment_url>https://old.example.com/a--\n>b.jpg</wp:attachment_url>"]),
    $wp(1, 'post', '<!-- wp:image --><figure class="wp-block-image"><img class="wp-image-10" src="x" alt="a"></figure><!-- /wp:image -->'),
]), false), 'chief');
$src26 = (string) $db26->query('SELECT draft_source FROM pages')->fetchColumn();
check(str_contains($src26, '<!-- WordPress の画像: https://old.example.com/a--%3Eb.jpg -->') && kindsOf(itemOf($r26['report'], 1)) === [], 'an address with "--", a line end and ">": its comment is kept, without "-->"');
$db26 = $api26 = null;

// Low 4: another file with the guid of a published (or scheduled) post does not give it its terms.
[$db27, , $dir27] = $siteWithBlog('terms-guard');
$api27 = new Api($db27, $dir27, $format, $renderer, $now, siteUrl: 'https://new.example.com/', blog: new Blog('合成のブログ', $format, $renderer, 'https://new.example.com/blog/'), site: new Site('合成の喫茶店', $schema), schedules: new Schedules($db27));
$imp27 = new WpImport($db27, $api27, $format, now: $now);
$cat = static fn (string $slug, string $name): string => '<category domain="category" nicename="' . $slug . '"><![CDATA[' . $name . ']]></category>';
$fileA = $export([$wp(1, 'post', '<p>a</p>', ['terms' => $cat('news', 'News')]), $wp(2, 'post', '<p>b</p>'), $wp(3, 'post', '<p>c</p>')]);
$fileB = $export([$wp(1, 'post', '<p>other</p>', ['terms' => $cat('spam', 'Spam')]), $wp(2, 'post', '<p>other</p>', ['terms' => $cat('spam', 'Spam')]), $wp(3, 'post', '<p>other</p>', ['terms' => $cat('spam', 'Spam')])]);
[, $r27] = $imp27->handle('POST', '/api/import', $send($fileA, false), 'chief');
[$p1, $p2, $p3] = [itemOf($r27['report'], 1)['id'], itemOf($r27['report'], 2)['id'], itemOf($r27['report'], 3)['id']];
$tax27 = $api27->taxonomy();
// Published without terms (taken off first), as one taken in before there were any.
$tax27->assign($p1, [], []);
$api27->handle('POST', '/api/pages/' . $p1 . '/publish', json_encode(['revision' => 0]), $json);
$before27 = (string) @file_get_contents($dir27 . '/blog/' . $p1 . '/index.html');
[$status] = $api27->handle('POST', '/api/pages/' . $p3 . '/schedule', json_encode(['revision' => 0, 'at' => '2027-01-05T10:00']), $json);
[, $checkB] = $imp27->handle('POST', '/api/import', $send($fileB, true), 'chief');
[, $rB] = $imp27->handle('POST', '/api/import', $send($fileB, false), 'chief');
$spam = array_column($tax27->all('category'), 'id', 'slug')['spam'] ?? -1;
check($status === 200 && $tax27->termsOf($p1)['categories'] === [] && $tax27->termsOf($p3)['categories'] === [] && $tax27->termsOf($p2)['categories'] === [$spam], 'another file with the guids of a published and a scheduled post gives them no terms; a draft still gets them');
check(kindsOf(itemOf($rB['report'], 1)) === ['terms-kept'] && kindsOf(itemOf($rB['report'], 3)) === ['terms-kept'] && kindsOf(itemOf($checkB['report'], 1)) === ['terms-kept'], 'said so on each, in the check too');
[, $rA] = $imp27->handle('POST', '/api/import', $send($fileA, false), 'chief');
$news = array_column($tax27->all('category'), 'id', 'slug')['news'] ?? -1;
$page27 = (string) @file_get_contents($dir27 . '/blog/' . $p1 . '/index.html');
check($tax27->termsOf($p1)['categories'] === [$news] && $rA['report']['terms']['result']['published'] === 1 && $rA['report']['terms']['result']['rebuilt'] === true, 'the same file again gives the published post its terms, and the site is written again');
check($before27 !== '' && !str_contains($before27, 'category/news/') && str_contains($page27, 'category/news/') && is_file($dir27 . '/blog/category/news/index.html'), 'its page links to its category now, whose list is written');
[, $run27] = $imp27->handle('GET', '/api/import/runs/' . $rA['run'], '', 'chief');
check(($run27['report']['terms']['result']['rebuilt'] ?? null) === true, 'the report kept says so too');
$db27 = $api27 = $imp27 = $tax27 = null;

// Medium 2: small files that grow while converting: reusable blocks referenced many times on three
// levels, a gallery of one long address many times, a large block referenced 200 times.
$growing = [
    'reusable blocks n³' => [$wp(11, 'wp_block', '<!-- wp:paragraph --><p>' . str_repeat('x', 1000) . '</p><!-- /wp:paragraph -->'), $wp(12, 'wp_block', str_repeat('<!-- wp:block {"ref":11} /-->', 60)), $wp(13, 'wp_block', str_repeat('<!-- wp:block {"ref":12} /-->', 60)), $wp(1, 'post', str_repeat('<!-- wp:block {"ref":13} /-->', 60))],
    'a gallery of one address' => [$wp(10, 'attachment', '', ['extra' => '<wp:attachment_url>https://old.example.com/' . str_repeat('a', 60_000) . '.jpg</wp:attachment_url>']), $wp(1, 'post', '[gallery ids="' . implode(',', array_fill(0, 2000, 10)) . '"]' . str_repeat('[gallery ids="10"]', 2000))],
    'a large block 200 times' => [$wp(11, 'wp_block', '<!-- wp:paragraph --><p>' . str_repeat('x ', 490_000) . '</p><!-- /wp:paragraph -->'), $wp(1, 'post', str_repeat('<!-- wp:block {"ref":11} /-->', 200))],
];
foreach ($growing as $what => $items) {
    [$dbG, $apiG] = $siteWithBlog('grow');
    [$status, $rG] = (new WpImport($dbG, $apiG, $format, now: $now))->handle('POST', '/api/import', $send($export($items), true), 'chief');
    $item = itemOf($rG['report'] ?? ['items' => []], 1);
    check($status === 200 && ($item['action'] ?? null) === 'skip' && ($item['reason'] ?? null) === 'too-big', "{$what}: the post is not made, said as too big when expanded (" . json_encode([$item['action'] ?? null, $item['reason'] ?? null]) . ')');
    $dbG = $apiG = null;
}

// ------------------------------------------------- part 16: categories and tags, what is left out and what is cut

$terms16 = static function (array $items, array $channel = []) use ($export, $wp): string {
    $xml = $export($items);
    return str_replace('<wp:base_blog_url>https://old.example.com</wp:base_blog_url>', '<wp:base_blog_url>https://old.example.com</wp:base_blog_url>' . implode('', $channel), $xml);
};
$wpCat = static fn (string $slug, string $name, string $parent = ''): string => '<wp:category><wp:category_nicename><![CDATA[' . $slug . ']]></wp:category_nicename><wp:category_parent><![CDATA[' . $parent . ']]></wp:category_parent><wp:cat_name><![CDATA[' . $name . ']]></wp:cat_name></wp:category>';
$wpTag = static fn (string $slug, string $name): string => '<wp:tag><wp:tag_slug><![CDATA[' . $slug . ']]></wp:tag_slug><wp:tag_name><![CDATA[' . $name . ']]></wp:tag_name></wp:tag>';
$on = static fn (string $domain, string $slug, string $name): string => '<category domain="' . $domain . '" nicename="' . $slug . '"><![CDATA[' . $name . ']]></category>';
/** Checks, then takes in; [check's result, import's result, report, Taxonomy]. */
$both16 = static function (string $xml, ?array $site = null) use ($siteWithBlog, $format, $now, $send): array {
    [$db, $api] = $site ?? $siteWithBlog('terms16');
    $imp = new WpImport($db, $api, $format, now: $now);
    [, $c] = $imp->handle('POST', '/api/import', $send($xml, true), 'chief');
    [, $r] = $imp->handle('POST', '/api/import', $send($xml, false), 'chief');
    return [$c['report']['terms']['result'] ?? null, $r['report']['terms']['result'] ?? null, $r['report'] ?? [], $api->taxonomy(), $db];
};

// WordPress's default category, as it comes: not made. Renamed, it is the site's own.
[$c, $r, , $tax, $dbT] = $both16($terms16([$wp(1, 'post', '<p>a</p>', ['terms' => $on('category', 'uncategorized', '未分類')])], [$wpCat('uncategorized', '未分類')]));
check($r['default'] === true && $r['posts'] === 0 && $termsTables($dbT) === 0 && $c === $r, 'WordPress\'s default category (未分類) is not made, and no table for it');
[$c, $r, , $tax] = $both16($terms16([$wp(1, 'post', '<p>a</p>', ['terms' => $on('category', 'uncategorized', 'お知らせ')])], [$wpCat('uncategorized', 'お知らせ')]));
check($r['default'] === false && array_column($tax->all('category'), 'slug') === ['uncategorized'] && $r['posts'] === 1 && $c === $r, 'renamed (お知らせ), it is made and given');

// A name over 80 characters is cut; a post's 25 categories and 60 tags are cut to 20 and 50, and only
// those it is given are made (2026-12-10).
$long = str_repeat('長', 100);
$many = '';
$channel = [$wpTag('long', $long)];
for ($i = 1; $i <= 25; $i++) {
    $many .= $on('category', "c{$i}", "カテゴリー{$i}");
    $channel[] = $wpCat("c{$i}", "カテゴリー{$i}");
}
for ($i = 1; $i <= 60; $i++) {
    $many .= $on('post_tag', "t{$i}", "タグ{$i}");
}
[$c, $r, $rep, $tax] = $both16($terms16([$wp(1, 'post', '<p>a</p>', ['terms' => $on('post_tag', 'long', $long) . $many])], $channel));
$given = $tax->termsOf(itemOf($rep, 1)['id']);
check($r['shortened'] === 1 && in_array(mb_substr($long, 0, 79) . '…', array_column($tax->all('tag'), 'name'), true), 'a name of 100 characters is made in 80 (the last one …)');
check(count($given['categories']) === 20 && count($given['tags']) === 50 && kindsOf(itemOf($rep, 1)) === ['terms-cut'] && $r['cut'] === 1 && $r['category']['made'] === 20 && $r['tag']['made'] === 50 && $r['unused'] === 5 + 11, 'a post gets 20 categories and 50 tags, said so; only those are made: ' . json_encode([count($given['categories']), count($given['tags']), $r['cut'], $r['unused']]));
check($c === $r, 'the check said the same');

// Past 2,000 tags (1,999 here already) the rest are left out, said by name; parents after their
// children, a name found under the same parent, a slug of %.. read back; the check says what the
// import does.
[$db16, $api16b] = $siteWithBlog('terms-limit');
$api16b->taxonomy()->create('category', 'Shop');
$shop = $api16b->taxonomy()->all('category')[0]['id'];
$api16b->taxonomy()->create('category', 'news', $shop);
$api16b->taxonomy()->create('tag', 'タグ0');
$db16->exec('BEGIN');
$addTag = $db16->prepare("INSERT INTO terms (kind, name, slug, parent, description) VALUES ('tag', ?, ?, NULL, '')");
for ($i = 1; $i <= 1998; $i++) {
    $addTag->execute(["既存のタグ{$i}", "here-{$i}"]);
}
$db16->exec('COMMIT');
$channel = [$wpCat('child', 'Child', 'parent'), $wpCat('parent', 'Parent'), $wpCat('shop', 'Shop'), $wpCat('old-news', 'NEWS', 'shop'), $wpCat('%e5%ba%97', '店')];
for ($i = 1; $i <= 2001; $i++) {
    $channel[] = $wpTag("tag-{$i}", "タグ{$i}");
}
[$c, $r, $rep, $tax] = $both16($terms16([$wp(1, 'post', '<p>a</p>', ['terms' => $on('category', 'child', 'Child') . $on('category', 'old-news', 'NEWS') . $on('category', '%e5%ba%97', '店') . $on('post_tag', 'tag-2001', 'タグ2001') . $on('post_tag', 'tag-1', 'タグ1')])], $channel), [$db16, $api16b]);
$cats = array_column($tax->all('category'), null, 'slug');
check($r['category'] === ['count' => 5, 'made' => 3, 'found' => 2] && ($cats['child']['parent'] ?? null) === ($cats['parent']['id'] ?? -1) && isset($cats[Taxonomy::slugFor('%e5%ba%97', '')]), 'a child before its parent is put under it; Shop and NEWS under it are found (by slug, by name): ' . json_encode($r['category']));
check($r['tag'] === ['count' => 2001, 'made' => 1, 'found' => 0] && $r['skippedCount'] === 1 && $r['skipped'] === [['kind' => 'tag', 'name' => 'タグ2001', 'reason' => 'too-many']] && count($tax->termsOf(itemOf($rep, 1)['id'])['tags']) === 1 && count($tax->all('tag')) === 2000, 'past 2,000 tags the rest are left out, said by name; a post is given those made: ' . json_encode([$r['tag'], $r['skipped']], JSON_UNESCAPED_UNICODE));
check(count($tax->termsOf(itemOf($rep, 1)['id'])['categories']) === 3, 'and its three categories, two of them found');
check($c === $r, 'the check said the same: ' . json_encode(array_intersect_key($c ?? [], ['category' => 1, 'tag' => 1, 'skippedCount' => 1])));
$db16 = $api16b = $tax = $dbT = null;

// The report kept stays within 2 MB, whatever the file is made of: here 1,500 categories with
// long descriptions, and a post naming 5,000 tags (one of 2.8 MB naming 30,000 ran PHP out of 128 MB).
$refs = '';
for ($i = 1; $i <= 5_000; $i++) {
    $refs .= $on('post_tag', "tag-{$i}", "タグ{$i}");
}
$channel = [];
for ($i = 1; $i <= 1_500; $i++) {
    $channel[] = str_replace('</wp:category>', '<wp:category_description><![CDATA[' . str_repeat('説', 1000) . ']]></wp:category_description></wp:category>', $wpCat("c{$i}", "カテゴリー{$i}"));
}
[$db16, $api16b] = $siteWithBlog('terms-report');
[$status, $big16] = (new WpImport($db16, $api16b, $format, now: $now))->handle('POST', '/api/import', $send($terms16([$wp(1, 'post', '<p>a</p>', ['terms' => $refs])], $channel), false), 'chief');
// The bytes counted here (SQLite's CAST(… AS BLOB) is not MySQL's).
$kept16 = max([0, ...array_map('strlen', $db16->query('SELECT report FROM wp_imports')->fetchAll(PDO::FETCH_COLUMN))]);
$res16 = $big16['report']['terms']['result'] ?? [];
check($status === 200 && $kept16 > 0 && $kept16 <= 2_000_000 && ($big16['report']['trimmed'] ?? false) === true && ($res16['category']['count'] ?? 0) === 1_500 && count($big16['report']['terms']['category']) === 200, 'a report of a file heavy in categories is kept within 2 MB, the names listed in part, the numbers whole (' . $kept16 . ' bytes)');
check(($big16['report']['counts']['create'] ?? 0) === 1 && ($res16['tag']['count'] ?? 0) === Wxr::MAX_ITEM_TERMS && ($res16['cut'] ?? 0) === 1 && count($api16b->taxonomy()->termsOf(itemOf($big16['report'], 1)['id'])['tags']) === 50, 'a post naming 5,000 tags: 100 are read, 50 given, counted as cut (its note is left out of a report this large)');
$db16 = $api16b = null;

// ------------------------------------------------- part 17: a frame of the site's own (rendering.md §7.2)

// An export whose frames point at the site's own paths, the editor's among them (where the site shares
// its origin, §8.1 B of standalone.md, a published Embed of /cms/editor/ framed the editor). The
// import embeds only YouTube and Google maps: these become no Embed, and each is said.
$frames = [
    1 => '<iframe src="/cms/editor/login.html" title="合成の枠"></iframe>',
    2 => '<p>前</p><iframe src="/../cms/editor/index.html"></iframe><p>後</p>',
    3 => '<iframe src="//big.example.com/cms/editor/"></iframe>',
    4 => '<iframe src="/editor/"></iframe>',
    5 => '[embed]/cms/editor/login.html[/embed]',
    6 => "<!-- wp:html -->\n<iframe src=\"/cms/api/ping\"></iframe>\n<!-- /wp:html -->",
    7 => "<!-- wp:html -->\n<div><iframe src=\"/_wge/analytics.js\"></iframe><p>合成の箱</p></div>\n<!-- /wp:html -->",
    8 => "<!-- wp:embed {\"url\":\"/cms/editor/\"} -->\n<figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\">\n/cms/editor/\n</div></figure>\n<!-- /wp:embed -->",
    9 => '<iframe src="https://www.youtube.com/embed/../../cms/editor/"></iframe>',
    10 => '<embed src="/cms/editor/index.html"><object data="/cms/editor/index.html"></object>',
    11 => '<iframe src="https://www.youtube.com/embed/abcdefghijk"></iframe><iframe src="https://www.google.com/maps/embed?pb=!1m2"></iframe>',
];
$framesXml = $head . implode('', array_map(static fn (int $id): string => $one($id, $frames[$id]), array_keys($frames))) . '</channel></rss>';
[$db17, $api17] = $siteWithBlog('frames');
[$status, $done17] = (new WpImport($db17, $api17, $format, now: $now))->handle('POST', '/api/import', $send($framesXml, false), 'chief');
$drafts17 = $db17->query('SELECT id, draft_source FROM pages')->fetchAll(PDO::FETCH_KEY_PAIR);
$made17 = [];
$embeds17 = [];
foreach (array_keys($frames) as $id) {
    $source = (string) ($drafts17[itemOf($done17['report'] ?? ['items' => []], $id)['id'] ?? ''] ?? '');
    $made17[$id] = $source;
    preg_match_all('/<Embed src="([^"]*)"/', $source, $m);
    $embeds17[$id] = $m[1];
}
check($status === 200 && ($done17['report']['counts']['create'] ?? 0) === count($frames) && !in_array('', $made17, true), 'an export of frames of the site\'s own: each post taken in as a draft');
$stray = array_filter(array_merge(...array_values($embeds17)), static fn (string $src): bool => !str_starts_with($src, 'https://www.youtube-nocookie.com/embed/') && !str_starts_with($src, 'https://www.google.com/maps/embed?') && !str_starts_with($src, 'https://maps.google.com/maps?'));
check($stray === [] && array_sum(array_map('count', array_slice($embeds17, 0, 10, true))) === 0, 'no frame of the site\'s own becomes an Embed (only YouTube and Google maps are embedded): ' . json_encode($stray));
check($embeds17[11] === ['https://www.youtube-nocookie.com/embed/abcdefghijk', 'https://www.google.com/maps/embed?pb=!1m2'], 'a video and a map in the same export are still embedded: ' . json_encode($embeds17[11]));
check(array_filter($made17, static fn (string $s): bool => str_contains($s, '<iframe') || str_contains($s, '_wge')) === [], 'nor does any stay as an <iframe> in an Html box, nor the reserved folder in any source');
$notes17 = array_map(static fn (int $id): array => kindsOf(itemOf($done17['report'] ?? ['items' => []], $id)), array_combine(array_keys($frames), array_keys($frames)));
// 6: custom HTML of a frame alone, left out as a script; 7: with words, an Html box, the frame dropped
// by its sanitizer; 8: an embed block reads only a whole address, so this one is words.
$expected17 = [1 => ['iframe'], 2 => ['iframe'], 3 => ['iframe'], 4 => ['iframe'], 5 => ['embed'], 6 => ['script'], 7 => ['html'], 8 => [], 9 => ['iframe'], 10 => ['script'], 11 => []];
check($notes17 === $expected17, 'each frame not taken in is said in the report, for someone to fix: ' . json_encode($notes17));
check(str_contains($made17[7], '合成の箱') && str_contains($made17[8], '<Text>/cms/editor/</Text>'), 'the Html box keeps its words, and the embed block\'s address is words: ' . json_encode([$made17[7], $made17[8]], JSON_UNESCAPED_UNICODE));
check(str_contains($made17[3], '<Link href="https://big.example.com/cms/editor/">') && str_contains($made17[9], '<Link href="https://www.youtube.com/embed/../../cms/editor/">') && !str_contains($made17[1], 'cms/editor'), 'a frame with a whole address is a link to it, one without nothing (only said)');
$db17 = $api17 = null;

// ------------------------------------------------- part 17: the second review, and what the screen walk found (2026-12-10)


// Item 2 of the coordinator: 450,000 "&" in a post (libxml 2.9 kept an error for each, PHP ran out of
// 128 MB and the answer was a 500 without a word), and 220,000 attributes said again.
[$code, $out] = $isolated('[$s, $r] = $check($export([$item(1, str_repeat("&", 450_000)), $item(2, "<p>next</p>"), $item(3, "<p " . str_repeat("a=1 ", 220_000) . ">x</p>")])); echo json_encode([$s, $reasons($r)]);', '128M');
check($code === 0 && json_decode($out, true) === [200, ['skip/too-long', 'create/', 'create/']], 'a post of 450,000 "&" (and one of 220,000 attributes said again) at 128 MB: answered, that post said as too long, the next made (libxml ' . LIBXML_DOTTED_VERSION . '): ' . $code . ' ' . substr($out, 0, 160));

// New medium: each post within its own limits, the file's together not: a reusable block of 0.5 MB
// twice in each of 40 posts, and galleries of 100 pictures of 2 KB addresses, 3 in each of 40 posts.
$fileBudget = <<<'PHP'
    $block = $item(9999, '<!-- wp:paragraph --><p>' . str_repeat('x ', 250_000) . '</p><!-- /wp:paragraph -->', 'wp_block');
    $posts = array_map(static fn (int $i): string => $item($i, '<!-- wp:block {"ref":9999} /--><!-- wp:block {"ref":9999} /-->'), range(1, 40));
    [$s1, $r1] = $check($export([$block, ...$posts]), false);
    $made1 = (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn();
    $bytes = (int) $db->query('SELECT SUM(LENGTH(CAST(draft_source AS BLOB))) FROM pages')->fetchColumn();
    [$s2, $r2] = $check($export([$block, ...$posts]), false);
    $made2 = (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn();
    $attachments = array_map(static fn (int $a): string => $item(10000 + $a, '', 'attachment', '<wp:attachment_url>https://old.example.com/' . str_repeat('a', 2000) . $a . '.jpg</wp:attachment_url>'), range(1, 100));
    $ids = implode(',', range(10001, 10100));
    $galleries = array_map(static fn (int $i): string => $item(500 + $i, str_repeat("[gallery ids=\"{$ids}\"]\n\n", 3)), range(1, 40));
    [$s3, $r3] = $check($export([...$attachments, ...$galleries]));
    echo json_encode([$s1, array_count_values($reasons($r1)), $made1, $bytes, WebGenEngine\Server\WpImport::sourceBudget((string) ini_get('memory_limit')), $s2, $made2, $s3, array_count_values($reasons($r3))]);
    PHP;
[$code, $out] = $isolated(str_replace('WebGenEngine\Server\WpImport::sourceBudget', 'method_exists(WebGenEngine\Server\WpImport::class, "sourceBudget") ? WebGenEngine\Server\WpImport::sourceBudget', str_replace('(string) ini_get(\'memory_limit\')), $s2', '(string) ini_get(\'memory_limit\')) : 0, $s2', $fileBudget)), '128M');
[$s1, $reasons1, $made1, $bytes1, $budget1, $s2, $made2, $s3, $reasons3] = json_decode($out, true) ?? array_fill(0, 9, null);
check($code === 0 && $s1 === 200 && $made1 > 0 && $made1 < 40 && ($reasons1['skip/too-big-file'] ?? 0) === 40 - $made1 && $bytes1 <= $budget1, 'a file whose posts together are too large: the first are made, the rest said as too large for one import (' . $code . ' ' . json_encode([$reasons1, $made1, $bytes1, $budget1]) . ')');
check($s2 === 200 && $made2 > $made1, 'and the same file again makes the next ones (' . json_encode([$made1, $made2]) . ')');
check($s3 === 200 && ($reasons3['skip/too-big-file'] ?? 0) > 0 && ($reasons3['create/'] ?? 0) > 0, 'galleries of long addresses the same (' . json_encode($reasons3) . ')');
check(method_exists(WpImport::class, 'sourceBudget') && WpImport::sourceBudget('128M') === 16 * 1048576 && WpImport::sourceBudget('-1') === 256 * 1048576 && WpImport::sourceBudget('4G') === 256 * 1048576, 'the sources one import keeps: an eighth of memory_limit, 256 MiB at most');

// Low 1: the report's fields fitReport did not cut (forms' titles, other taxonomies, custom fields).
[$code, $out] = $isolated(<<<'PHP'
    $long = static fn (int $i): string => 'x' . $i . str_repeat('y', 2048);
    $channel = '';
    for ($i = 0; $i < 1000; $i++) {
        $channel .= '<wp:term><wp:term_taxonomy>' . $long($i) . '</wp:term_taxonomy><wp:term_slug>s</wp:term_slug><wp:term_name>n</wp:term_name></wp:term>';
    }
    $items = [$item(1, '<p>a</p>', 'post', '<wp:postmeta><wp:meta_key>' . $long(-1) . '</wp:meta_key><wp:meta_value>v</wp:meta_value></wp:postmeta>')];
    for ($i = 0; $i < 1000; $i++) {
        $items[] = str_replace('<title>t' . (100 + $i) . '</title>', '<title>' . $long($i) . '</title>', $item(100 + $i, '', 'wpcf7_contact_form'));
    }
    $xml = str_replace('<wp:base_blog_url>', $channel . '<wp:base_blog_url>', $export($items));
    [$s, $r] = $check($xml, false);
    echo json_encode([$s, (int) $db->query('SELECT MAX(LENGTH(CAST(report AS BLOB))) FROM wp_imports')->fetchColumn(), $r['report']['counts']['create'] ?? null, count($r['report']['others']['forms'] ?? []), mb_strlen($r['report']['others']['forms'][0] ?? '')]);
    PHP, '256M');
[$s, $kept, $created, $forms, $formTitle] = json_decode($out, true) ?? array_fill(0, 5, null);
check($code === 0 && $s === 200 && $kept > 0 && $kept <= 2_000_000 && $created === 1 && $formTitle <= 200, 'a report of long names of forms, taxonomies and custom fields is kept within 2 MB, each name cut (' . $code . ' ' . json_encode([$kept, $forms, $formTitle]) . ')');
// A slug longer than WordPress makes (200 characters) is not read: neither listed nor made.
[$db17, $api17] = $siteWithBlog('long-slug');
$longSlug = str_repeat('a', 1000);
[, $r17] = (new WpImport($db17, $api17, $format, now: $now))->handle('POST', '/api/import', $send($terms16([$wp(1, 'post', '<p>a</p>', ['terms' => $on('category', $longSlug, 'Long') . $on('category', 'ok', 'OK')])], [$wpCat($longSlug, 'Long', $longSlug), $wpCat('ok', 'OK', $longSlug)]), false), 'chief');
check(array_column($r17['report']['terms']['category'] ?? [], 'slug') === ['ok'] && array_column($r17['report']['terms']['category'], 'parent') === [''] && array_column($api17->taxonomy()->all('category'), 'slug') === ['ok'], 'a slug of 1,000 characters is not read, as a category or a parent: ' . json_encode(array_map(static fn (array $t): array => [strlen($t['slug']), strlen($t['parent'])], $r17['report']['terms']['category'] ?? [])));
$db17 = $api17 = null;

// Low 2: a lone CR the sanitizer writes back in an attribute of an Html box: refused by the format,
// it sent the whole page to the slow way (one by one).
$content17 = new WpContent($format, WpContent::sanitizerFor($format), [], [], static fn (string $u): ?string => null, ['old.example.com'], 'https://old.example.com');
$made17 = $content17->page('CR', "<!-- wp:html --><p title=\"a&#13;b\">x</p><!-- /wp:html -->" . str_repeat('<hr>', 3000), 'narrow', null, 'https://old.example.com/?p=1', 1);
check(($made17['oneByOne'] ?? null) === false && str_contains($made17['source'], 'title="a') && !in_array('invalid', array_column($made17['notes'], 'kind'), true) && substr_count($made17['source'], '<Divider />') === 3000, 'a CR in an attribute of an Html box: the page goes in at once, nothing made words (' . json_encode(['oneByOne' => $made17['oneByOne'] ?? null, 'notes' => array_column($made17['notes'], 'kind')]) . ')');
// Columns deeper than the format reads still lose their outer columns (#99), the rest at once.
$deepColumns = str_repeat('<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">', 33) . '<p>deep</p>' . str_repeat('</div><!-- /wp:column --></div><!-- /wp:columns -->', 33) . str_repeat('<p>after</p>', 50);
$madeDeep = $content17->page('deep', $deepColumns, 'narrow', null, 'https://old.example.com/?p=2', 2);
check(str_contains($madeDeep['source'], 'deep') && substr_count($madeDeep['source'], 'after') === 50 && in_array('deep', array_column($madeDeep['notes'], 'kind'), true), 'columns past 64 levels: the outer ones taken off and said, all the words kept');

// Low 3: a page taken in before, named a post with a category by another file, and linked to.
[$db18, $api18] = $siteWithBlog('kind');
$imp18 = new WpImport($db18, $api18, $format, now: $now);
[, $r18] = $imp18->handle('POST', '/api/import', $send($export([$wp(5, 'page', '<p>会社案内</p>', ['link' => 'https://old.example.com/company/', 'guid' => 'https://old.example.com/?page_id=5'])]), false), 'chief');
$page18 = itemOf($r18['report'], 5)['id'];
[, $r18b] = $imp18->handle('POST', '/api/import', $send($export([
    $wp(5, 'post', '<p>x</p>', ['guid' => 'https://old.example.com/?page_id=5', 'terms' => $on('category', 'evil', '悪いカテゴリー')]),
    $wp(6, 'post', '<p><a href="https://old.example.com/?page_id=5">会社へ</a></p>', ['terms' => $on('category', 'news', 'お知らせ')]),
]), false), 'chief');
$source18 = (string) $db18->query("SELECT draft_source FROM pages WHERE id = '" . itemOf($r18b['report'], 6)['id'] . "'")->fetchColumn();
check($api18->taxonomy()->termsOf($page18) === ['categories' => [], 'tags' => []] && str_contains($source18, '<Link href="/company/">会社へ</Link>') && itemOf($r18b['report'], 5)['kind'] === 'page' && itemOf($r18b['report'], 5)['address'] === '/company/', 'a page taken in before stays a page: no category given, links to it go to its address: ' . json_encode([itemOf($r18b['report'], 5)['kind'] ?? null, itemOf($r18b['report'], 5)['address'] ?? null, preg_match('#<Link[^>]*>会社へ#', $source18, $m) === 1 ? $m[0] : null], JSON_UNESCAPED_UNICODE));
$db18 = $api18 = $imp18 = null;

// Low 4: a file listing 3,000 categories in one chain and 2,000 tags, one post naming the last
// category and one tag: only those and their parents are made, ten levels at most.
$channel = [];
for ($i = 0; $i < 3000; $i++) {
    $channel[] = $wpCat("c{$i}", "カテゴリー{$i}", $i > 0 ? 'c' . ($i - 1) : '');
}
for ($i = 0; $i < 2000; $i++) {
    $channel[] = $wpTag("t{$i}", "タグ{$i}");
}
[$c, $r, , $tax] = $both16($terms16([$wp(1, 'post', '<p>a</p>', ['terms' => $on('category', 'c2999', 'カテゴリー2999') . $on('post_tag', 't0', 'タグ0')])], $channel));
$depth17 = max(array_merge([0], array_column($tax?->all('category') ?? [], 'depth')));
check(count($tax?->all('category') ?? []) === 10 && $depth17 === 9 && count($tax->all('tag')) === 1 && ($r['category']['made'] ?? 0) === 10 && ($r['unused'] ?? 0) === 2990 + 1999 && $c === $r, 'of 3,000 categories in a chain and 2,000 tags, the post\'s category with 9 parents and its tag are made (' . json_encode([count($tax?->all('category') ?? []), $depth17, $r['unused'] ?? null]) . ')');
// Under categories already 8 deep, a file's chain of 5 more is cut to keep 10 levels.
[$db19, $api19] = $siteWithBlog('deep-terms');
$tax19 = $api19->taxonomy();
$tax19->import(array_map(static fn (int $i): array => ['name' => "既存{$i}", 'slug' => "e{$i}", 'parent' => $i > 0 ? 'e' . ($i - 1) : ''], range(0, 7)), []);
$chain19 = array_map(static fn (int $i): string => $wpCat("n{$i}", "新{$i}", $i > 0 ? 'n' . ($i - 1) : 'e7'), range(0, 4));
$both16($terms16([$wp(1, 'post', '<p>a</p>', ['terms' => $on('category', 'n4', '新4')])], $chain19), [$db19, $api19]);
check(max(array_column($tax19->all('category'), 'depth')) <= 9 && count($tax19->all('category')) === 13, 'under categories 8 levels deep, a chain of 5 more is cut to keep 10 levels (' . max(array_column($tax19->all('category'), 'depth')) . ')');
$db19 = $api19 = $tax19 = null;
// One import makes 500 of a kind at most: 11 posts of 50 tags each.
$posts20 = [];
for ($p = 0; $p < 11; $p++) {
    $tags20 = '';
    for ($i = 0; $i < 50; $i++) {
        $tags20 .= $on('post_tag', "p{$p}-t{$i}", "記事{$p}のタグ{$i}");
    }
    $posts20[] = $wp(100 + $p, 'post', '<p>a</p>', ['terms' => $tags20]);
}
[$c, $r, , $tax] = $both16($terms16($posts20));
check(count($tax?->all('tag') ?? []) === 500 && ($r['tag']['made'] ?? 0) === 500 && ($r['skippedCount'] ?? 0) === 50 && ($r['skipped'][0]['reason'] ?? '') === 'too-many-at-once' && $c === $r, 'one import makes 500 tags at most; the rest are said by name (' . json_encode([count($tax?->all('tag') ?? []), $r['skippedCount'] ?? null, $r['skipped'][0] ?? null], JSON_UNESCAPED_UNICODE) . ')');

// Low 5: a delimiter whose attributes hold "--" is not read, and what follows it is lost: said.
[$db21, $api21] = $siteWithBlog('unread');
[, $r21] = (new WpImport($db21, $api21, $format, now: $now))->handle('POST', '/api/import', $send($export([
    $wp(1, 'post', '<!-- wp:paragraph {"x":"--<!-- wp:html -->"} --><p>p</p><img src="//evil.example/a.png"><!-- /wp:html --><!-- /wp:paragraph -->'),
    $wp(2, 'post', '<!-- wp:paragraph --><p>ok</p><!-- /wp:paragraph -->'),
]), true), 'chief');
$unread = array_values(array_filter(itemOf($r21['report'], 1)['notes'] ?? [], static fn (array $n): bool => $n['kind'] === 'unread-block'));
check(count($unread) === 1 && str_contains($unread[0]['detail'], 'wp:paragraph') && kindsOf(itemOf($r21['report'], 2)) === [], 'a block delimiter not read is said, with where it is: ' . json_encode($unread[0]['detail'] ?? null, JSON_UNESCAPED_UNICODE));
$db21 = $api21 = null;

// Low 6: a post at the limit of elements ran 64 MB out: the limit follows memory_limit.
[$code, $out] = $isolated('[$s, $r] = $check($export([$item(1, str_repeat("a\n\n", 19_000)), $item(2, "<p>next</p>")])); echo json_encode([$s, $reasons($r)]);', '64M');
check($code === 0 && json_decode($out, true) === [200, ['skip/too-many', 'create/']], '19,000 paragraphs at 64 MB: answered, said as too many: ' . $code . ' ' . substr($out, 0, 160));
check(method_exists(WpContent::class, 'elementsFor') && WpContent::elementsFor('64M') < 19_000 && WpContent::elementsFor('128M') >= 5_000 && WpContent::elementsFor('-1') === 20_000 && WpContent::elementsFor('4G') === 20_000, 'the elements one page may have: from memory_limit, 20,000 at most');

// The mark at the end of what libxml reads never reaches a page, though libxml 2.9 reads "<!-->" as a
// comment left open (and takes the mark into it).
[$db23, $api23] = $siteWithBlog('mark');
(new WpImport($db23, $api23, $format, now: $now))->handle('POST', '/api/import', $send($export([
    $wp(1, 'post', '<!-- wp:html --><p>x<!--><!-- /wp:html -->'),
    $wp(2, 'post', '<pre>a<!-->'),
    $wp(3, 'post', '<dl><dt>a</dt><dd>b<!--></dd>'),
    $wp(4, 'post', '<p>a</p><table><tr><td colspan="2">b<!-->'),
]), false), 'chief');
$sources23 = implode("
", array_column($db23->query('SELECT draft_source FROM pages')->fetchAll(PDO::FETCH_ASSOC), 'draft_source'));
check(substr_count($sources23, '<Html>') === 4 && !str_contains($sources23, 'wge-end-'), 'no page holds the mark of the end of what libxml read');
$db23 = $api23 = null;

// The small point: a javascript: link hidden by "<!-->" (or not) in an Html box is said.
[$db22, $api22] = $siteWithBlog('js-link');
[, $r22] = (new WpImport($db22, $api22, $format, now: $now))->handle('POST', '/api/import', $send($export([
    $wp(1, 'post', "<!-- wp:html --><p>see</p><!--><a href=\"javascript:alert(1)\">j</a>--><!-- /wp:html -->"),
    $wp(2, 'post', "<!-- wp:html --><p><a title=\"t\" href=\" JaVaScRiPt:alert(2)\">k</a></p><!-- /wp:html -->"),
]), true), 'chief');
check(in_array('unsafe-link', kindsOf(itemOf($r22['report'], 1)), true) && in_array('unsafe-link', kindsOf(itemOf($r22['report'], 2)), true), 'a javascript: link in an Html box, hidden or not, is said as taken away: ' . json_encode([kindsOf(itemOf($r22['report'], 1)), kindsOf(itemOf($r22['report'], 2))]));
$db22 = $api22 = null;

// The screen walk: the words the server says (wording.md): インポート, 確認, the details after the sentence.
try {
    Wxr::fromString('');
    $said = '';
} catch (WxrError $e) {
    $said = $e->getMessage();
}
try {
    Wxr::fromString('<?xml version="1.0"?><rss><channel>');
    $broken = '';
} catch (WxrError $e) {
    $broken = $e->getMessage();
}
check(preg_match('/^ファイルの \d+ 行目 \d+ 文字目から先を読めませんでした。ファイルが途中で切れていないか確認してください（詳細: [^）]+）。$/u', $broken) === 1, 'a broken file: where, what to do, the details after (' . $broken . ')');
try {
    Wxr::fromString('<?xml version="1.0"?><!DOCTYPE rss><rss/>');
    $doctype = '';
} catch (WxrError $e) {
    $doctype = $e->getMessage();
}
check($doctype === 'このファイルは WordPress のエクスポートファイルとして読めません。WordPress の「ツール → エクスポート」でエクスポートしたファイルを選択してください（詳細: DOCTYPE があります）。', 'a file with a DOCTYPE: what to do, the details after (' . $doctype . ')');
// Every refusal of the file is shown as it is on the status line: each one a sentence that ends (third review, L4).
$ends = ['empty' => $said];
foreach (['not an rss' => '<html><body>合成</body></html>', 'no channel' => '<rss/>', 'a feed' => '<rss version="2.0"><channel><title>合成</title><item><title>合成</title></item></channel></rss>',
    'deep' => '<rss>' . str_repeat('<a>', 20) . str_repeat('</a>', 20) . '</rss>', 'too many' => '<rss xmlns:wp="http://wordpress.org/export/1.2/"><channel>' . str_repeat('<item><wp:post_type>post</wp:post_type></item>', Wxr::MAX_ITEMS + 1) . '</channel></rss>'] as $how => $xml) {
    try {
        Wxr::fromString($xml);
        $ends[$how] = '(read)';
    } catch (WxrError $e) {
        $ends[$how] = $e->getMessage();
    }
}
file_put_contents($tmp . '/blank.xml', "  \n");
foreach (['no file' => $tmp . '/no-such.xml', 'a blank file' => $tmp . '/blank.xml'] as $how => $path) {
    try {
        Wxr::fromFile($path);
        $ends[$how] = '(read)';
    } catch (WxrError $e) {
        $ends[$how] = $e->getMessage();
    }
}
check(count($ends) === 8 && str_contains($ends['too many'], '項目が多すぎます') && str_contains($ends['deep'], '入れ子') && str_contains($ends['a feed'], 'RSS') && array_filter($ends, static fn (string $m): bool => !str_ends_with($m, '。')) === [],'each refusal of the file ends with 「。」: ' . json_encode($ends, JSON_UNESCAPED_UNICODE));
preg_match_all("/'[^'\\n]*(?:取り込|固定ページ|箱（Html）|確かめ)[^'\\n]*'/u", implode("\n", array_map(static fn (string $m): string => "'{$m}'", $tableOf('ja'))) . "\n" . (string) file_get_contents(__DIR__ . '/WpImport.php') . (string) file_get_contents(__DIR__ . '/Wxr.php'), $old);
check($old[0] === [], 'the server says インポート, ページ, 「HTML」の部品 and 確認 (wording.md): ' . json_encode(array_slice($old[0], 0, 3), JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- part 18: the third review (2026-12-11)

// L2: a report too large to keep loses its list of pages, then its lists of names (fitReport), never
// its numbers: what is made is counted by kind too (counts.createPosts, createPages), for the screen
// to say it. The review's file: 9,000 other taxonomies named in 195 characters, and one post with a
// category and a tag (2.8 MB here, 3.1 MB in the review). The screen said 「作成するものはありません」
// and showed no category.
$channel18 = [$wpCat('news', 'お知らせ'), $wpTag('event', 'イベント')];
for ($i = 0; $i < 9_000; $i++) {
    $channel18[] = '<wp:term><wp:term_taxonomy>' . sprintf('tax%05d', $i) . str_repeat('z', 187) . '</wp:term_taxonomy><wp:term_slug>s</wp:term_slug><wp:term_name>n</wp:term_name></wp:term>';
}
$xml18 = $terms16([$wp(1, 'post', '<p>a</p>', ['terms' => $on('category', 'news', 'お知らせ') . $on('post_tag', 'event', 'イベント')])], $channel18);
[$db18, $api18] = $siteWithBlog('lists-dropped');
$imp18 = new WpImport($db18, $api18, $format, now: $now);
[$s18c, $check18] = $imp18->handle('POST', '/api/import', $send($xml18, true), 'chief');
[$s18, $done18] = $imp18->handle('POST', '/api/import', $send($xml18, false), 'chief');
check($s18c === 200 && $s18 === 200 && ($done18['report']['listsDropped'] ?? false) === true && ($check18['report']['listsDropped'] ?? false) === true && $done18['report']['items'] === [] && $done18['report']['terms']['category'] === [], 'the review\'s file: its report lists no page and no name (' . strlen($xml18) . ' bytes): ' . json_encode([$s18c, $s18, $done18['report']['listsDropped'] ?? null, count($done18['report']['items'] ?? [])]));
$counts18 = array_map(static fn (?array $c): array => [$c['create'] ?? null, $c['createPosts'] ?? null, $c['createPages'] ?? null], [$check18['report']['counts'] ?? null, $done18['report']['counts'] ?? null]);
check($counts18 === [[1, 1, 0], [1, 1, 0]], 'the check and the import count what is made by kind: one post, no page: ' . json_encode($counts18));
$res18 = $done18['report']['terms']['result'] ?? [];
check(($res18['posts'] ?? 0) === 1 && ($res18['category'] ?? null) === ['count' => 1, 'made' => 1, 'found' => 0] && ($res18['tag'] ?? null) === ['count' => 1, 'made' => 1, 'found' => 0], 'its categories and tags are said in numbers: ' . json_encode($res18));
[, $state18] = $imp18->handle('GET', '/api/import', '', 'chief');
[, $kept18] = $imp18->handle('GET', '/api/import/runs/' . ($done18['run'] ?? 0), '', 'chief');
check(($state18['runs'][0]['created'] ?? null) === 1 && ($kept18['report']['counts']['createPosts'] ?? null) === 1 && ($kept18['report']['listsDropped'] ?? false) === true, 'the past import says 1 made, and its report kept says which');
$db18 = $api18 = null;

// L4: the source's <!-- --> is said as 「<!-- --> のコメント」 where the report also counts the blog's comments (wording.md §3.6).
$skips18 = $inJa((new ReflectionClassConstant(WpImport::class, 'SKIPS'))->getValue());
check(str_contains($skips18['too-many'], '画像の元のアドレスを書いた <!-- --> のコメント') && !str_contains($skips18['too-many'], 'アドレスのコメント'), 'too many: the comments the pictures\' addresses are written in are 「<!-- --> のコメント」: ' . $skips18['too-many']);

// L7: every sentence of the import the screen shows ends with 「。」, as the export's refusals do
// (wording.md §3.6): the notes, why one is not made, the refusals.
$said18 = [];
foreach ($inJa([...WpContent::MESSAGES, ...WpImport::MESSAGES]) as $k => $m) {
    $said18["note {$k}"] = $m;
}
foreach ($skips18 as $k => $m) {
    $said18["skip {$k}"] = $m;
}
$refusals18 = array_filter($tableOf('ja'), static fn (string $k): bool => preg_match('/^import\.(?:refused|steps|limit|blocks|wxr)\./', $k) === 1 && $k !== 'import.refused.no-file', ARRAY_FILTER_USE_KEY);
foreach ($refusals18 as $k => $m) {
    $said18["refusal {$k}"] = $m;
}
$usable18 = new ReflectionMethod(WpImport::class, 'usable');
$said18['an edition'] = (string) $usable18->invoke($imp18, ['edition' => true, 'site' => true, 'blog' => true]);
$said18['no kind of site'] = (string) $usable18->invoke($imp18, ['edition' => false, 'site' => false, 'blog' => false]);
[, $empty18] = $imp18->handle('POST', '/api/import', '', 'chief');
$said18['too large'] = (string) ($empty18['message'] ?? '');
$open18 = array_filter($said18, static fn (string $m): bool => !str_ends_with($m, '。'));
check(count($refusals18) > 30 && $open18 === [], 'every sentence of the import the screen shows ends with 「。」 (' . count($said18) . ' of them): ' . json_encode(array_slice($open18, 0, 4), JSON_UNESCAPED_UNICODE));
$imp18 = null;

// ------------------------------------------------- part 19: an export split into files (content/links.json, §12.1)

// The migration plugin's synthetic export (P0, packages/source/fixtures/wp-export/): two WXR files and
// the table of where every item is. The second file's post 20 links to the first file's post 10
// (はじめての記事) and page 2 (会社概要). Read as they are, never written.
$p0 = $packages . '/source/fixtures/wp-export/content';
$wxr1 = (string) file_get_contents($p0 . '/wxr-001.xml');
$wxr2 = (string) file_get_contents($p0 . '/wxr-002.xml');
$links19 = json_decode((string) file_get_contents($p0 . '/links.json'), true, 512, JSON_THROW_ON_ERROR);
/** A site of pages and a blog that keeps redirects (redirects.md), as the site on its own has it. */
$shop19 = static function (string $name) use ($tmp, $format, $renderer, $schema, $now): array {
    $db = TestDb::open('sqlite::memory:');
    $api = new Api($db, $tmp . '/' . $name, $format, $renderer, $now, siteUrl: 'https://new.example.com/', blog: new Blog('合成のブログ', $format, $renderer, 'https://new.example.com/blog/'), site: new Site('合成の商店', $schema), redirects: new Redirects($db));
    return [$db, $api, new WpImport($db, $api, $format, now: $now)];
};
$sendL = static fn (string $xml, bool $dryRun, ?array $links, string $name = 'wxr.xml'): string => json_encode(['name' => $name, 'data' => base64_encode($xml), 'dryRun' => $dryRun] + ($links === null ? [] : ['links' => $links]));
$sourceOf = static fn (PDO $db, ?string $id): string => (string) $db->query('SELECT draft_source FROM pages WHERE id = ' . $db->quote((string) $id))->fetchColumn();
$idOf = static fn (array $done, int $wp): ?string => itemOf($done['report'] ?? ['items' => []], $wp)['id'] ?? null;

// Without the table (as before): the second file's links to the first file's post and page stay at the old site's addresses.
[$db19a, , $imp19a] = $shop19('split-alone');
[$s, $alone19] = $imp19a->handle('POST', '/api/import', $sendL($wxr2, false, null), 'chief');
$src19a = $sourceOf($db19a, $idOf($alone19, 20));
check($s === 200 && str_contains($src19a, '<Link href="https://shop.example.com/2026/12/hello/">はじめての記事</Link>') && in_array('old-link', kindsOf(itemOf($alone19['report'], 20)), true) && !isset($alone19['report']['links']), 'without the table, a link to another file\'s post stays the old site\'s, said; the report has no "links"');
[$db19a, $imp19a] = [null, null];

// In order (001, then 002), with the table: the second file's links go to the first file's pages, taken in before.
[$db19, $api19, $imp19] = $shop19('split-in-order');
[$s1c, $check19] = $imp19->handle('POST', '/api/import', $sendL($wxr1, true, $links19), 'chief');
[$s1, $one19] = $imp19->handle('POST', '/api/import', $sendL($wxr1, false, $links19, 'wxr-001.xml'), 'chief');
check($s1c === 200 && $s1 === 200 && $one19['report']['links'] === ['read' => 5, 'other' => 2, 'known' => 0, 'planned' => 2, 'none' => 0, 'used' => 0, 'usedPlanned' => 0, 'laterFiles' => []] && $check19['report']['links'] === $one19['report']['links'], 'the first file: of the table\'s 5 posts and pages, 2 are in the other file, yet to be made; the check says the same: ' . json_encode($one19['report']['links'] ?? null));
check($one19['report']['counts']['create'] === 3 && $one19['report']['counts']['createPosts'] === 1 && $one19['report']['counts']['createPages'] === 2, 'the first file makes its own: ' . json_encode($one19['report']['counts']));
[$s2, $two19] = $imp19->handle('POST', '/api/import', $sendL($wxr2, false, $links19, 'wxr-002.xml'), 'chief');
$hello19 = $idOf($one19, 10);
$src19 = $sourceOf($db19, $idOf($two19, 20));
check($s2 === 200 && str_contains($src19, '<Text><Link href="/blog/' . $hello19 . '/">はじめての記事</Link>の続きです。<Link href="/company/">会社概要</Link>もご覧ください。</Text>') && !in_array('old-link', kindsOf(itemOf($two19['report'], 20)), true), 'the second file\'s links go to the first file\'s post and page, taken in before: ' . $src19);
check($two19['report']['links'] === ['read' => 5, 'other' => 3, 'known' => 3, 'planned' => 0, 'none' => 0, 'used' => 2, 'usedPlanned' => 0, 'laterFiles' => []], 'and its report says so: 3 of the other file there already, 2 links to them: ' . json_encode($two19['report']['links'] ?? null));
[$db19, $api19, $imp19] = [null, null, null];

// The other way round (002, then 001): the links go where the first file will make its post and page,
// and the import of the first file makes them exactly there; their old addresses' redirects go to the same.
[$db19b, $api19b, $imp19b] = $shop19('split-reversed');
[$s2c, $twoCheck19b] = $imp19b->handle('POST', '/api/import', $sendL($wxr2, true, $links19), 'chief');
[$s2, $two19b] = $imp19b->handle('POST', '/api/import', $sendL($wxr2, false, $links19, 'wxr-002.xml'), 'chief');
check($s2c === 200 && $s2 === 200 && $two19b['report']['links'] === ['read' => 5, 'other' => 3, 'known' => 0, 'planned' => 3, 'none' => 0, 'used' => 2, 'usedPlanned' => 2, 'laterFiles' => [1]] && $twoCheck19b['report']['links'] === $two19b['report']['links'], 'the second file first: 2 links to posts and pages yet to be made, in file 1 (the check says the same): ' . json_encode($two19b['report']['links'] ?? null));
$src19b = $sourceOf($db19b, $idOf($two19b, 20));
preg_match('#<Link href="(/blog/[^"]+/)">はじめての記事</Link>#', $src19b, $planned19);
$afterTwo19 = (new Redirects($db19b))->all();
check(isset($afterTwo19['/2026/12/second/'], $afterTwo19['/2026/12/third/']) && !isset($afterTwo19['/2026/12/hello/']), 'no redirect is kept for what is yet to be made: the second file keeps its own posts\' only: ' . json_encode(array_keys($afterTwo19)));
[$s1, $one19b] = $imp19b->handle('POST', '/api/import', $sendL($wxr1, false, $links19, 'wxr-001.xml'), 'chief');
$hello19b = $idOf($one19b, 10);
check($s1 === 200 && ($planned19[1] ?? null) === '/blog/' . $hello19b . '/' && itemOf($one19b['report'], 10)['address'] === '/blog/' . $hello19b . '/' && str_contains($src19b, '<Link href="/company/">会社概要</Link>') && itemOf($one19b['report'], 2)['address'] === '/company/', 'then the first file makes the post and the page at the very addresses linked to: ' . json_encode([$planned19[1] ?? null, $hello19b]));
$redirects19b = (new Redirects($db19b))->all();
check(($redirects19b['/2026/12/hello/']['id'] ?? null) === $hello19b && ($redirects19b['/2026/12/second/']['id'] ?? null) === $idOf($two19b, 20), 'the redirect of the post\'s old address, made by its own file\'s import, leads to the same post as the links: ' . json_encode(array_map(static fn (array $r): string => $r['id'], $redirects19b)));
[$db19b, $api19b, $imp19b] = [null, null, null];

// From the first file to the second (made up here: the first file's post 10 links to post 21 of the second).
$wxr1to2 = str_replace('<p>冬は温かい飲み物をそろえています。</p>', '<p>冬は温かい飲み物をそろえています。<a href="https://shop.example.com/2026/12/third/#hours">年末年始</a>と<a href="https://shop.example.com/?p=20">2 つ目</a>。</p>', $wxr1);
[$db19c, , $imp19c] = $shop19('split-forward');
[, $one19c] = $imp19c->handle('POST', '/api/import', $sendL($wxr1to2, false, $links19, 'wxr-001.xml'), 'chief');
[, $two19c] = $imp19c->handle('POST', '/api/import', $sendL($wxr2, false, $links19, 'wxr-002.xml'), 'chief');
$src19c = $sourceOf($db19c, $idOf($one19c, 10));
check($wxr1to2 !== $wxr1 && str_contains($src19c, '<Link href="/blog/' . $idOf($two19c, 21) . '/#hours">年末年始</Link>と<Link href="/blog/' . $idOf($two19c, 20) . '/">2 つ目</Link>') && $one19c['report']['links']['usedPlanned'] === 2 && $one19c['report']['links']['laterFiles'] === [2], 'a link to a post of a later file (by its address and by ?p=) goes where that file then makes it, its "#" kept: ' . $src19c);
[$db19c, $imp19c] = [null, null];

// Where the address is taken already, no address is guessed: the link stays the old site's (said).
[$db19d, $api19d, $imp19d] = $shop19('split-taken');
$api19d->handle('POST', '/api/pages/kaisha/load', json_encode(['initialSource' => "<Text>前からのページ</Text>\n", 'meta' => ['title' => '前から', 'path' => 'company/index.html']]), $json);
[, $two19d] = $imp19d->handle('POST', '/api/import', $sendL($wxr2, false, $links19), 'chief');
$src19d = $sourceOf($db19d, $idOf($two19d, 20));
check(str_contains($src19d, '<Link href="https://shop.example.com/company/">会社概要</Link>') && str_contains($src19d, '<Link href="/blog/') && $two19d['report']['links']['none'] === 1 && $two19d['report']['links']['planned'] === 2 && in_array('old-link', kindsOf(itemOf($two19d['report'], 20)), true), 'a page of another file whose address is taken here: its links stay the old site\'s, said (it will be moved aside when made): ' . json_encode($two19d['report']['links']));
[$db19d, $api19d, $imp19d] = [null, null, null];

// The table is the sender's: checked again here. Its addresses are never taken as they are.
[$db19e, , $imp19e] = $shop19('split-checked');
$refused19 = static function (array $links) use ($imp19e, $sendL, $wxr2): array {
    [$status, $reply] = $imp19e->handle('POST', '/api/import', $sendL($wxr2, true, $links), 'chief');
    return [$status, $reply['reason'] ?? null, $reply['code'] ?? null, $reply['message'] ?? ''];
};
$bad19 = [
    'version' => ['version' => 2] + $links19,
    'base' => ['base' => 'javascript:alert(1)'] + $links19,
    'items' => ['items' => 'x'] + $links19,
    'items[0].link' => ['items' => [['link' => 'javascript:alert(1)'] + $links19['items'][0]]] + $links19,
    'items[1].id' => ['items' => [$links19['items'][0], $links19['items'][0]]] + $links19,
    'items[0].name' => ['items' => [['name' => str_repeat('a', 401)] + $links19['items'][0]]] + $links19,
    'items[0].file' => ['items' => [['file' => 0] + $links19['items'][0]]] + $links19,
];
$said19 = [];
foreach ($bad19 as $where => $links) {
    [$status, $reason, $code, $message] = $refused19($links);
    $said19[] = $message;
    check($status === 422 && $reason === 'import-invalid' && $code === 'links' && str_contains($message, '（詳細: ' . $where . '）'), "a table that is not one is refused, saying where ({$where}): {$status} {$message}");
}
[$status, $reason, $code, $message] = $refused19(['items' => array_map(static fn (int $i): array => ['id' => $i] + $links19['items'][0], range(1, WpImport::MAX_LINKS + 1))] + $links19);
check($status === 422 && $code === 'links' && str_contains($message, (string) WpImport::MAX_LINKS), 'more than ' . WpImport::MAX_LINKS . ' items are refused');
[$status, $reason, $code, $message] = $refused19(['base' => 'https://another.example.org'] + $links19);
$said19[] = $message;
check($status === 422 && $code === 'links-site', 'a table of another site is refused: ' . $message);
check(array_filter($said19, static fn (string $m): bool => !str_ends_with($m, '。')) === [], 'each refusal ends with 「。」 (wording.md §3.6)');
// An item made up to lead elsewhere: its address here is made as any page's (never its own words).
$forged19 = ['items' => [...$links19['items'], ['id' => 900, 'type' => 'page', 'status' => 'publish', 'guid' => 'https://shop.example.com/?page_id=900', 'link' => 'https://shop.example.com/%2e%2e/%2e%2e/etc/', 'date' => '', 'name' => '../x', 'parent' => 0, 'file' => 2]]] + $links19;
$wxr2forged = str_replace('もご覧ください。', 'もご覧ください。<a href="https://shop.example.com/%2e%2e/%2e%2e/etc/">ここ</a>', $wxr2);
[$status, $forged] = $imp19e->handle('POST', '/api/import', $sendL($wxr2forged, false, $forged19), 'chief');
check($status === 200 && str_contains($sourceOf($db19e, $idOf($forged, 20)), '<Link href="/page-900/">ここ</Link>'), 'an item whose address cannot be one here goes where any such page goes (page-<id>)');
[$db19e, $imp19e] = [null, null];
check(WpImport::readLinks($links19)['items'] === array_values(array_filter($links19['items'], static fn (array $i): bool => in_array($i['type'], ['post', 'page'], true))), 'of the table, the posts and pages are kept (pictures, reusable blocks, menus and forms are not links to anything made)');

// The command line: --links beside the file (in the site of part 13, where /company/ is taken already:
// the link to the post only).
[$code, $out, $err] = $runEntry(['--import-wxr', $p0 . '/wxr-002.xml', '--links', $p0 . '/links.json', '--dry-run']);
check($code === 0 && str_contains($out, 'would make 2 drafts') && str_contains($out, "1 links to the posts and pages of the export's other files go to their new addresses; 1 of them are not taken in yet (take in the files 1 too)"), '--import-wxr --links: the links to the other file are said (' . $code . ' ' . $out . $err . ')');
[$code, , $err] = $runEntry(['--import-wxr', $p0 . '/wxr-002.xml', '--links']);
check($code === 1 && str_contains($err, 'usage'), '--links without its file: the usage');
[$code, , $err] = $runEntry(['--import-wxr', $p0 . '/wxr-002.xml', '--links', $p0 . '/wxr-001.xml']);
check($code === 1 && str_contains($err, 'content/links.json'), '--links with a file that is not the table: refused (' . $err . ')');

// ------------------------------------------------- part 20: Yoast SEO's title for search results, and its data (plugins/yoast.json, §12.2)

// The P0 export keeps no title of Yoast's own: made up here, on post 10 (with a variable this import
// does not know), page 2 (one of its own) and page 5 (Yoast's template as it is).
$yoastTitle20 = static fn (string $title): string => '<wp:postmeta><wp:meta_key><![CDATA[_yoast_wpseo_title]]></wp:meta_key><wp:meta_value><![CDATA[' . $title . ']]></wp:meta_value></wp:postmeta>';
$wxr20 = str_replace(
    ['<wp:postmeta><wp:meta_key><![CDATA[_yoast_wpseo_metadesc]]>', '<wp:post_name><![CDATA[company]]></wp:post_name>', '<wp:post_name><![CDATA[top]]></wp:post_name>'],
    [$yoastTitle20('%%title%% %%sep%% %%primary_category%% %%sep%% %%sitename%%') . '<wp:postmeta><wp:meta_key><![CDATA[_yoast_wpseo_metadesc]]>', '<wp:post_name><![CDATA[company]]></wp:post_name>' . $yoastTitle20('会社の歩みと概要 %%sep%% %%sitename%%'), '<wp:post_name><![CDATA[top]]></wp:post_name>' . $yoastTitle20('%%title%% %%page%% %%sep%% %%sitename%%')],
    $wxr1,
);
check(substr_count($wxr20, '_yoast_wpseo_title') === 3 && (Wxr::fromString($wxr20)['items'][2]['meta']['_yoast_wpseo_title'] ?? null) === '%%title%% %%sep%% %%primary_category%% %%sep%% %%sitename%%', 'the title Yoast keeps for a post is read from its post meta');
$yoast20 = json_decode((string) file_get_contents($packages . '/source/fixtures/wp-export/plugins/yoast.json'), true, 512, JSON_THROW_ON_ERROR);
$withYoast20 = static fn (array $yoast): string => json_encode(['name' => 'wxr-001.xml', 'data' => base64_encode($wxr20), 'dryRun' => true, 'yoast' => $yoast]);
$noteOf20 = static fn (array $report, int $wp, string $kind): ?string => array_values(array_filter(itemOf($report, $wp)['notes'] ?? [], static fn (array $n): bool => $n['kind'] === $kind))[0]['detail'] ?? null;

// Without Yoast's data (the WXR alone): its variables are not filled, only said.
[$db20, , $imp20] = $shop19('yoast');
[$s, $plain20] = $imp20->handle('POST', '/api/import', $sendL($wxr20, true, null), 'chief');
$r20 = $plain20['report'] ?? [];
check($s === 200 && $noteOf20($r20, 10, 'yoast-title-variables') === '%%title%% %%sep%% %%primary_category%% %%sep%% %%sitename%%' && $noteOf20($r20, 2, 'yoast-title-variables') === '会社の歩みと概要 %%sep%% %%sitename%%' && $noteOf20($r20, 5, 'yoast-title-variables') !== null && in_array('yoast-variables', kindsOf(itemOf($r20, 10)), true) && !isset($r20['yoast']), 'without Yoast\'s data, a title of Yoast\'s with variables is said as it is, and the description\'s variables as before: ' . json_encode(array_map(static fn (int $wp): array => kindsOf(itemOf($r20, $wp)), [10, 2, 5])));

// With Yoast's data: what Yoast writes out where it has the post (the same id and kind), else its
// variables filled by its separator; said only where it is neither the page's title nor the template's.
$yoastA20 = $yoast20;
$yoastA20['posts'] = array_values(array_filter($yoast20['posts'], static fn (array $p): bool => !in_array($p['id'], [2, 5], true)));
$yoastA20['posts'][0]['title'] = 'はじめての記事 - お知らせ - 合成の商店';
[$s, $a20] = $imp20->handle('POST', '/api/import', $withYoast20($yoastA20), 'chief');
$r20 = $a20['report'] ?? [];
check($s === 200 && $noteOf20($r20, 10, 'yoast-title') === 'はじめての記事 - お知らせ - 合成の商店' && !in_array('yoast-variables', kindsOf(itemOf($r20, 10)), true), 'the post Yoast\'s data has: its title as Yoast writes it out, said; its description without variables: ' . json_encode(kindsOf(itemOf($r20, 10))));
check($noteOf20($r20, 2, 'yoast-title') === '会社の歩みと概要 - 合成の商店' && array_intersect(kindsOf(itemOf($r20, 5)), ['yoast-title', 'yoast-title-variables']) === [] && in_array('yoast-title-variables', kindsOf(itemOf($plain20['report'], 5)), true), 'a page it has not: the variables filled with its separator (sc-dash), said; one that is the template\'s, not said: ' . json_encode([kindsOf(itemOf($r20, 2)), kindsOf(itemOf($r20, 5))]));
check(($r20['yoast'] ?? null) === ['posts' => 3, 'used' => 1], 'the report says how many of Yoast\'s posts there were, and the pages they gave to: ' . json_encode($r20['yoast'] ?? null));
[$s, $done20] = $imp20->handle('POST', '/api/import', str_replace('"dryRun":true', '"dryRun":false', $withYoast20($yoastA20)), 'chief');
$meta20 = $db20->query('SELECT title, description FROM page_meta WHERE id = ' . $db20->quote((string) $idOf($done20, 10)))->fetch(PDO::FETCH_ASSOC);
check($s === 200 && $meta20 === ['title' => 'はじめての記事', 'description' => 'はじめての記事 のお知らせです。'], 'taken in: the page\'s title is WordPress\'s, its description Yoast\'s as it writes it out: ' . json_encode($meta20, JSON_UNESCAPED_UNICODE));
[$db20, $imp20] = [null, null];

// Yoast's data without the post: the description's variables filled too; a variable not known is left, and said.
[$db20b, , $imp20b] = $shop19('yoast-filled');
$yoastB20 = $yoast20;
$yoastB20['posts'] = array_values(array_filter($yoast20['posts'], static fn (array $p): bool => $p['id'] !== 10));
[$s, $b20] = $imp20b->handle('POST', '/api/import', str_replace('"dryRun":true', '"dryRun":false', $withYoast20($yoastB20)), 'chief');
$r20 = $b20['report'] ?? [];
$desc20 = $db20b->query('SELECT description FROM page_meta WHERE id = ' . $db20b->quote((string) $idOf($b20, 10)))->fetchColumn();
check($s === 200 && $noteOf20($r20, 10, 'yoast-title-variables') === 'はじめての記事 - %%primary_category%% - 合成の商店' && $desc20 === 'はじめての記事 のお知らせです。' && !in_array('yoast-variables', kindsOf(itemOf($r20, 10)), true), 'without its post, the variables are filled as Yoast\'s data says; one this import does not know is left and said: ' . json_encode([$noteOf20($r20, 10, 'yoast-title-variables'), $desc20], JSON_UNESCAPED_UNICODE));
// The same id of another kind is not the post's.
$yoastC20 = $yoast20;
$yoastC20['posts'][2]['type'] = 'page';
[, , $imp20d] = $shop19('yoast-kind');
[$s, $c20] = $imp20d->handle('POST', '/api/import', $withYoast20($yoastC20), 'chief');
$imp20d = null;
check($s === 200 && $yoastC20['posts'][2]['id'] === 10 && $noteOf20($c20['report'] ?? [], 10, 'yoast-title-variables') !== null && ($c20['report']['yoast']['used'] ?? null) === 2, 'Yoast\'s post of another kind (a page with the post\'s id) is not used for the post (its two pages are): ' . json_encode($c20['report']['yoast'] ?? null));
[$db20b, $imp20b] = [null, null];

// Yoast's data is the sender's: checked again here.
[$db20c, , $imp20c] = $shop19('yoast-checked');
$said20 = [];
foreach (['version' => ['version' => 2] + $yoast20, 'titles' => ['titles' => 'x'] + $yoast20, 'posts' => ['posts' => ['a' => 1]] + $yoast20, 'posts[0].title' => ['posts' => [['title' => 1] + $yoast20['posts'][0]]] + $yoast20, 'posts[1].id' => ['posts' => [$yoast20['posts'][0], $yoast20['posts'][0]]] + $yoast20, 'posts[0].noindex' => ['posts' => [['noindex' => 'no'] + $yoast20['posts'][0]]] + $yoast20] as $where => $yoast) {
    [$status, $reply] = $imp20c->handle('POST', '/api/import', $withYoast20($yoast), 'chief');
    $said20[] = (string) ($reply['message'] ?? '');
    check($status === 422 && ($reply['code'] ?? null) === 'yoast' && str_contains($reply['message'] ?? '', '（詳細: ' . $where . '）'), "Yoast's data that is not that is refused, saying where ({$where}): {$status}");
}
check(array_filter($said20, static fn (string $m): bool => !str_ends_with($m, '。')) === [], 'each refusal ends with 「。」');
[$db20c, $imp20c] = [null, null];

// The command line: --yoast (with --links, in any order).
file_put_contents($tmp . '/wxr-yoast.xml', $wxr20);
[$code, $out, $err] = $runEntry(['--import-wxr', $tmp . '/wxr-yoast.xml', '--dry-run', '--yoast', $packages . '/source/fixtures/wp-export/plugins/yoast.json', '--links', $p0 . '/links.json']);
check($code === 0 && str_contains($out, 'would make 3 drafts'), '--import-wxr --yoast --links (' . $code . ' ' . $out . $err . ')');
[$code, , $err] = $runEntry(['--import-wxr', $tmp . '/wxr-yoast.xml', '--yoast', $p0 . '/links.json']);
check($code === 1 && str_contains($err, 'plugins/yoast.json'), '--yoast with a file that is not Yoast\'s data: refused (' . $err . ')');

// ------------------------------------------------- part 21: block markup made components (/api/import/blocks, §12.3)

// A block widget of the P0 export (widgets.json's block-3), the front page's content and a post's (the
// WXR files'), and markup made up here. Converted before anything is taken in, then the files taken in:
// the components are those the import makes of the same content.
$widgets21 = json_decode((string) file_get_contents($packages . '/source/fixtures/wp-export/site/widgets.json'), true, 512, JSON_THROW_ON_ERROR);
$block21 = $widgets21['areas'][1]['widgets'][0]['settings']['content'];
$content21 = static function (string $xml, int $id): string {
    foreach (Wxr::fromString($xml)['items'] as $it) {
        if ($it['id'] === $id) {
            return $it['content'];
        }
    }
    return '';
};
[$db21, $api21, $imp21] = $shop19('blocks');
$tables21 = tablesOf($db21);
$blocks21 = static function (mixed $body) use ($imp21): array {
    [$status, $reply] = $imp21->handle('POST', '/api/import/blocks', is_string($body) ? $body : json_encode($body), 'chief');
    return [$status, $reply];
};
$byKey21 = static fn (array $reply): array => array_column($reply['items'] ?? [], null, 'key');
[$s, $r21] = $blocks21(['base' => 'https://shop.example.com/', 'links' => $links19, 'items' => [
    ['key' => 'widget block-3', 'markup' => $block21],
    ['key' => 'front', 'markup' => $content21($wxr1, 5)],
    ['key' => 'post 20', 'markup' => $content21($wxr2, 20)],
    ['key' => 'picture', 'markup' => "<!-- wp:heading {\"level\":1} -->\n<h1 class=\"wp-block-heading\">お知らせ</h1>\n<!-- /wp:heading -->\n\n<!-- wp:image -->\n<figure class=\"wp-block-image\"><a href=\"/company/\"><img src=\"/wp-content/uploads/2026/12/shop.jpg\" alt=\"店の外観\"/></a></figure>\n<!-- /wp:image -->"],
    ['key' => 'html', 'markup' => "<!-- wp:html -->\n<p onclick=\"steal()\">営業日</p><script>alert(1)</script>\n<!-- /wp:html -->"],
    ['key' => 'reusable', 'markup' => '<!-- wp:block {"ref":30} /-->'],
    ['key' => 'empty', 'markup' => ''],
]]);
$k21 = $byKey21($r21);
check($s === 200 && $r21['ok'] === true && array_column($r21['items'], 'key') === ['widget block-3', 'front', 'post 20', 'picture', 'html', 'reusable', 'empty'] && $r21['counts']['made'] === 7 && $r21['counts']['refused'] === 0, 'each piece converted, in the order sent: ' . json_encode($r21['counts'] ?? $r21));
check(($k21['widget block-3']['source'] ?? null) === "<Text>営業時間は 10 時から 18 時です。</Text>\n" && $k21['widget block-3']['notes'] === [] && $k21['widget block-3']['images'] === [], 'a block widget: its paragraph, at the top level, nothing to fix');
check(str_starts_with($k21['picture']['source'] ?? '', "<Heading level=\"2\">お知らせ</Heading>\n<!-- WordPress の画像: https://shop.example.com/wp-content/uploads/2026/12/shop.jpg -->\n<Image src=\"sample/photo.svg\" alt=\"店の外観\" href=\"/company/\" />") && kindsOf($k21['picture']) === ['heading1'] && $k21['picture']['imageCount'] === 1 && $k21['picture']['images'][0]['url'] === 'https://shop.example.com/wp-content/uploads/2026/12/shop.jpg', 'a picture: the placeholder photo, its old address above it (an address from the root read as the old site\'s), its link to a page yet to be made; a heading 1 becomes 2, said: ' . json_encode($k21['picture'] ?? null, JSON_UNESCAPED_UNICODE));
check(str_contains($k21['html']['source'] ?? '', '<Html><p>営業日</p></Html>') && !str_contains($k21['html']['source'] ?? '', 'onclick') && !str_contains($k21['html']['source'] ?? '', 'script') && in_array('html', kindsOf($k21['html']), true), 'custom HTML: sanitized into an Html box, said');
check(($k21['reusable']['source'] ?? null) === '' && kindsOf($k21['reusable']) === ['reusable-missing'] && ($k21['empty']['source'] ?? null) === '', 'a reusable block is not expanded (no WXR here: said); nothing, nothing');
check($r21['links'] === ['read' => 5, 'other' => 5, 'known' => 0, 'planned' => 5, 'none' => 0, 'used' => 3, 'usedPlanned' => 3, 'laterFiles' => [1]], 'with the table, links go where the export\'s posts and pages will be: ' . json_encode($r21['links'] ?? null));
check(tablesOf($db21) === $tables21 && (int) $db21->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 0, 'nothing is written, not even a table');
foreach ([[$wxr2, 'wxr-002.xml'], [$wxr1, 'wxr-001.xml']] as [$xml, $name]) {
    $imp21->handle('POST', '/api/import', $sendL($xml, false, $links19, $name), 'chief');
}
$after21 = $byKey21($blocks21(['base' => 'https://shop.example.com', 'links' => $links19, 'items' => [['key' => 'post 20', 'markup' => $content21($wxr2, 20)]]])[1]);
/** A page's blocks as the import made them: its Stack's, after its title (as JSON: the tree's props are objects). */
$madeBlocks21 = static function (string $id) use ($db21, $format): string {
    $tree = $format->toJSON($format->parse((string) $db21->query('SELECT draft_source FROM pages WHERE id = ' . $db21->quote($id))->fetchColumn()));
    return json_encode(array_slice($tree['children'][0]['children'][0]['children'], 1), JSON_UNESCAPED_UNICODE);
};
$fragment21 = static fn (string $source): string => json_encode($format->toJSON($format->parse($source))['children'], JSON_UNESCAPED_UNICODE);
check($fragment21($k21['front']['source']) === $madeBlocks21('top') && $madeBlocks21('top') !== '[]' && str_contains($k21['front']['source'], '<Button href="https://shop.example.com/contact/">お問い合わせ</Button>'), 'the front page\'s content: the same components as the import made of it: ' . $k21['front']['source']);
$post21 = (string) $db21->query("SELECT page FROM wp_import_items WHERE wp_id = 20")->fetchColumn();
check($fragment21($k21['post 20']['source']) === $madeBlocks21($post21) && $fragment21($after21['post 20']['source'] ?? '') === $madeBlocks21($post21) && str_contains($k21['post 20']['source'], '<Link href="/blog/'), 'a post\'s content with links to the other file: the same as the import made of it, before the files were taken in and after: ' . $k21['post 20']['source']);

// What is refused: the way, the body's shape, too many or too large, one piece that cannot be made.
check($imp21->handle('GET', '/api/import/blocks', '', 'chief')[0] === 405, 'GET: 405');
check($blocks21('')[0] === 413 && ($blocks21('')[1]['reason'] ?? null) === 'import-too-large', 'an empty body (past post_max_size): 413');
foreach (['not JSON' => 'x', 'no base' => ['items' => [['key' => 'a', 'markup' => '']]], 'a base that is no address' => ['base' => 'javascript:alert(1)', 'items' => [['key' => 'a', 'markup' => '']]], 'items not a list' => ['base' => 'https://shop.example.com', 'items' => ['a' => ['key' => 'a', 'markup' => '']]], 'no key' => ['base' => 'https://shop.example.com', 'items' => [['key' => '', 'markup' => '']]], 'markup not words' => ['base' => 'https://shop.example.com', 'items' => [['key' => 'a', 'markup' => 1]]]] as $what => $body) {
    check($blocks21($body)[0] === 400, "{$what}: 400");
}
[$s, $none21] = $blocks21(['base' => 'https://shop.example.com', 'items' => []]);
[$s2, $many21] = $blocks21(['base' => 'https://shop.example.com', 'items' => array_fill(0, WpImport::MAX_BLOCKS + 1, ['key' => 'a', 'markup' => ''])]);
check($s === 422 && $s2 === 422 && str_contains($many21['message'] ?? '', (string) WpImport::MAX_BLOCKS), 'none, or more than ' . WpImport::MAX_BLOCKS . ' pieces: 422');
[$s, $large21] = $blocks21(['base' => 'https://shop.example.com', 'items' => array_fill(0, 7, ['key' => 'a', 'markup' => str_repeat('a', 999_999)])]);
check($s === 413 && str_ends_with($large21['message'] ?? '', '。'), 'more than the screen may send of an export, together: 413 (' . ($large21['message'] ?? '') . ')');
[$s, $other21] = $blocks21(['base' => 'https://another.example.org', 'links' => $links19, 'items' => [['key' => 'a', 'markup' => '']]]);
check($s === 422 && ($other21['code'] ?? null) === 'links-site', 'a table of another site than the base: 422');
[$s, $bad21] = $blocks21(['base' => 'https://shop.example.com', 'links' => ['version' => 2] + $links19, 'items' => [['key' => 'a', 'markup' => '']]]);
check($s === 422 && ($bad21['code'] ?? null) === 'links', 'a table that is not one: 422');
$elements21 = WpContent::elementsFor((string) ini_get('memory_limit'));
[$s, $mixed21] = $blocks21(['base' => 'https://shop.example.com', 'items' => [
    ['key' => 'long', 'markup' => str_repeat('a', Wxr::MAX_CONTENT + 1)],
    ['key' => 'many', 'markup' => str_repeat('<p>x</p>', $elements21 + 1)],
    ['key' => 'after', 'markup' => '<p>あと</p>'],
]]);
$m21 = $byKey21($mixed21);
check($s === 200 && ($m21['long']['reason'] ?? null) === 'too-long' && ($m21['many']['reason'] ?? null) === 'too-many' && ($m21['after']['source'] ?? null) === "<Text>あと</Text>\n" && $mixed21['counts']['refused'] === 2, 'a piece too long or of too many elements is not made, saying why; the next one is: ' . json_encode(array_map(static fn (array $i): ?string => $i['reason'] ?? null, $m21)));
check(str_contains($m21['many']['message'] ?? '', number_format($elements21)), 'too many: the elements this server takes are said: ' . ($m21['many']['message'] ?? ''));
$refusals21 = $inJa((new ReflectionClassConstant(WpImport::class, 'BLOCK_REFUSALS'))->getValue());
check(count($refusals21) === 5 && array_filter($refusals21, static fn (string $m): bool => !str_ends_with($m, '。')) === [], 'why a piece is not converted, each a sentence that ends (wording.md §3.6)');
// A site that cannot take an export in cannot have its blocks converted either.
$edDb21 = TestDb::open('sqlite::memory:');
$edApi21 = new Api($edDb21, $tmp . '/blocks-edition', $format, $renderer, $now, site: new Site('合成の祭', $schema), edition: ['id' => 'y2026', 'label' => '2026', 'state' => 'live']);
[$s] = (new WpImport($edDb21, $edApi21, $format, now: $now))->handle('POST', '/api/import/blocks', json_encode(['base' => 'https://shop.example.com', 'items' => [['key' => 'a', 'markup' => '<p>a</p>']]]), 'chief');
check($s === 409, 'an edition: 409');
[$db21, $api21, $imp21, $edDb21, $edApi21] = [null, null, null, null, null];

// What a file or block markup comes with (the table of addresses, Yoast's data) is held beside it:
// within the same limit together (§12.1, §12.3). A table of 12,000 long names (about 7 MB), sent as
// the screen sends it to a PHP of 128M of its own (where post_max_size is PHP's default, 8M).
$bigLinks21 = static function (): string {
    $items = [];
    for ($i = 1000; $i < 13_000; $i++) {
        $items[] = '{"id":' . $i . ',"type":"post","status":"publish","guid":"https://old.example.com/?p=' . $i . '","link":"https://old.example.com/p' . $i . '/","date":"2026-12-01 10:00:00","name":"' . str_repeat('a', 400) . '","parent":0,"file":2}';
    }
    return '{"version":1,"base":"https://old.example.com","items":[' . implode(',', $items) . ']}';
};
[$code21, $out21] = $isolated(<<<'PHP'
    $items = [];
    for ($i = 1000; $i < 13_000; $i++) {
        $items[] = '{"id":' . $i . ',"type":"post","status":"publish","guid":"https://old.example.com/?p=' . $i . '","link":"https://old.example.com/p' . $i . '/","date":"2026-12-01 10:00:00","name":"' . str_repeat('a', 400) . '","parent":0,"file":2}';
    }
    $links = '{"version":1,"base":"https://old.example.com","items":[' . implode(',', $items) . ']}';
    unset($items);
    $data = base64_encode($export([$item(1, '<p>x</p>')]));
    [$s1, $r1] = $imp->handle('POST', '/api/import', '{"name":"e.xml","data":"' . $data . '","dryRun":true,"links":' . $links . '}', 'chief');
    [$s2] = $imp->handle('POST', '/api/import', '{"name":"e.xml","data":"' . $data . '","dryRun":true,"links":{"version":1,"base":"https://old.example.com","items":[]}}', 'chief');
    [$s3, $r3] = $imp->handle('POST', '/api/import/blocks', '{"base":"https://old.example.com","items":[{"key":"a","markup":"<p>a</p>"}],"links":' . $links . '}', 'chief');
    echo json_encode([strlen($links), WebGenEngine\Server\WpImport::screenLimit((string) ini_get('post_max_size'), (string) ini_get('memory_limit')), $s1, $r1['reason'] ?? null, $r1['message'] ?? '', $s2, $s3, $r3['reason'] ?? null, memory_get_peak_usage(true)], JSON_UNESCAPED_UNICODE);
    PHP, '128M');
$size21 = json_decode($out21, true) ?? [];
check($code21 === 0 && ($size21[0] ?? 0) > ($size21[1] ?? PHP_INT_MAX) && ($size21[2] ?? null) === 413 && ($size21[3] ?? null) === 'import-too-large' && str_contains($size21[4] ?? '', '--links') && str_ends_with($size21[4] ?? '', '。') && ($size21[5] ?? null) === 200, 'a file within the limit, too large with its table of addresses: 413, answered at 128M; with a small table: 200 (' . $code21 . ' ' . $out21 . ')');
check(($size21[6] ?? null) === 413 && ($size21[7] ?? null) === 'import-too-large', 'block markup with that table: 413');
file_put_contents($tmp . '/big-links.json', $bigLinks21());
// At 128M, as the screen's test above (the command line's own limit comes from memory_limit).
[$code, , $err] = $runEntry(['--import-wxr', $p0 . '/wxr-002.xml', '--links', $tmp . '/big-links.json', '--dry-run'], ['memory_limit' => '128M']);
check($code === 1 && str_contains($err, '合わせて大きすぎます'), 'the command line: the file and the table beside it, within its limit together (' . $err . ')');
unlink($tmp . '/big-links.json');

// ------------------------------------------------- part 22: Contact Form 7's forms put in the pages (forms, wp-plugin-data.md §2.5, §2.10)

// The forms the browser's core makes of the P0 export's cf7.json and of the hand-made one
// (fixtures/cf7/import.json; cf7-core.test.mjs checks it is toImport's own output): 50 「お問い合わせ」
// (hash a1b2c3d, contact), 101 (0a1b2c3, all-tags), 102 (1b2c3d4, contact-2), 103 (2c3d4e5, no-labels),
// 104 (no hash, wrapped); and one made up here whose words link to a page of the export.
$forms22 = json_decode((string) file_get_contents($packages . '/source/fixtures/cf7/import.json'), true, 512, JSON_THROW_ON_ERROR);
$withLink22 = ['id' => 90, 'hash' => null, 'title' => 'リンクつき', 'name' => 'with-link', 'source' => "<Form name=\"with-link\" aria-label=\"リンクつき\">\n  <Text><Link href=\"https://old.example.com/?page_id=12\">プライバシー</Link>をお読みください。</Text>\n  <Field type=\"text\" name=\"your-name\" label=\"お名前\" />\n  <Submit>送信</Submit>\n</Form>\n"];
$all22 = [...$forms22, $withLink22];
/** One of the fixture's forms again, under another id, hash, title and name. */
$like22 = static fn (int $id, ?string $hash, string $title, string $name): array => ['id' => $id, 'hash' => $hash, 'title' => $title, 'name' => $name, 'source' => str_replace('<Form name="contact" aria-label="お問い合わせ">', '<Form name="' . $name . '" aria-label="' . $title . '">', $forms22[0]['source'])];
$sendF = static fn (string $xml, bool $dryRun, mixed $forms, string $name = 'export.xml'): string => json_encode(['name' => $name, 'data' => base64_encode($xml), 'dryRun' => $dryRun, 'forms' => $forms]);
$cf7Block = static fn (int $id, string $hash, string $title): string => '<!-- wp:contact-form-7/contact-form-selector {"id":' . $id . ',"hash":"' . $hash . '","title":"' . $title . '"} -->' . "\n" . '<div class="wp-block-contact-form-7-contact-form-selector">[contact-form-7 id="' . $hash . '" title="' . $title . '"]</div>' . "\n" . '<!-- /wp:contact-form-7/contact-form-selector -->';
$hasForms22 = class_exists(WebGenEngine\Server\ImportForms::class) && defined(WpContent::class . '::FORM_MESSAGES');
check($hasForms22, 'the server takes the forms of Contact Form 7 (ImportForms, WpContent::FORM_MESSAGES)');

// Where they are put (§2.5): the block of Contact Form 7, the shortcode's block, a paragraph of the
// block editor and a line of the classic editor that are the shortcode alone. Not: one amid words, one
// not found, the old [contact-form], an escaped [[…]], a sixth on a page. The same form twice on a page:
// the second named anew, past the names of the other forms (contact-2 is form 102's).
$xml22 = $export([
    $wp(11, 'page', "<!-- wp:paragraph -->\n<p>下のフォームからどうぞ。</p>\n<!-- /wp:paragraph -->\n\n" . $cf7Block(50, 'a1b2c3d', 'お問い合わせ'), ['title' => 'ブロック']),
    $wp(12, 'page', "<!-- wp:shortcode -->\n[contact-form-7 id=\"101\" title=\"全部の欄\"]\n<!-- /wp:shortcode -->\n\n<!-- wp:paragraph -->\n<p>[contact-form-7 id=\"0000000\" title=\"囲む形と知らないタグ\"]</p>\n<!-- /wp:paragraph -->", ['title' => 'ショートコードのブロック']),
    $wp(13, 'page', "お問い合わせは下のフォームから。\n[contact-form-7 id=\"1b2c3d4\" title=\"旧形式のフォーム\"]\n\n[contact-form-7 id=\"999\" title=\"無いフォーム\"]\n\n文の途中の [contact-form-7 id=\"2c3d4e5\"] はそのまま。\n\n[contact-form 1 \"古い形式\"]\n\n[[contact-form-7 id=\"a1b2c3d\"]]", ['title' => '旧エディタ']),
    $wp(14, 'page', implode("\n\n", array_map(static fn (string $id): string => '[contact-form-7 id="' . $id . '"]', ['a1b2c3d', 'a1b2c3d', '0a1b2c3', '1b2c3d4', '2c3d4e5', '104'])), ['title' => '6 つのフォーム']),
    $wp(15, 'page', "<!-- wp:shortcode -->\n[contact-form-7 id=\"90\"]\n<!-- /wp:shortcode -->", ['title' => 'リンク']),
    $wp(16, 'post', '<p>フォームの無い記事。</p>'),
]);
[$db22, $api22] = $siteWithBlog('cf7');
$tables22 = tablesOf($db22);
$imp22 = new WpImport($db22, $api22, $format, now: $now);
[$s22c, $check22] = $imp22->handle('POST', '/api/import', $sendF($xml22, true, $all22), 'chief');
check($s22c === 200 && tablesOf($db22) === $tables22, 'the check with the forms: 200, nothing written, not even a table: ' . json_encode([$s22c, $check22['reason'] ?? null, $check22['message'] ?? null], JSON_UNESCAPED_UNICODE));
[$s22, $done22] = $imp22->handle('POST', '/api/import', $sendF($xml22, false, $all22), 'chief');
$r22 = $done22['report'] ?? ['items' => []];
$src22 = static fn (int $wpId): string => (string) $db22->query('SELECT draft_source FROM pages WHERE id = ' . $db22->quote((string) (itemOf($r22, $wpId)['id'] ?? '')))->fetchColumn();
$formsOf22 = static function (string $source): array {
    preg_match_all('#<Form name="([a-z0-9-]+)"#', $source, $m);
    return $m[1];
};
check($s22 === 200 && ($r22['counts']['create'] ?? null) === 6, 'taken in with the forms: ' . json_encode([$s22, $done22['reason'] ?? null, $done22['message'] ?? null], JSON_UNESCAPED_UNICODE));
$read22 = true;
foreach ([11, 12, 13, 14, 15] as $wpId) {
    $read22 = $read22 && $src22($wpId) !== '' && $format->serializeCanonical($format->parse($src22($wpId))) === $src22($wpId);
}
check($read22, 'each page with forms reads back as it was written (canonical)');
check(str_contains($src22(11), "    <Text>下のフォームからどうぞ。</Text>\n    <Form name=\"contact\" aria-label=\"お問い合わせ\">\n      <Field type=\"text\" name=\"your-name\" label=\"お名前\" required=\"true\" autocomplete=\"name\" />") && !str_contains($src22(11), 'contact-form-7') && kindsOf(itemOf($r22, 11)) === [], 'the block of Contact Form 7: the form, in the page\'s place, nothing said (no plugin\'s block): ' . json_encode(kindsOf(itemOf($r22, 11))));
check($formsOf22($src22(12)) === ['all-tags', 'wrapped'] && !str_contains($src22(12), 'contact-form-7') && kindsOf(itemOf($r22, 12)) === [], 'the shortcode\'s block (by the id) and a paragraph of the block editor (a hash-like id of none, then the title: the form without a hash): ' . json_encode($formsOf22($src22(12))));
check($formsOf22($src22(13)) === ['contact-2'] && str_contains($src22(13), "<Text>お問い合わせは下のフォームから。</Text>\n    <Form name=\"contact-2\"") && str_contains($src22(13), '<Text>[contact-form-7 id="999" title="無いフォーム"]</Text>') && str_contains($src22(13), '<Text>文の途中の [contact-form-7 id="2c3d4e5"] はそのまま。</Text>') && str_contains($src22(13), '<Text>[contact-form 1 "古い形式"]</Text>') && str_contains($src22(13), '<Text>[contact-form-7 id="a1b2c3d"]</Text>'), 'the classic editor: a line of its own is the form (the words before it kept); one not found, one amid words, the old shortcode and an escaped one stay words: ' . $src22(13));
check(kindsOf(itemOf($r22, 13)) === ['cf7-missing', 'cf7-inline', 'cf7-old'], 'and each is said: ' . json_encode(kindsOf(itemOf($r22, 13))));
check($formsOf22($src22(14)) === ['contact', 'contact-3', 'all-tags', 'contact-2', 'no-labels'] && str_contains($src22(14), '<Text>[contact-form-7 id="104"]</Text>') && kindsOf(itemOf($r22, 14)) === ['cf7-twice', 'cf7-limit'], 'five forms on a page at most, the sixth words; the same form twice: the second named past the others\' names (contact-2 is form 102\'s): ' . json_encode([$formsOf22($src22(14)), kindsOf(itemOf($r22, 14))]));
$twice22 = array_values(array_filter(itemOf($r22, 14)['notes'] ?? [], static fn (array $n): bool => $n['kind'] === 'cf7-twice'));
check(($twice22[0]['detail'] ?? null) === 'contact → contact-3', 'the second\'s name is said: ' . json_encode($twice22[0]['detail'] ?? null, JSON_UNESCAPED_UNICODE));
check(str_contains($src22(15), '<Text><Link href="/item-12/">プライバシー</Link>をお読みください。</Text>'), 'a link of the form to a page of the export goes to its new address, as the page\'s own links: ' . $src22(15));
$expected22 = [
    'sent' => 6, 'placed' => 10, 'notPlaced' => 2, 'missing' => 1,
    'items' => [
        ['id' => 50, 'title' => 'お問い合わせ', 'name' => 'contact', 'known' => false, 'placed' => 3, 'pages' => [['id' => 'item-11-index', 'title' => 'ブロック', 'name' => 'contact'], ['id' => 'item-14-index', 'title' => '6 つのフォーム', 'name' => 'contact'], ['id' => 'item-14-index', 'title' => '6 つのフォーム', 'name' => 'contact-3']], 'notPlaced' => 0, 'notPlacedPages' => []],
        ['id' => 101, 'title' => '全部の欄', 'name' => 'all-tags', 'known' => false, 'placed' => 2, 'pages' => [['id' => 'item-12-index', 'title' => 'ショートコードのブロック', 'name' => 'all-tags'], ['id' => 'item-14-index', 'title' => '6 つのフォーム', 'name' => 'all-tags']], 'notPlaced' => 0, 'notPlacedPages' => []],
        ['id' => 102, 'title' => '旧形式のフォーム', 'name' => 'contact-2', 'known' => false, 'placed' => 2, 'pages' => [['id' => 'item-13-index', 'title' => '旧エディタ', 'name' => 'contact-2'], ['id' => 'item-14-index', 'title' => '6 つのフォーム', 'name' => 'contact-2']], 'notPlaced' => 0, 'notPlacedPages' => []],
        ['id' => 103, 'title' => '見出しの無いフォーム', 'name' => 'no-labels', 'known' => false, 'placed' => 1, 'pages' => [['id' => 'item-14-index', 'title' => '6 つのフォーム', 'name' => 'no-labels']], 'notPlaced' => 1, 'notPlacedPages' => [['id' => 'item-13-index', 'title' => '旧エディタ', 'kind' => 'cf7-inline']]],
        ['id' => 104, 'title' => '囲む形と知らないタグ', 'name' => 'wrapped', 'known' => false, 'placed' => 1, 'pages' => [['id' => 'item-12-index', 'title' => 'ショートコードのブロック', 'name' => 'wrapped']], 'notPlaced' => 1, 'notPlacedPages' => [['id' => 'item-14-index', 'title' => '6 つのフォーム', 'kind' => 'cf7-limit']]],
        ['id' => 90, 'title' => 'リンクつき', 'name' => 'with-link', 'known' => false, 'placed' => 1, 'pages' => [['id' => 'item-15-index', 'title' => 'リンク', 'name' => 'with-link']], 'notPlaced' => 0, 'notPlacedPages' => []],
    ],
];
check(($r22['forms'] ?? null) === $expected22, 'the report says, by form, its name, where it was put and where not (§2.5): ' . json_encode($r22['forms'] ?? null, JSON_UNESCAPED_UNICODE));
check(($check22['report']['forms'] ?? null) === ($r22['forms'] ?? false), 'the check says the same');
check(!str_contains((string) json_encode($r22), '<Field') && !str_contains((string) $db22->query('SELECT report FROM wp_imports')->fetchColumn(), '<Field'), 'no form\'s source is in the report, nor in the one kept');
$recorded22 = in_array('wp_import_forms', tablesOf($db22), true) ? array_map(static fn (array $r): array => [(string) $r[0], (int) $r[1], (string) $r[2]], $db22->query('SELECT site, cf7, name FROM wp_import_forms ORDER BY cf7')->fetchAll(PDO::FETCH_NUM)) : null;
check($recorded22 === [['https://old.example.com', 50, 'contact'], ['https://old.example.com', 90, 'with-link'], ['https://old.example.com', 101, 'all-tags'], ['https://old.example.com', 102, 'contact-2'], ['https://old.example.com', 103, 'no-labels'], ['https://old.example.com', 104, 'wrapped']], 'each form put is remembered by the old site and its id, under its name (wp_import_forms): ' . json_encode($recorded22, JSON_UNESCAPED_UNICODE));
check(in_array('wp_import_forms', Backups::RESTORED, true) && !in_array('wp_import_forms', Backups::KEPT, true), 'a restore puts the names back with the pages (as wp_import_items)');

// Without the forms (as before): nothing is put, the shortcodes are said as shortcodes, the report has
// no "forms", no table; "forms": null is the same, byte for byte.
[$db22n, $api22n] = $siteWithBlog('cf7-none');
$imp22n = new WpImport($db22n, $api22n, $format, now: $now);
[$s, $none22] = $imp22n->handle('POST', '/api/import', $send($xml22, true), 'chief');
[, $null22] = $imp22n->handle('POST', '/api/import', $sendF($xml22, true, null), 'chief');
check($s === 200 && !isset($none22['report']['forms']) && kindsOf(itemOf($none22['report'], 11)) === ['plugin-block', 'shortcode'] && kindsOf(itemOf($none22['report'], 13)) === ['shortcode'] && kindsOf(itemOf($none22['report'], 14)) === ['shortcode'], 'without the forms: the block is a plugin\'s, its shortcode said as one, no "forms" in the report: ' . json_encode([kindsOf(itemOf($none22['report'], 11)), kindsOf(itemOf($none22['report'], 13))]));
check(json_encode($null22) === json_encode($none22), '"forms": null answers as no forms at all, byte for byte');
[, $plainDone22] = $imp22n->handle('POST', '/api/import', $send($xml22, false), 'chief');
check(!in_array('wp_import_forms', tablesOf($db22n), true) && str_contains((string) $db22n->query('SELECT draft_source FROM pages WHERE id = ' . $db22n->quote((string) (itemOf($plainDone22['report'] ?? ['items' => []], 14)['id'] ?? '')))->fetchColumn(), '<Text>[contact-form-7 id="a1b2c3d"]</Text>'), 'and taken in: the shortcodes stay words, no table');
// The forms sent, none put (a file without them): no table either.
[$db22e, $api22e] = $siteWithBlog('cf7-unused');
$tables22e = tablesOf($db22e);
[$s, $unused22] = (new WpImport($db22e, $api22e, $format, now: $now))->handle('POST', '/api/import', $sendF($export([$wp(1, 'post', '<p>a</p>')]), false, $all22), 'chief');
check($s === 200 && ($unused22['report']['forms']['placed'] ?? null) === 0 && ($unused22['report']['forms']['sent'] ?? null) === 6 && !in_array('wp_import_forms', tablesOf($db22e), true), 'the forms sent, none put: the report says so, and no table is made');
[$db22n, $api22n, $imp22n, $db22e, $api22e] = [null, null, null, null, null];

// Across the export's files, and taken in again: the same form keeps its name. A form already on the
// site named "contact": form 50 is "contact-3" from the first file on (past the site's and form 102's
// "contact-2", which keeps its own: the core's names are kept where the site has them free).
[$db22f, $api22f] = $siteWithBlog('cf7-files');
$api22f->handle('POST', '/api/pages/mine/load', json_encode(['initialSource' => "<Form name=\"contact\">\n  <Submit>送信</Submit>\n</Form>\n", 'meta' => ['title' => '前からのフォーム', 'path' => 'mine/index.html']]), $json);
$imp22f = new WpImport($db22f, $api22f, $format, now: $now);
$fileA22 = $export([$wp(21, 'page', '[contact-form-7 id="a1b2c3d"]', ['title' => 'A'])]);
$fileB22 = $export([$wp(22, 'page', '[contact-form-7 id="a1b2c3d" title="お問い合わせ"]', ['title' => 'B'])]);
$names22 = static fn (array $answer): array => array_column($answer['report']['forms']['items'] ?? [], 'name', 'id');
[, $a22] = $imp22f->handle('POST', '/api/import', $sendF($fileA22, false, $all22, 'wxr-001.xml'), 'chief');
$srcA22 = (string) $db22f->query('SELECT draft_source FROM pages WHERE id = ' . $db22f->quote((string) (itemOf($a22['report'] ?? ['items' => []], 21)['id'] ?? '')))->fetchColumn();
check($formsOf22($srcA22) === ['contact-3'] && ($names22($a22)[50] ?? null) === 'contact-3' && ($names22($a22)[102] ?? null) === 'contact-2', 'a name taken on the site already is not used: ' . json_encode($names22($a22)));
[, $b22] = $imp22f->handle('POST', '/api/import', $sendF($fileB22, false, $all22, 'wxr-002.xml'), 'chief');
$srcB22 = (string) $db22f->query('SELECT draft_source FROM pages WHERE id = ' . $db22f->quote((string) (itemOf($b22['report'] ?? ['items' => []], 22)['id'] ?? '')))->fetchColumn();
check($formsOf22($srcB22) === ['contact-3'] && ($b22['report']['forms']['items'][0]['known'] ?? null) === true && ($names22($b22)[102] ?? null) === 'contact-2', 'the next file: the same form, the same name (remembered), though its name is on a page now: ' . json_encode([$formsOf22($srcB22), $names22($b22)]));
[, $again22] = $imp22f->handle('POST', '/api/import', $sendF($fileA22, false, $all22, 'wxr-001.xml'), 'chief');
check(($again22['report']['counts']['exists'] ?? null) === 1 && ($again22['report']['forms']['items'][0] ?? null) === ['id' => 50, 'title' => 'お問い合わせ', 'name' => 'contact-3', 'known' => true, 'placed' => 0, 'pages' => [], 'notPlaced' => 0, 'notPlacedPages' => []], 'the first file again: its page is there already; the report still says the form\'s name, remembered: ' . json_encode($again22['report']['forms']['items'][0] ?? null, JSON_UNESCAPED_UNICODE));
check(in_array('wp_import_forms', tablesOf($db22f), true) && (int) $db22f->query('SELECT COUNT(*) FROM wp_import_forms')->fetchColumn() === 1, 'one form, remembered once');
[$db22f, $api22f, $imp22f] = [null, null, null];

// Nothing half done: a failure takes the names back with the pages (the table too). Another screen
// naming a form meanwhile (between the check of the names and the lock): 409, nothing made.
[$db22g, $api22g] = $siteWithBlog('cf7-failing');
$tables22g = tablesOf($db22g);
[$s] = (new WpImport($db22g, $api22g, $format, now: $now, testHook: static function (string $at): void {
    if ($at === 'write') {
        throw new RuntimeException('a failure after everything was written');
    }
}))->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
check($s === 500 && !in_array('wp_import_forms', tablesOf($db22g), true) && (int) $db22g->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 0, 'a failure: no page, no name remembered, no table: ' . $s);
[$s, $busy22] = (new WpImport($db22g, $api22g, $format, now: $now, testHook: static function (string $at) use ($api22g, $json): void {
    if ($at === 'planned') {
        $api22g->handle('POST', '/api/pages/meanwhile/load', json_encode(['initialSource' => "<Form name=\"contact\">\n  <Submit>送信</Submit>\n</Form>\n", 'meta' => ['title' => 'その間に', 'path' => 'meanwhile/index.html']]), $json);
    }
}))->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
check($s === 409 && ($busy22['reason'] ?? null) === 'import-busy' && (int) $db22g->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 1 && !in_array('wp_import_forms', tablesOf($db22g), true), 'a form named "contact" by another screen meanwhile: 409, nothing made: ' . json_encode([$s, $busy22['reason'] ?? null]));
[$db22g, $api22g] = [null, null];

// A box's own line (a group's words, a line break after); the block saved without its shortcode (its
// attributes); the block in a list's item, where only words go: its words kept, said, never lost.
[$db22k, $api22k] = $siteWithBlog('cf7-more');
[$s, $more22] = (new WpImport($db22k, $api22k, $format, now: $now))->handle('POST', '/api/import', $sendF($export([
    $wp(41, 'page', "<!-- wp:group -->\n<div class=\"wp-block-group\">[contact-form-7 id=\"a1b2c3d\"]<br>あとの文</div>\n<!-- /wp:group -->", ['title' => '箱']),
    $wp(42, 'page', '<!-- wp:contact-form-7/contact-form-selector {"id":101,"title":"全部の欄"} /-->', ['title' => '属性だけ']),
    $wp(43, 'page', "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>項目 " . $cf7Block(50, 'a1b2c3d', 'お問い合わせ') . "</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->", ['title' => 'リスト']),
]), false, $all22), 'chief');
$srcK22 = static fn (int $wpId): string => (string) $db22k->query('SELECT draft_source FROM pages WHERE id = ' . $db22k->quote((string) (itemOf($more22['report'] ?? ['items' => []], $wpId)['id'] ?? '')))->fetchColumn();
check($s === 200 && $formsOf22($srcK22(41)) === ['contact'] && str_contains($srcK22(41), "    </Form>\n    <Text>あとの文</Text>") && kindsOf(itemOf($more22['report'], 41)) === [], 'a line of its own in a box: the form, the words after it without the line break: ' . $srcK22(41));
check($formsOf22($srcK22(42)) === ['all-tags'] && kindsOf(itemOf($more22['report'], 42)) === [], 'the block without its shortcode: found by its attributes (its id)');
check($formsOf22($srcK22(43)) === [] && str_contains($srcK22(43), '<ListItem>項目 <Br />[contact-form-7 id="a1b2c3d" title="お問い合わせ"]</ListItem>') && kindsOf(itemOf($more22['report'], 43)) === ['cf7-inline'] && ($more22['report']['forms']['items'][0]['notPlacedPages'] ?? null) === [['id' => 'item-43-index', 'title' => 'リスト', 'kind' => 'cf7-inline']], 'the block in a list\'s item: its words stay, said as amid words, and the report says where: ' . $srcK22(43));
[$db22k, $api22k] = [null, null];

// A restore to before the import takes the names back with the pages (Backups::RESTORED); taken in
// again, the same names are made again. (A backup is a copy of SQLite's file, or on MySQL its
// tables' rows: mysql.md §4.2.)
{
    $kData22 = $tmp . '/cf7-restore-data';
    mkdir($kData22, 0775, true);
    $kdb22 = TestDb::open('sqlite:' . $kData22 . '/wge.sqlite');
    $kapi22 = new Api($kdb22, $tmp . '/cf7-restore-site', $format, $renderer, $now, siteUrl: 'https://new.example.com/', blog: new Blog('合成のブログ', $format, $renderer, 'https://new.example.com/blog/'), site: new Site('合成の喫茶店', $schema));
    $kbackups22 = new Backups($kdb22, $kData22, $tmp . '/cf7-restore-site', now: $now, deny: Htaccess::denyAll());
    $kapi22->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>前から</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]), $json);
    $klock22 = $kbackups22->lock();
    $kbefore22 = $kbackups22->take('manual');
    $kbackups22->unlock($klock22);
    $kimp22 = new WpImport($kdb22, $kapi22, $format, now: $now);
    $kimp22->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
    $kept22 = $count($kdb22, 'wp_import_forms');
    $kbackups22->restoreDatabase($kbefore22['id']);
    $restored22 = $count($kdb22, 'wp_import_forms');
    [, $kagain22] = $kimp22->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
    check($kept22 === 1 && $restored22 === 0 && ($kagain22['report']['forms']['items'][0]['known'] ?? null) === false && $count($kdb22, 'wp_import_forms') === 1 && $kdb22->query('SELECT name FROM wp_import_forms')->fetchColumn() === 'contact', 'a restore to before the import takes its forms\' names back; taken in again, made again: ' . json_encode([$kept22, $restored22]));
    [$kdb22, $kapi22, $kbackups22, $kimp22] = [null, null, null, null];
}

// A report too large to keep (part 18's file, with a form on its post): the forms' lists of pages go
// before the pages' list, their numbers stay.
[$db22r, $api22r] = $siteWithBlog('cf7-large-report');
[$s, $large22r] = (new WpImport($db22r, $api22r, $format, now: $now))->handle('POST', '/api/import', $sendF($terms16([$wp(1, 'post', "<p>[contact-form-7 id=\"a1b2c3d\"]</p>", ['terms' => $on('category', 'news', 'お知らせ')])], $channel18), true, $all22), 'chief');
check($s === 200 && ($large22r['report']['listsDropped'] ?? false) === true && ($large22r['report']['forms']['placed'] ?? null) === 1 && ($large22r['report']['forms']['items'][0]['placed'] ?? null) === 1 && ($large22r['report']['forms']['items'][0]['pages'] ?? null) === [], 'a report too large: the forms\' lists of pages go, their numbers stay: ' . json_encode($large22r['report']['forms']['items'][0] ?? null, JSON_UNESCAPED_UNICODE));
[$db22r, $api22r, $large22r] = [null, null, null];

// How a form is found (§2.5, as Contact Form 7 finds it): a hash-like id (7 or more hex digits, either
// case) by the start of a hash; then a number by the id; then the title. A form without a hash (the
// D2a question 1: taken, never found by a hash).
if ($hasForms22) {
    $list22 = WebGenEngine\Server\ImportForms::read([...$all22, $like22(1234567, null, 'E のフォーム', 'form-e'), $like22(70, '1234567abcdef0', 'F のフォーム', 'form-f'), $like22(80, 'fedcba98', '予約', 'form-g')], $format);
    $find22 = new WebGenEngine\Server\ImportForms($list22, [], [], []);
    $found22 = static fn (array $atts): ?int => $find22->find($atts)['id'] ?? null;
    $ways22 = [
        'the hash itself' => [['id' => 'a1b2c3d'], 50], 'the start of a hash' => [['id' => 'fedcba9'], 80], 'in upper case' => [['id' => 'FEDCBA9'], 80],
        'a hash before an id (1234567 is both)' => [['id' => '1234567'], 70], 'a number, no hash starting so' => [['id' => '01234567'], 1234567],
        'an id before the title' => [['id' => '80', 'title' => 'E のフォーム'], 80], 'the title' => [['title' => '予約'], 80],
        'a hash of none, then the title' => [['id' => '0000000', 'title' => '囲む形と知らないタグ'], 104],
        'six hex digits are no hash' => [['id' => 'a1b2c3'], null], 'a hash no form has' => [['id' => 'abcdef0'], null], 'no such id' => [['id' => '999'], null], 'nothing' => [[], null],
    ];
    foreach ($ways22 as $what => [$atts, $id]) {
        check($found22($atts) === $id, "found as Contact Form 7 finds it: {$what} (" . json_encode($found22($atts)) . ')');
    }
    // Names (as forms-core.mjs nameAmong, fixtures/cf7/names.json): taken on the site, remembered, a second on a page.
    foreach (json_decode((string) file_get_contents($packages . '/source/fixtures/cf7/names.json'), true, 512, JSON_THROW_ON_ERROR) as $c) {
        check(WebGenEngine\Server\ImportForms::nameAmong($c['base'], array_fill_keys($c['taken'], true)) === $c['name'], 'a name as the editor\'s nameAmong gives it: ' . json_encode($c));
    }
    // (Since §2.11: what is remembered with the pages it was put in, the names on the pages with theirs;
    // a copy of before it is told by its TypeError, not stopped by it.)
    try {
        // (Since §2.12: the record with the fields it was put with, [] when not known; the pages with each form's fields.)
        $named22 = new WebGenEngine\Server\ImportForms($list22, [50 => ['name' => 'kept', 'pages' => ['kept-page'], 'fields' => []]], ['contact' => ['mine' => ['x']], 'all-tags' => ['other' => ['y']], 'kept' => ['kept-page' => ['z']]], []);
        check(array_slice($named22->names(), 0, 3, true) === [50 => 'kept', 101 => 'all-tags-2', 102 => 'contact-2'] && $named22->another('kept', ['kept' => true]) === 'kept-2' && $find22->another('contact', ['contact' => true]) === 'contact-3', 'a remembered name is kept; a new one passes the names on the site; a second on a page passes every form\'s: ' . json_encode($named22->names()));
    } catch (TypeError $e) {
        check(false, 'the names remembered and on the pages, as §2.11 gives them: ' . $e->getMessage());
    }
}

// What the server takes (§5): only what toImport gives, checked again (the sender's). 422, saying where.
[$db22h, $api22h] = $siteWithBlog('cf7-refused');
$imp22h = new WpImport($db22h, $api22h, $format, now: $now);
$one22 = $forms22[0];
$source22 = $one22['source'];
$bad22 = [
    'forms' => 'x',
    'forms（200 個まで）' => array_map(static fn (int $i): array => ['id' => $i, 'name' => 'f-' . $i] + $one22, range(1, 201)),
    'forms[0]' => ['x'],
    'forms[0] ' => [$one22 + ['recipients' => ['someone@example.com']]],
    'forms[0].id' => [['id' => 0] + $one22],
    'forms[0].id ' => [['id' => '50'] + $one22],
    'forms[1].id' => [$one22, ['name' => 'other'] + $one22],
    'forms[0].hash' => [['hash' => 'abc12'] + $one22],
    'forms[0].hash ' => [['hash' => 'ABCDEF1'] + $one22],
    'forms[0].hash  ' => [['hash' => 'xyz1234'] + $one22],
    'forms[0].title' => [['title' => str_repeat('あ', 1001)] + $one22],
    'forms[0].name' => [['name' => 'Contact'] + $one22],
    'forms[1].name' => [$one22, ['id' => 51] + $one22],
    'forms[0].source' => [['source' => 1] + $one22],
    'forms[0].source ' => [['source' => '<Form name="contact"'] + $one22],
    'forms[0].source  ' => [['source' => $source22 . $source22] + $one22],
    'forms[0].source   ' => [['source' => "<Text>a</Text>\n"] + $one22],
    'forms[0].source    ' => [['source' => str_replace('<Submit>', "<!-- x -->\n  <Submit>", $source22)] + $one22],
    'forms[0].source     ' => [['source' => str_replace('name="contact"', 'name="other"', $source22)] + $one22],
    'forms[0].source      ' => [['source' => str_replace("  <Submit>送信</Submit>\n", '', $source22)] + $one22],
    'forms[0].source       ' => [['source' => str_replace('name="your-email"', 'name="your-name"', $source22)] + $one22],
    'forms[0].source        ' => [['source' => str_replace('<Form name="contact" aria-label="お問い合わせ">', '<Form  name="contact" aria-label="お問い合わせ">', $source22)] + $one22],
    'forms[0].source         ' => [['source' => str_replace('  <Submit>', implode('', array_map(static fn (int $i): string => "  <Field type=\"text\" name=\"f{$i}\" label=\"欄\" />\n", range(1, 27))) . '  <Submit>', $source22)] + $one22],
    'forms[0].source          ' => [['source' => str_replace('</Form>', "<Text><Html>x</Html></Text>\n</Form>", $source22)] + $one22],
    'forms[0].source           ' => [['source' => str_replace('メッセージ本文 (任意)', str_repeat('あ', 22_000), $source22)] + $one22],
];
$said22 = [];
foreach ($bad22 as $where => $forms) {
    [$status, $reply] = $imp22h->handle('POST', '/api/import', $sendF($fileA22, true, $forms), 'chief');
    $said22[] = (string) ($reply['message'] ?? '');
    check($status === 422 && ($reply['reason'] ?? null) === 'import-invalid' && ($reply['code'] ?? null) === 'forms' && str_contains($reply['message'] ?? '', '（詳細: ' . trim($where) . '）'), 'forms that are not what the core sends are refused, saying where (' . trim($where) . '): ' . json_encode([$status, $reply['code'] ?? null, $reply['message'] ?? null], JSON_UNESCAPED_UNICODE));
}
check(array_filter($said22, static fn (string $m): bool => !str_ends_with($m, '。')) === [], 'each refusal ends with 「。」');
// Too large with the file (§2.5): 413, saying --forms; without them the words are as before.
// Past MAX_BYTES (8 MiB), whatever this PHP's post_max_size and memory_limit make the screen's limit.
[$status, $large22] = $imp22h->handle('POST', '/api/import', $sendF($fileA22, true, [['source' => str_repeat('a', 9_000_000)] + $one22]), 'chief');
check($status === 413 && ($large22['reason'] ?? null) === 'import-too-large' && str_contains($large22['message'] ?? '', '--forms') && str_ends_with($large22['message'] ?? '', '。'), 'the file and its forms together past the screen\'s limit: 413 (' . ($large22['message'] ?? '') . ')');
[$status, $largeLinks22] = $imp22h->handle('POST', '/api/import', json_encode(['name' => 'e.xml', 'data' => base64_encode($fileA22), 'dryRun' => true, 'links' => ['version' => 1, 'base' => 'https://old.example.com', 'items' => [], 'pad' => str_repeat('a', 9_000_000)]]), 'chief');
check($status === 413 && !str_contains($largeLinks22['message'] ?? '--forms', '--forms'), 'without the forms, too large says what it said before');
[$db22h, $api22h, $imp22h] = [null, null, null];

// Block markup made components (T5): those are a part's (a widget, the header, the footer), where a
// form cannot be sent. Contact Form 7's forms there stay words, said (cf7-in-part).
[$db22t, $api22t] = $siteWithBlog('cf7-parts');
[$s, $t22] = (new WpImport($db22t, $api22t, $format, now: $now))->handle('POST', '/api/import/blocks', json_encode(['base' => 'https://old.example.com', 'items' => [
    ['key' => 'block', 'markup' => $cf7Block(50, 'a1b2c3d', 'お問い合わせ')],
    ['key' => 'alone', 'markup' => "<!-- wp:shortcode -->\n[contact-form-7 id=\"a1b2c3d\"]\n<!-- /wp:shortcode -->"],
    ['key' => 'amid', 'markup' => '<p>文の [contact-form-7 id="a1b2c3d"] 途中</p>'],
]]), 'chief');
$k22 = array_column($t22['items'] ?? [], null, 'key');
check($s === 200 && ($k22['block']['source'] ?? null) === "<Text>[contact-form-7 id=\"a1b2c3d\" title=\"お問い合わせ\"]</Text>\n" && kindsOf($k22['block'] ?? null) === ['cf7-in-part'] && kindsOf($k22['alone'] ?? null) === ['cf7-in-part'] && kindsOf($k22['amid'] ?? null) === ['cf7-in-part'] && str_contains($k22['alone']['source'] ?? '', '[contact-form-7 id="a1b2c3d"]'), 'in block markup (a part\'s): the forms stay words, said: ' . json_encode(array_map(static fn (array $i): array => kindsOf($i), $k22)));
[$db22t, $api22t] = [null, null];

// What the screen is told of each (D2c labels them): sentences of the screen's words.
$said22 = $hasForms22 ? $inJa(WpContent::FORM_MESSAGES) : [];
check(array_keys($said22) === ['cf7-inline', 'cf7-missing', 'cf7-limit', 'cf7-twice', 'cf7-old', 'cf7-in-part', 'cf7-moved', 'cf7-total'], 'the kinds of note of the forms (cf7-moved: §2.11, cf7-total: §2.12): ' . json_encode(array_keys($said22)));
$open22 = array_filter($said22, static fn (string $m): bool => !str_ends_with($m, '。') || preg_match('/足す|外す|外し|消す|確かめ|打つ|書き出|取り込|写す|写し|下見|中身/u', $m) === 1);
check($said22 !== [] && $open22 === [], 'each ends with 「。」, in the screen\'s words (wording.md): ' . json_encode($open22, JSON_UNESCAPED_UNICODE));

// The command line: --forms beside the file (toImport's output as a file; not in the export's zip).
file_put_contents($tmp . '/forms.json', json_encode($all22, JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/cf7-page.xml', $export([$wp(31, 'page', '[contact-form-7 id="a1b2c3d"]', ['title' => 'コマンドライン'])]));
[$code, $out, $err] = $runEntry(['--import-wxr', $tmp . '/cf7-page.xml', '--forms', $tmp . '/forms.json', '--dry-run']);
check($code === 0 && str_contains($out, 'would make 1 drafts') && str_contains($out, 'would put 1 of the 6 forms of Contact Form 7 in the pages (1 places)'), '--import-wxr --forms: the forms put are said (' . $code . ' ' . $out . $err . ')');
[$code, , $err] = $runEntry(['--import-wxr', $tmp . '/cf7-page.xml', '--forms']);
check($code === 1 && str_contains($err, 'usage') && str_contains($err, '--forms'), '--forms without its file: the usage');
[$code, , $err] = $runEntry(['--import-wxr', $tmp . '/cf7-page.xml', '--forms', $p0 . '/links.json']);
check($code === 1 && str_contains($err, 'Contact Form 7'), '--forms with a file that is not the forms: refused (' . $err . ')');
[$db22, $api22, $imp22] = [null, null, null];

// ------------------------------------------------- part 23: the security review of D2b (2026-12-11, wp-plugin-data.md §2.11)

$importForms23 = WebGenEngine\Server\ImportForms::class;
$maxParts23 = defined($importForms23 . '::MAX_PARTS') ? constant($importForms23 . '::MAX_PARTS') : null;
// Middle 1: the forms' trees were all kept to the end (a component of a form is some 670 bytes held):
// 32 forms the core makes of a body of "<p>a</p>" x 3,000 (3,002 components each, 1.8 MB) ran 128M
// out. A form is now at most MAX_PARTS components (the core's LIMITS.parts, the same number), kept as
// its words, its tree made when it is put. At 128M, as a server of the smallest memory_limit: 200
// forms of 999 components each put in 40 posts, then those 32 forms refused.
preg_match('/^\s*parts: ([0-9_]+),/m', (string) file_get_contents($packages . '/editor/cf7-core.mjs'), $coreParts23);
check($maxParts23 === 1000 && (int) str_replace('_', '', $coreParts23[1] ?? '0') === $maxParts23, 'a form is at most ' . json_encode($maxParts23) . ' components, as many as the core makes (cf7-core.mjs LIMITS.parts: ' . json_encode($coreParts23[1] ?? null) . ')');
[$code23, $out23] = $isolated(<<<'PHP'
    $text = str_repeat("  <Text>a</Text>\n", 997);
    $forms = [];
    for ($i = 1; $i <= 200; $i++) {
        $forms[] = ['id' => $i, 'hash' => null, 'title' => 't' . $i, 'name' => 'f-' . $i, 'source' => "<Form name=\"f-{$i}\">\n{$text}  <Submit>送信</Submit>\n</Form>\n"];
    }
    $items = [];
    for ($p = 1; $p <= 40; $p++) {
        $items[] = $item($p, implode("\n\n", array_map(static fn (int $k): string => '[contact-form-7 id="' . (($p - 1) * 5 + $k) . '"]', range(1, 5))));
    }
    $body = json_encode(['name' => 'e.xml', 'data' => base64_encode($export($items)), 'dryRun' => false, 'forms' => $forms]);
    $bytes = strlen($body);
    unset($forms, $items);
    [$s1, $r1] = $imp->handle('POST', '/api/import', $body, 'chief');
    unset($body);
    $peak1 = memory_get_peak_usage(true);
    $big = str_repeat("  <Text>a</Text>\n", 3_000);
    $bigForms = array_map(static fn (int $i): array => ['id' => $i, 'hash' => null, 'title' => 't', 'name' => 'g-' . $i, 'source' => "<Form name=\"g-{$i}\">\n{$big}  <Submit>送信</Submit>\n</Form>\n"], range(1, 32));
    [$s2, $r2] = $imp->handle('POST', '/api/import', json_encode(['name' => 'e.xml', 'data' => base64_encode($export([$item(900, '[contact-form-7 id="1"]')])), 'dryRun' => true, 'forms' => $bigForms]), 'chief');
    echo json_encode([$s1, $r1['reason'] ?? null, $r1['report']['forms']['placed'] ?? null, $s2, $r2['code'] ?? null, $r2['message'] ?? '', $peak1, memory_get_peak_usage(true), $bytes], JSON_UNESCAPED_UNICODE);
    PHP, '128M');
$mem23 = json_decode($out23, true) ?? [];
// (Since §2.12 one import puts 100,000 components at most: 100 of these 200 places.)
check($code23 === 0 && ($mem23[0] ?? null) === 200 && ($mem23[2] ?? null) === intdiv(100_000, 999), 'at 128M: 200 forms of 999 components each, put in 40 posts, taken in (' . $code23 . ' ' . substr($out23, 0, 300) . ')');
check(($mem23[3] ?? null) === 422 && ($mem23[4] ?? null) === 'forms' && str_contains($mem23[5] ?? '', '（詳細: forms[0].source）'), 'forms past the components a form may have: 422, before they are kept (' . json_encode(array_slice($mem23, 3, 3), JSON_UNESCAPED_UNICODE) . ')');
$one23 = $forms22[0];
$parts23 = static fn (int $texts): array => ['source' => str_replace("  <Submit>", str_repeat("  <Text>a</Text>\n", $texts) . "  <Submit>", $one23['source'])] + $one23;
[$db23, $api23] = $siteWithBlog('cf7-review');
$imp23 = new WpImport($db23, $api23, $format, now: $now);
// The fixture's form 50: Form, four Fields and a Submit (6); with 994 Texts, 1,000; with 995, past it.
[$s1, $r1] = $imp23->handle('POST', '/api/import', $sendF($fileA22, true, [$parts23(994)]), 'chief');
[$s2, $r2] = $imp23->handle('POST', '/api/import', $sendF($fileA22, true, [$parts23(995)]), 'chief');
check($s1 === 200 && $s2 === 422 && ($r2['code'] ?? null) === 'forms', 'a form of ' . json_encode($maxParts23) . ' components is taken, one more is refused: ' . json_encode([$s1, $s2]));

// Low 4: a Text of the form with a slot (a part's, publishing refuses it in a page: part-slot) is refused.
[$s, $r] = $imp23->handle('POST', '/api/import', $sendF($fileA22, true, [['source' => str_replace('  <Submit>', "  <Text slot=\"header\">s</Text>\n  <Submit>", $one23['source'])] + $one23]), 'chief');
check($s === 422 && ($r['code'] ?? null) === 'forms' && str_contains($r['message'] ?? '', '（詳細: forms[0].source）'), 'a Text with a slot: 422 (' . $s . ')');
$db23 = $api23 = $imp23 = null;

// Low 1: a name remembered is kept only while no other page has a form of that name. The admin
// renamed the imported form ("inquiry"), then made a "contact" of their own: the next file's form 50
// is given a new name (and the record follows it), never the same name as another page's form.
[$db23b, $api23b] = $siteWithBlog('cf7-renamed');
$imp23b = new WpImport($db23b, $api23b, $format, now: $now);
[, $a23] = $imp23b->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
$pageA23 = (string) (itemOf($a23['report'] ?? ['items' => []], 21)['id'] ?? '');
$draftA23 = (string) $db23b->query('SELECT draft_source FROM pages WHERE id = ' . $db23b->quote($pageA23))->fetchColumn();
[$sR23] = $api23b->handle('POST', '/api/pages/' . $pageA23 . '/draft', json_encode(['source' => str_replace('<Form name="contact"', '<Form name="inquiry"', $draftA23), 'baseRevision' => 0]), $json);
$api23b->handle('POST', '/api/pages/mine/load', json_encode(['initialSource' => "<Form name=\"contact\">\n  <Submit>送信</Submit>\n</Form>\n", 'meta' => ['title' => '自分のフォーム', 'path' => 'mine/index.html']]), $json);
[$s, $b23] = $imp23b->handle('POST', '/api/import', $sendF($fileB22, false, $all22), 'chief');
$byPage23 = [];
foreach ($db23b->query('SELECT id, draft_source FROM pages ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    foreach ($formsOf22((string) $r['draft_source']) as $name) {
        $byPage23[$name][] = (string) $r['id'];
    }
}
$item23 = $b23['report']['forms']['items'][0] ?? [];
check($sR23 === 200 && $s === 200 && ($item23['name'] ?? null) === 'contact-3' && ($item23['known'] ?? null) === false && ($item23['before'] ?? null) === 'contact' && count($byPage23['contact'] ?? []) === 1, 'a name remembered that another page has now is not given again: a new one, the one before said: ' . json_encode([$item23, $byPage23], JSON_UNESCAPED_UNICODE));
// (Its columns as §2.11 has them: a table of before, without "pages", is told, not stopped by.)
$columns23 = in_array('wp_import_forms', tablesOf($db23b), true) ? array_column($db23b->query('PRAGMA table_info(wp_import_forms)')->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
$row23 = in_array('pages', $columns23, true) ? $db23b->query('SELECT name, pages FROM wp_import_forms WHERE cf7 = 50')->fetchAll(PDO::FETCH_NUM) : [];
check(count($row23) === 1 && $row23[0][0] === 'contact-3' && json_decode((string) $row23[0][1], true) === [(string) (itemOf($b23['report'] ?? ['items' => []], 22)['id'] ?? '')], 'and the record follows the new name, with the page it is on: ' . json_encode($row23, JSON_UNESCAPED_UNICODE));
[$db23b, $api23b, $imp23b] = [null, null, null];

// Low 2: the old site is what the export says of itself: another export saying it is the same site,
// with a form 50 of another hash (or none), is another form: never given the name remembered.
[$db23c, $api23c] = $siteWithBlog('cf7-other-site');
$imp23c = new WpImport($db23c, $api23c, $format, now: $now);
$imp23c->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
$other23 = ['hash' => 'deadbee0', 'title' => '別のサイトのフォーム', 'source' => str_replace('name="your-subject" label="題名"', 'name="card" label="カード番号"', $one23['source'])] + $one23;
$elsewhere23 = static fn (int $wpId): string => $export([$wp($wpId, 'page', '[contact-form-7 id="50"]', ['title' => '別のサイト', 'guid' => 'https://other.example/?p=' . $wpId, 'link' => 'https://other.example/?p=' . $wpId])]);
[, $c23] = $imp23c->handle('POST', '/api/import', $sendF($elsewhere23(31), false, [$other23]), 'chief');
[, $d23] = $imp23c->handle('POST', '/api/import', $sendF($elsewhere23(32), false, [['hash' => null] + $other23]), 'chief');
$names23 = [$c23['report']['forms']['items'][0]['name'] ?? null, $c23['report']['forms']['items'][0]['known'] ?? null, $d23['report']['forms']['items'][0]['name'] ?? null, $d23['report']['forms']['items'][0]['known'] ?? null];
check($names23 === ['contact-2', false, 'contact-3', false], 'a form 50 of another hash, or of none, is another form: a name of its own: ' . json_encode($names23));
check(in_array('wp_import_forms', tablesOf($db23c), true) && (int) $db23c->query('SELECT COUNT(*) FROM wp_import_forms WHERE cf7 = 50')->fetchColumn() === 3, 'each remembered apart, by its hash');
[$db23c, $api23c, $imp23c] = [null, null, null];

// Low 3: the names the site's rules name (rules.json's on.form; a rule may be left for a form no page
// has now) and those of a version scheduled are not taken either.
$takesRules23 = in_array('ruleForms', array_map(static fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod(WpImport::class, '__construct'))->getParameters()), true);
check($takesRules23, 'the import is told the names the rules name (ruleForms)');
if ($takesRules23) {
    [$db23d, $api23d] = $siteWithBlog('cf7-rules');
    [, $e23] = (new WpImport($db23d, $api23d, $format, now: $now, ruleForms: static fn (): array => ['contact']))->handle('POST', '/api/import', $sendF($fileA22, true, $all22), 'chief');
    check(($e23['report']['forms']['items'][0]['name'] ?? null) === 'contact-3', 'a name a rule names is not given (its rule would run for the form): ' . json_encode($e23['report']['forms']['items'][0]['name'] ?? null));
    [$db23d, $api23d] = [null, null];
}
$db23e = TestDb::open('sqlite::memory:');
$api23e = new Api($db23e, $tmp . '/cf7-scheduled', $format, $renderer, $now, siteUrl: 'https://new.example.com/', blog: new Blog('合成のブログ', $format, $renderer, 'https://new.example.com/blog/'), site: new Site('合成の喫茶店', $schema), schedules: new Schedules($db23e));
$api23e->handle('POST', '/api/pages/sched/load', json_encode(['initialSource' => "<Text>a</Text>\n", 'meta' => ['title' => '予約', 'path' => 'sched/index.html']]), $json);
[$s1] = $api23e->handle('POST', '/api/pages/sched/draft', json_encode(['source' => "<Form name=\"contact\">\n  <Field type=\"text\" name=\"x\" label=\"x\" />\n  <Submit>送信</Submit>\n</Form>\n", 'baseRevision' => 0]), $json);
[$s2] = $api23e->handle('POST', '/api/pages/sched/schedule', json_encode(['revision' => 1, 'at' => '2027-01-10T10:00']), $json);
[$s3] = $api23e->handle('POST', '/api/pages/sched/draft', json_encode(['source' => "<Text>予約のあとの下書き</Text>\n", 'baseRevision' => 1]), $json);
[, $f23] = (new WpImport($db23e, $api23e, $format, now: $now))->handle('POST', '/api/import', $sendF($fileA22, true, $all22), 'chief');
check([$s1, $s2, $s3] === [200, 200, 200] && ($f23['report']['forms']['items'][0]['name'] ?? null) === 'contact-3', 'a name of a version scheduled is not given: ' . json_encode([$s1, $s2, $s3, $f23['report']['forms']['items'][0]['name'] ?? null]));
[$db23e, $api23e] = [null, null];
// The command line takes the rules from the data folder's rules.json.
file_put_contents($entryData . '/rules.json', json_encode(['version' => 1, 'rules' => [['id' => 'old-contact', 'label' => '前のフォームの通知', 'enabled' => true, 'on' => ['form' => 'contact'], 'do' => [['action' => 'notify', 'subject' => '前のフォームの件名']]]]], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/cf7-rules.xml', $export([$wp(33, 'page', '[contact-form-7 id="a1b2c3d"]', ['title' => '規則'])]));
[$code, $out, $err] = $runEntry(['--import-wxr', $tmp . '/cf7-rules.xml', '--forms', $tmp . '/forms.json']);
$edb23 = TestDb::open('sqlite:' . $entryData . '/wge.sqlite');
$cli23 = in_array('wp_import_forms', tablesOf($edb23), true) ? $edb23->query('SELECT name FROM wp_import_forms WHERE cf7 = 50')->fetchColumn() : null;
check($code === 0 && $cli23 === 'contact-3', 'the command line: a name the data folder\'s rules name is not given (' . $code . ' ' . json_encode($cli23) . ' ' . $err . ')');
$edb23 = null;
unlink($entryData . '/rules.json');

// Middle 2: the names of the site's forms were read under the import's lock by parsing every page
// with a form: 50 pages of two forms of 51 KB held it 2.78 s, 100 pages 8.3 s, and a message sent to
// a published form meanwhile was refused (error-busy, at SQLite's 5 s). They are read now from the
// sources without parsing them (ImportForms::namesInSource). 40 such pages here: the lock is held
// for well under a second (measured from the import's "planned" to its "write").
$scans23 = method_exists($importForms23, 'namesInSource');
check($scans23, 'the names of the site\'s forms are read without parsing the pages (namesInSource)');
if ($scans23) {
    $seen23 = [];
    WebGenEngine\Server\ImportForms::namesInSource("<Form name=\"a\" aria-label=\"x > y\">\n  <Submit>s</Submit>\n</Form>\n<Stack>\n  <Form aria-label=\"z\" name=\"c&#111;ntact\" />\n</Stack>\n<!-- <Form name=\"in-a-comment\"> \" -->\n<Html><Form name=\"in-html\"></Html>\n<Text>&lt;Form name=\"in-words\"&gt;</Text>\n", $seen23);
    check(array_keys($seen23) === ['a', 'contact'], 'every form\'s name, read as the parser reads it (an entity, a ">" in a value), none of a comment, an Html box or words: ' . json_encode(array_keys($seen23)));
    // Against the parser itself: values holding "<!--", "-->", "<Html>", "</Html>" and " name=" (the
    // parser takes them as words of the value) hide no form. Taking comments and boxes out before
    // reading the tags found only "x" here (the final review).
    $tricky23 = "<Form name=\"x\" aria-label=\"a <!-- b\">\n  <Submit>s</Submit>\n</Form>\n<Form name=\"hidden\">\n  <Submit>s</Submit>\n</Form>\n<Form name=\"y\" aria-label=\"c --> d <Html> e\">\n  <Submit>s</Submit>\n</Form>\n<Form aria-label=\"z name=\" name=\"z\">\n  <Submit>&lt;/Html&gt;</Submit>\n</Form>\n<!-- a comment -->\n<Html><Form name=\"in-html\"></Html>\n";
    $parsed23 = [];
    WebGenEngine\Server\ImportForms::namesIn($format->parse($tricky23), $parsed23);
    $scanned23 = [];
    WebGenEngine\Server\ImportForms::namesInSource($tricky23, $scanned23);
    check(array_keys($parsed23) === ['x', 'hidden', 'y', 'z'] && array_keys($scanned23) === array_keys($parsed23), 'the names read without parsing are the parser\'s, whatever the values hold: ' . json_encode([array_keys($parsed23), array_keys($scanned23)]));
}
[$db23l, $api23l] = $siteWithBlog('cf7-lock');
$bigForm23 = static fn (string $name): string => "<Form name=\"{$name}\">\n" . str_repeat("  <Text>a</Text>\n", 3_000) . "  <Submit>送信</Submit>\n</Form>\n";
for ($i = 1; $i <= 40; $i++) {
    $api23l->handle('POST', '/api/pages/big-' . $i . '/load', json_encode(['initialSource' => $bigForm23('a-' . $i) . $bigForm23('b-' . $i), 'meta' => ['title' => 'p' . $i, 'path' => 'big-' . $i . '/index.html']]), $json);
}
$times23 = [];
[$s] = (new WpImport($db23l, $api23l, $format, now: $now, testHook: static function (string $at) use (&$times23): void {
    $times23[$at] = microtime(true);
}))->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
$held23 = ($times23['write'] ?? 0.0) - ($times23['planned'] ?? 0.0);
check($s === 200 && (int) $db23l->query("SELECT COUNT(*) FROM pages WHERE id LIKE 'big-%'")->fetchColumn() === 40 && $held23 > 0 && $held23 < 1.0, sprintf('40 pages of two forms of 3,002 components on the site: the lock held %.2f s (%d)', $held23, $s));
[$db23l, $api23l] = [null, null];

// Low 5: a second on a page (cf7-twice) is named again under the lock too: another screen naming a
// form so meanwhile (here "contact-3", the second "contact"'s name): 409, nothing made.
[$db23r, $api23r] = $siteWithBlog('cf7-copy-race');
[$s, $race23] = (new WpImport($db23r, $api23r, $format, now: $now, testHook: static function (string $at) use ($api23r, $json): void {
    if ($at === 'planned') {
        $api23r->handle('POST', '/api/pages/meanwhile/load', json_encode(['initialSource' => "<Form name=\"contact-3\">\n  <Submit>送信</Submit>\n</Form>\n", 'meta' => ['title' => 'その間に', 'path' => 'meanwhile/index.html']]), $json);
    }
}))->handle('POST', '/api/import', $sendF($export([$wp(61, 'page', "[contact-form-7 id=\"a1b2c3d\"]\n\n[contact-form-7 id=\"a1b2c3d\"]", ['title' => '2 回'])]), false, $all22), 'chief');
check($s === 409 && ($race23['reason'] ?? null) === 'import-busy' && (int) $db23r->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 1, 'a form named as the second on a page by another screen meanwhile: 409, nothing made: ' . json_encode([$s, $race23['reason'] ?? null]));
[$db23r, $api23r] = [null, null];

// Information: a shortcode amid words too long for the reading of text() (its regex gives up at the
// JIT's stack: a title of 20,000 characters) is still said; one in a quote or in details, whose form
// is put after the box (the box takes no form), is said too.
[$db23g, $api23g] = $siteWithBlog('cf7-said');
[, $g23] = (new WpImport($db23g, $api23g, $format, now: $now))->handle('POST', '/api/import', $sendF($export([
    $wp(51, 'post', '<p>x [contact-form-7 id="a1b2c3d" title="' . str_repeat('a', 20_000) . '"] y</p>'),
    $wp(52, 'page', "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>開く</summary><!-- wp:paragraph -->\n<p>[contact-form-7 id=\"a1b2c3d\"]</p>\n<!-- /wp:paragraph --></details>\n<!-- /wp:details -->", ['title' => '折りたたみ']),
    $wp(53, 'page', "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>[contact-form-7 id=\"a1b2c3d\"]</p>\n<!-- /wp:paragraph --></blockquote>\n<!-- /wp:quote -->", ['title' => '引用']),
]), false, $all22), 'chief');
$src23 = static fn (int $wpId): string => (string) $db23g->query('SELECT draft_source FROM pages WHERE id = ' . $db23g->quote((string) (itemOf($g23['report'] ?? ['items' => []], $wpId)['id'] ?? '')))->fetchColumn();
check(kindsOf(itemOf($g23['report'] ?? ['items' => []], 51)) === ['cf7-inline'] && ($g23['report']['forms']['notPlaced'] ?? 0) + ($g23['report']['forms']['missing'] ?? 0) >= 1, 'a shortcode amid words too long to read is said all the same: ' . json_encode(kindsOf(itemOf($g23['report'] ?? ['items' => []], 51))));
// (A box left empty is written closed at once: <Details summary="開く" />.)
$inBox23 = static fn (string $src): bool => preg_match('#<(Quote|Details)\b[^>]*(?<!/)>(?:(?!</(?:Quote|Details)>).)*<Form#s', $src) === 1;
check(kindsOf(itemOf($g23['report'] ?? ['items' => []], 52)) === ['cf7-moved'] && kindsOf(itemOf($g23['report'] ?? ['items' => []], 53)) === ['cf7-moved'] && $formsOf22($src23(52)) === ['contact'] && $formsOf22($src23(53)) === ['contact'] && !$inBox23($src23(52)) && !$inBox23($src23(53)), 'a form in details or in a quote is put after it (the box takes no form), said: ' . json_encode([kindsOf(itemOf($g23['report'] ?? ['items' => []], 52)), kindsOf(itemOf($g23['report'] ?? ['items' => []], 53))]));
[$db23g, $api23g] = [null, null];

// ------------------------------------------------- part 24: the second review of D2b (2026-12-12, wp-plugin-data.md §2.12)

$importForms24 = WebGenEngine\Server\ImportForms::class;
// Low 6: the names read without parsing gave up silently past pcre.backtrack_limit (an Html box, a
// comment or a value of a million characters): a form after it was not seen. Said now (false), and
// the import reads such a page with the parser. A page of the editor's: an Html box of 1.2 MB, then
// a form "contact": form 50 is not given "contact".
$big24 = "<Form name=\"before\">\n  <Submit>s</Submit>\n</Form>\n<Html>" . str_repeat('<p>x</p>', 150_000) . "</Html>\n<Form name=\"after\">\n  <Submit>s</Submit>\n</Form>\n";
$read24 = [];
$whole24 = WebGenEngine\Server\ImportForms::namesInSource($big24, $read24);
check($whole24 === false, 'past what the reading takes, it says so (false), never a part as the whole: ' . json_encode([$whole24, array_keys($read24)]));
[$db24, $api24] = $siteWithBlog('cf7-big-page');
[$s24] = $api24->handle('POST', '/api/pages/big/load', json_encode(['initialSource' => str_replace(['<Form name="before">', '<Form name="after">'], ['<Form name="small">', '<Form name="contact">'], $big24), 'meta' => ['title' => '大きなページ', 'path' => 'big/index.html']]), $json);
[, $r24] = (new WpImport($db24, $api24, $format, now: $now))->handle('POST', '/api/import', $sendF($fileA22, true, $all22), 'chief');
check($s24 === 200 && ($r24['report']['forms']['items'][0]['name'] ?? null) === 'contact-3', 'a form after an Html box of 1.2 MB is seen (the page read with the parser): form 50 is "contact-3", not "contact": ' . json_encode([$s24, $r24['report']['forms']['items'][0]['name'] ?? null]));
[$db24, $api24] = [null, null];

// Low 7: forms of 1,000 components put five to a page made the check long (300 pages: 13.7 s, and it
// keeps the server's time limit). One import puts MAX_PLACED components at most; past it, the words
// stay, said (cf7-total). 125 places of forms of 999 components: 100 put, 25 left.
$maxPlaced24 = defined($importForms24 . '::MAX_PLACED') ? constant($importForms24 . '::MAX_PLACED') : null;
check($maxPlaced24 === 100_000 && str_contains(Words::in('ja')->t(WpContent::FORM_MESSAGES['cf7-total'] ?? ''), number_format($maxPlaced24)) && str_contains(Words::in('en')->t(WpContent::FORM_MESSAGES['cf7-total'] ?? ''), number_format($maxPlaced24)), 'one import puts ' . json_encode($maxPlaced24) . ' components of forms at most, as its note says');
$text24 = str_repeat("  <Text>a</Text>\n", 997);
$heavy24 = array_map(static fn (int $i): array => ['id' => $i, 'hash' => null, 'title' => 't' . $i, 'name' => 'h-' . $i, 'source' => "<Form name=\"h-{$i}\">\n{$text24}  <Submit>送信</Submit>\n</Form>\n"], range(1, 125));
$pages24 = [];
for ($p = 1; $p <= 25; $p++) {
    $pages24[] = $wp(100 + $p, 'page', implode("\n\n", array_map(static fn (int $k): string => '[contact-form-7 id="' . (($p - 1) * 5 + $k) . '"]', range(1, 5))), ['title' => 'p' . $p]);
}
[$db24b, $api24b] = $siteWithBlog('cf7-many-parts');
[$s, $r24b] = (new WpImport($db24b, $api24b, $format, now: $now))->handle('POST', '/api/import', $sendF($export($pages24), true, $heavy24), 'chief');
$left24 = array_sum(array_map(static fn (array $i): int => count(array_filter($i['notes'] ?? [], static fn (array $n): bool => $n['kind'] === 'cf7-total')), $r24b['report']['items'] ?? []));
check($s === 200 && ($r24b['report']['forms']['placed'] ?? null) === 100 && ($r24b['report']['forms']['notPlaced'] ?? null) === 25 && $left24 === 25, 'past the components one import puts, the words stay, said: ' . json_encode([$s, $r24b['report']['forms']['placed'] ?? null, $r24b['report']['forms']['notPlaced'] ?? null, $left24]));
[$db24b, $api24b, $heavy24, $pages24] = [null, null, null, null];

// Low 8: the admin put a form of their own, named "contact" too, in place of the one imported, on
// the same page: the next file's form 50 was "contact" again (only the page remembered has the
// name). The fields remembered with the name tell them apart: a new name, the one before said. The
// form imported only edited (a label), its fields the same, keeps its name.
[$db24c, $api24c] = $siteWithBlog('cf7-swapped');
$imp24c = new WpImport($db24c, $api24c, $format, now: $now);
[, $a24] = $imp24c->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
$pageA24 = (string) (itemOf($a24['report'] ?? ['items' => []], 21)['id'] ?? '');
$draftA24 = (string) $db24c->query('SELECT draft_source FROM pages WHERE id = ' . $db24c->quote($pageA24))->fetchColumn();
[$sE24] = $api24c->handle('POST', '/api/pages/' . $pageA24 . '/draft', json_encode(['source' => str_replace('label="お名前"', 'label="お名前（フルネーム）"', $draftA24), 'baseRevision' => 0]), $json);
[, $edited24] = $imp24c->handle('POST', '/api/import', $sendF($fileB22, true, $all22), 'chief');
$draftE24 = (string) $db24c->query('SELECT draft_source FROM pages WHERE id = ' . $db24c->quote($pageA24))->fetchColumn();
$own24 = "<Form name=\"contact\">\n      <Field type=\"text\" name=\"order-no\" label=\"注文番号\" />\n      <Submit>送信</Submit>\n    </Form>";
[$sS24] = $api24c->handle('POST', '/api/pages/' . $pageA24 . '/draft', json_encode(['source' => (string) preg_replace('#<Form name="contact".*?</Form>#s', $own24, $draftE24), 'baseRevision' => 1]), $json);
[, $b24] = $imp24c->handle('POST', '/api/import', $sendF($fileB22, false, $all22), 'chief');
$item24 = $b24['report']['forms']['items'][0] ?? [];
check($sE24 === 200 && ($edited24['report']['forms']['items'][0]['name'] ?? null) === 'contact' && ($edited24['report']['forms']['items'][0]['known'] ?? null) === true, 'the form imported, a label edited: its name kept: ' . json_encode($edited24['report']['forms']['items'][0] ?? null, JSON_UNESCAPED_UNICODE));
check($sS24 === 200 && ($item24['name'] ?? null) === 'contact-3' && ($item24['known'] ?? null) === false && ($item24['before'] ?? null) === 'contact', 'another form of the same name in its place, on the same page: a new name, the one before said: ' . json_encode($item24, JSON_UNESCAPED_UNICODE));
[$db24c, $api24c, $imp24c] = [null, null, null];

// The export's own form given a field more in WordPress, exported again (its files 2 and 3): the form
// keeps its name in both. Each group of fields it has been put with is remembered, so the page of
// file 1 (the fields before) is still its own (a single group remembered split the name at file 3).
[$db24w, $api24w] = $siteWithBlog('cf7-reexported');
$imp24w = new WpImport($db24w, $api24w, $format, now: $now);
$more24 = $all22;
$more24[0]['source'] = str_replace('  <Submit>', "  <Field type=\"text\" name=\"your-company\" label=\"会社名\" />\n  <Submit>", $all22[0]['source']);
[, $w1] = $imp24w->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
[, $w2] = $imp24w->handle('POST', '/api/import', $sendF($fileB22, false, $more24), 'chief');
[, $w3] = $imp24w->handle('POST', '/api/import', $sendF($export([$wp(23, 'page', '[contact-form-7 id="a1b2c3d"]', ['title' => 'C'])]), false, $more24), 'chief');
$names24w = array_map(static fn (?array $w): ?string => $w['report']['forms']['items'][0]['name'] ?? null, [$w1, $w2, $w3]);
check($more24[0]['source'] !== $all22[0]['source'] && $names24w === ['contact', 'contact', 'contact'], 'a form exported again with a field more keeps its name over the files after: ' . json_encode($names24w));
[$db24w, $api24w, $imp24w] = [null, null, null];

// The record as main (6d0a94c) made it, without "fields": read (its name kept, none of its fields
// known), and the column added when the next import writes it, its fields and pages then remembered.
// (The table of an older version is made by hand: on MySQL the catalog makes it as this version has it.)
if (TestDb::sqliteOnly('a table of an older version, made by hand')) {
    [$db24m, $api24m] = $siteWithBlog('cf7-main-table');
    $imp24m = new WpImport($db24m, $api24m, $format, now: $now);
    [, $m1] = $imp24m->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
    $pageA24m = (string) (itemOf($m1['report'] ?? ['items' => []], 21)['id'] ?? '');
    if (in_array('wp_import_forms', tablesOf($db24m), true)) {
        $db24m->exec('ALTER TABLE wp_import_forms RENAME TO wpf_now');
        $db24m->exec('CREATE TABLE wp_import_forms (site TEXT NOT NULL, cf7 INTEGER NOT NULL, hash TEXT NOT NULL, name TEXT NOT NULL, pages TEXT NOT NULL, run INTEGER NOT NULL, PRIMARY KEY (site, cf7, hash))');
        $db24m->exec('INSERT INTO wp_import_forms SELECT site, cf7, hash, name, pages, run FROM wpf_now');
        $db24m->exec('DROP TABLE wpf_now');
    }
    [, $m2] = $imp24m->handle('POST', '/api/import', $sendF($fileB22, true, $all22), 'chief');
    [$s, $m3] = $imp24m->handle('POST', '/api/import', $sendF($fileB22, false, $all22), 'chief');
    $columns24m = array_column($db24m->query('PRAGMA table_info(wp_import_forms)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $row24m = in_array('fields', $columns24m, true) ? $db24m->query('SELECT name, pages, fields FROM wp_import_forms WHERE cf7 = 50')->fetchAll(PDO::FETCH_NUM) : [];
    $fields24m = json_decode((string) ($row24m[0][2] ?? ''), true);
    check(($m2['report']['forms']['items'][0]['name'] ?? null) === 'contact' && ($m2['report']['forms']['items'][0]['known'] ?? null) === true && $s === 200 && count($row24m) === 1 && $row24m[0][0] === 'contact' && json_decode((string) $row24m[0][1], true) === [$pageA24m, (string) (itemOf($m3['report'] ?? ['items' => []], 22)['id'] ?? '')] && is_array($fields24m) && count($fields24m) === 1, 'a record made by main: its name kept, and "fields" added and filled at the next import: ' . json_encode([$m2['report']['forms']['items'][0]['name'] ?? null, $s, $columns24m, $row24m], JSON_UNESCAPED_UNICODE));
    [$db24m, $api24m, $imp24m] = [null, null, null];
}

// Information (a): the record's new columns have defaults: a backup of before them (site, cf7, name,
// run) is put back over the table as it is now, and the next import works. (The table of before is
// made by hand: on MySQL the catalog makes it as this version has it, so there is no table of before.)
if (TestDb::sqliteOnly('a table of an older version, made by hand')) {
    $kData24 = $tmp . '/cf7-old-backup';
    mkdir($kData24, 0775, true);
    $kdb24 = TestDb::open('sqlite:' . $kData24 . '/wge.sqlite');
    $kapi24 = new Api($kdb24, $tmp . '/cf7-old-backup-site', $format, $renderer, $now, siteUrl: 'https://new.example.com/', blog: new Blog('合成のブログ', $format, $renderer, 'https://new.example.com/blog/'), site: new Site('合成の喫茶店', $schema));
    $kbackups24 = new Backups($kdb24, $kData24, $tmp . '/cf7-old-backup-site', now: $now, deny: Htaccess::denyAll());
    $kdb24->exec('CREATE TABLE wp_import_forms (site TEXT NOT NULL, cf7 INTEGER NOT NULL, name TEXT NOT NULL, run INTEGER NOT NULL, PRIMARY KEY (site, cf7))');
    $kdb24->exec("INSERT INTO wp_import_forms VALUES ('https://old.example.com', 50, 'contact', 1)");
    $klock24 = $kbackups24->lock();
    $kold24 = $kbackups24->take('manual');
    $kbackups24->unlock($klock24);
    $kdb24->exec('DROP TABLE wp_import_forms');
    $kimp24 = new WpImport($kdb24, $kapi24, $format, now: $now);
    $kimp24->handle('POST', '/api/import', $sendF($fileA22, false, $all22), 'chief');
    try {
        $kbackups24->restoreDatabase($kold24['id']);
        $restored24 = $kdb24->query('SELECT site, cf7, hash, name, pages FROM wp_import_forms')->fetchAll(PDO::FETCH_NUM);
    } catch (Throwable $e) {
        $restored24 = get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 80);
    }
    [$s, $after24] = $kimp24->handle('POST', '/api/import', $sendF($fileB22, false, $all22), 'chief');
    check(is_array($restored24) && array_map(static fn (array $r): array => [(string) $r[0], (int) $r[1], (string) $r[2], (string) $r[3], (string) $r[4]], $restored24) === [['https://old.example.com', 50, '', 'contact', '[]']] && $s === 200 && ($after24['report']['forms']['items'][0]['name'] ?? null) === 'contact-3', 'a backup of the record before its new columns is put back, and the next import works: ' . json_encode([$restored24, $s, $after24['report']['forms']['items'][0]['name'] ?? null], JSON_UNESCAPED_UNICODE));
    [$kdb24, $kapi24, $kbackups24, $kimp24] = [null, null, null, null];
}

// ------------------------------------------------- part 25: ACF's values taken in (acf, wp-plugin-data.md §9.6, §9.11)

$hasAcf25 = class_exists(AcfValue::class) && class_exists(ImportData::class);
check($hasAcf25, 'the server takes ACF\'s values in (AcfValue, ImportData)');
$values25 = json_decode((string) file_get_contents($packages . '/source/fixtures/acf/values.json'), true, 512, JSON_THROW_ON_ERROR);
// What the browser's core sends for the synthetic site with its shops chosen, and the declaration it saves first (import.json; acf-core.test.mjs holds both to the core).
$shared25 = json_decode((string) file_get_contents($packages . '/source/fixtures/acf/import.json'), true, 512, JSON_THROW_ON_ERROR);
$acf25 = $shared25['acf'];

// The shared cases (values.json), as the core's convertValue gives them; those kept serialized read
// from their stored form too, as the import reads a postmeta value (PhpSerialized::readMeta).
$wrong25 = [];
// A case "escaped": its raw's and value's \uXXXX read as those characters (values.json's about).
$unescaped25 = static function (mixed $v) use (&$unescaped25): mixed {
    if (is_string($v)) {
        return (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', static fn (array $m): string => mb_chr((int) hexdec($m[1]), 'UTF-8'), $v);
    }
    return is_array($v) ? array_map($unescaped25, $v) : $v;
};
foreach ($values25['cases'] as $c) {
    $spec = is_string($c['spec']) ? $values25['specs'][$c['spec']] : $c['spec'];
    if (($c['escaped'] ?? false) === true) {
        [$c['raw'], $c['value']] = [$unescaped25($c['raw']), $unescaped25($c['value'])];
    }
    $want = ['value' => $c['value'], 'notes' => $c['notes']];
    $got = $hasAcf25 ? AcfValue::convert($spec, $c['raw'], $values25['ctx']) : null;
    if ($got !== $want) {
        $wrong25[] = $c['name'] . ': ' . json_encode($got, JSON_UNESCAPED_UNICODE);
    }
    if (isset($c['stored'])) {
        $read = PhpSerialized::readMeta($c['stored']);
        $again = $hasAcf25 && $read['ok'] ? AcfValue::convert($spec, $read['value'], $values25['ctx']) : null;
        if ($again !== $want) {
            $wrong25[] = $c['name'] . ' (stored): ' . json_encode($again, JSON_UNESCAPED_UNICODE);
        }
    }
}
check(count($values25['cases']) === 80 && $wrong25 === [], 'values.json: the 80 cases as the core converts them (those stored, read from their serialized form too): ' . json_encode(array_slice($wrong25, 0, 4), JSON_UNESCAPED_UNICODE));
$floats25 = $hasAcf25 ? [AcfValue::convert($values25['specs']['product.in_stock'], PhpSerialized::readMeta('d:1;')['value'])['value'], AcfValue::convert($values25['specs']['product.rating'], PhpSerialized::readMeta('d:-0;')['value'])['value'], AcfValue::convert($values25['specs']['product.price'], PhpSerialized::readMeta('d:5;')['value'])['value']] : null;
check($floats25 === ['あり', '0', 5], 'floats read from d: as the core reads the numbers JSON gives it: ' . json_encode($floats25, JSON_UNESCAPED_UNICODE));

// The synthetic old site: shops, products, an event and the staff (custom post types), a post and
// pages with ACF's fields, two attachments and the terms of the channel. Each value as WordPress
// keeps it: its meta, and "_" its name holding the field's key (written after it, or before).
$cd25 = static fn (string $s): string => '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $s) . ']]>';
$meta25 = static fn (string $k, string $v): string => '<wp:postmeta><wp:meta_key>' . $cd25($k) . '</wp:meta_key><wp:meta_value>' . $cd25($v) . '</wp:meta_value></wp:postmeta>';
$f25 = static fn (string $name, string $key, string $value, bool $keyFirst = false): string => $keyFirst ? $meta25('_' . $name, $key) . $meta25($name, $value) : $meta25($name, $value) . $meta25('_' . $name, $key);
$term25 = static fn (int $id, string $tax, string $slug, string $name): string => "<wp:term><wp:term_id>{$id}</wp:term_id><wp:term_taxonomy>{$tax}</wp:term_taxonomy><wp:term_slug>{$slug}</wp:term_slug><wp:term_name>" . $cd25($name) . '</wp:term_name></wp:term>';
$export25 = static fn (array $items, array $channel = []): string => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>old</title><link>https://old.example.com</link><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>https://old.example.com</wp:base_site_url><wp:base_blog_url>https://old.example.com</wp:base_blog_url>' . implode('', $channel) . implode('', $items) . '</channel></rss>';
$upload25 = 'https://old.example.com/wp-content/uploads/2026/12/';
$items25 = [
    $wp(11, 'attachment', '', ['title' => '靴', 'extra' => '<wp:attachment_url>' . $upload25 . 'shoe.jpg</wp:attachment_url>']),
    $wp(12, 'attachment', '', ['title' => '説明書', 'extra' => '<wp:attachment_url>' . $upload25 . 'manual.pdf</wp:attachment_url>']),
    $wp(2, 'page', '<p>会社の紹介。</p>', ['title' => '会社概要', 'name' => 'company']),
    $wp(21, 'shop', '', ['title' => '駅前店', 'name' => 'ekimae', 'extra' => $f25('map', 'field_shop_map', serialize(['address' => '合成県見本市 1-2-3', 'lat' => 35.5, 'lng' => 135.5])) . $f25('mail', 'field_shop_mail', 'info@shop.example.com') . $f25('tel', 'field_shop_tel', '000-0000-0000') . $f25('featured', 'field_shop_featured', '31') . $f25('seats', 'field_shop_seats', 'i:40;')]),
    $wp(22, 'shop', '', ['title' => '港の店', 'name' => '%e6%b8%af', 'extra' => $f25('featured', 'field_shop_featured', '32', true)]),
    $wp(31, 'product', '<p>はき心地の<strong>よい</strong>靴です。</p>', ['title' => 'スニーカー', 'name' => 'sneaker', 'extra' => implode('', [
        $f25('catch', 'field_prod_catch', "春の\t新作"), $f25('notes', 'field_prod_notes', "1行目\r\n2行目", true), $f25('price', 'field_prod_price', '1200'), $f25('rating', 'field_prod_rating', '4.5'),
        $f25('maker_site', 'field_prod_maker', 'https://maker.example.com/shoes'), $f25('photo', 'field_prod_photo', '11'), $f25('manual', 'field_prod_manual', '12'),
        $f25('detail', 'field_prod_detail', '<p>説明&amp;注意</p><script>alert(1)</script>'), $f25('video', 'field_prod_video', 'https://video.example.com/watch?v=abc'),
        $f25('size', 'field_prod_size', 'm'), $f25('colors', 'field_prod_colors', serialize(['0', '2'])), $f25('options', 'field_prod_options', serialize(['gift', '手書きのカード'])),
        $f25('condition', 'field_prod_condition', '訳あり'), $f25('align', 'field_prod_align', 'right'), $f25('in_stock', 'field_prod_stock', '1'),
        $f25('buy_link', 'field_prod_buy', serialize(['title' => '購入', 'url' => 'https://store.example.com/item/1', 'target' => ''])), $f25('shop', 'field_prod_shop', '21'), $f25('guide_page', 'field_prod_guide', '2'),
        $f25('related', 'field_prod_related', serialize(['32', '99'])), $f25('tags_extra', 'field_prod_tags', serialize(['5', '6'])), $f25('release', 'field_prod_release', '20261211'),
        $f25('sale_start', 'field_prod_sale', '2026-12-11 10:00:00'), $f25('open_time', 'field_prod_open', '09:30:00'), $f25('theme_color', 'field_prod_color', '#c0392b'),
        $f25('specs', 'field_prod_specs', ''), $f25('specs_size', 'field_prod_specs_size', '27cm'), $f25('specs_origin', 'field_prod_specs_origin', '1'), $f25('specs_inner_material', 'field_prod_specs_inner_main', '綿'),
        $f25('secret', 'field_prod_secret', 'not-kept-anywhere-24'), $meta25('_thumbnail_id', '11'), $meta25('price_note', 'a custom field of no ACF field: never read'),
    ])]),
    $wp(32, 'product', '', ['title' => 'ブーツ', 'name' => 'boots', 'status' => 'private', 'extra' => $f25('price', 'field_prod_price', '12.5') . $f25('shop', 'field_prod_shop', '22') . $f25('in_stock', 'field_prod_stock', 'b:1;') . $f25('colors', 'field_prod_colors', 'a:1:{i:0;s:5:"0";}')]),
    $wp(33, 'product', '', ['title' => '古い商品', 'name' => 'Old_Item', 'extra' => implode('', [
        $f25('catch', 'field_prod_catch', str_repeat('x', 300)), $f25('maker_site', 'field_prod_maker', 'javascript:alert(1)'), $f25('colors', 'field_prod_colors', 'O:8:"stdClass":0:{}'),
        $f25('options', 'field_prod_options', 'a:2:{i:0;s:4:"gift";'), $f25('notes', 'field_prod_notes', str_repeat('あ', 40_000)), $f25('related', 'field_prod_related', serialize(array_map('strval', range(1000, 1249)))),
    ])]),
    $wp(34, 'product', '', ['title' => '捨てた商品', 'status' => 'trash']),
    $wp(41, 'event', '<p>春のお祭りです。</p>', ['title' => '春祭り', 'name' => 'haru', 'terms' => '<category domain="event_area" nicename="north"><![CDATA[北地区]]></category>', 'extra' => $f25('day', 'field_event_day', '20260401') . $f25('place', 'field_event_place', '公園') . $f25('area', 'field_event_area', '6') . $f25('memo', 'field_common_memo', 'メモ') . $f25('extra', 'field_unknown_extra', '追加')]),
    $wp(51, 'staff', '<p>店長です。</p>', ['title' => '店長', 'name' => 'tencho', 'extra' => $meta25('_thumbnail_id', '11')]),
    $wp(61, 'post', '<p>お知らせの本文。</p>', ['title' => 'お知らせ', 'extra' => $f25('subtitle', 'field_post_sub', '副題') . $f25('featured', 'field_post_pick', '1') . $f25('contact_mail', 'field_post_mail', 'x@shop.example.com') . $f25('hero', 'field_post_hero', '11') . $f25('mood', 'field_post_mood', 'pop') . $f25('aside', 'field_post_aside', "<p>補足の<b>文</b></p>\n<p>2 行目</p>")]),
    $wp(62, 'page', '<p>案内の本文。</p>', ['title' => '案内', 'name' => 'guide', 'extra' => $f25('subtitle', 'field_post_sub', '固定ページの副題') . $f25('mood', 'field_post_mood', 'calm') . $f25('aside', 'field_post_aside', 'O:1:"x":0:{}')]),
];
$channel25 = [$term25(5, 'product_tag', 'limited', '限定'), $term25(6, 'product_tag', 'new', '新作'), $term25(7, 'event_area', 'north', '北地区')];
$xml25 = $export25($items25, $channel25);
/** A site of pages and a blog, with its data types declared (null: none). */
$acfSite25 = static function (string $name, ?array $declaration, bool $pages = true) use ($tmp, $format, $renderer, $schema, $now): array {
    $db = TestDb::open('sqlite::memory:');
    $api = new Api($db, $tmp . '/' . $name, $format, $renderer, $now, siteUrl: 'https://new.example.com/', blog: new Blog('合成のブログ', $format, $renderer, 'https://new.example.com/blog/'), site: $pages ? new Site('合成の商店', $schema) : null, data: $declaration === null ? null : Data::fromDeclaration($declaration));
    return [$db, $api, new WpImport($db, $api, $format, now: $now)];
};
$send25 = static fn (string $xml, bool $dryRun, mixed $acf, string $name = 'acf.xml'): string => json_encode(['name' => $name, 'data' => base64_encode($xml), 'dryRun' => $dryRun, 'acf' => $acf]);
$empty25 = ['v' => 1, 'types' => [], 'posts' => [], 'pages' => []];
/** A thing's fields as kept (its draft), or null. */
$fields25 = static function (PDO $db, string $id): ?array {
    $src = $db->query('SELECT draft_source FROM pages WHERE id = ' . $db->quote($id))->fetchColumn();
    return $src === false ? null : (json_decode((string) $src, true)['fields'] ?? null);
};
$entryOf25 = static function (?array $report, int $wpId): ?array {
    foreach ($report['acf']['entries'] ?? [] as $e) {
        if ($e['wp'] === $wpId) {
            return $e;
        }
    }
    return null;
};
$codes25 = static fn (?array $entry): array => array_map(static fn (array $n): string => ($n['field'] === '' ? '' : $n['field'] . ':') . $n['code'], $entry['notes'] ?? []);

[$db25, $api25, $imp25] = $acfSite25('acf', $shared25['declaration']);
// A page at /shop/ already: the shops' list's page is not made there.
$api25->handle('POST', '/api/pages/shops/load', json_encode(['initialSource' => "<Text>店の一覧</Text>\n", 'meta' => ['title' => '店', 'path' => 'shop/index.html']]), $json);

// Without "acf", the answer is as before: no "acf" in it; "acf": null is the same, byte for byte.
[$s, $none25] = $imp25->handle('POST', '/api/import', $send($xml25, true), 'chief');
[$s2, $null25] = $imp25->handle('POST', '/api/import', $send25($xml25, true, null, 'export.xml'), 'chief');
check($s === 200 && $s2 === 200 && !array_key_exists('acf', $none25['report'] ?? []) && json_encode($none25) === json_encode($null25), 'without acf the answer has none, and acf: null is the same answer');

// The summary (§9.5): sent with an empty acf, before the screen has a plan. Nothing written.
$tables25 = tablesOf($db25);
[$s, $sum25] = $imp25->handle('POST', '/api/import', $send25($xml25, true, $empty25), 'chief');
$byType25 = array_column($sum25['report']['acf']['summary'] ?? [], null, 'type');
check($s === 200 && tablesOf($db25) === $tables25 && array_keys($byType25) === ['attachment', 'page', 'shop', 'product', 'event', 'staff', 'post'], 'the summary, by post type in the order seen: ' . json_encode([$s, $sum25['message'] ?? null, array_keys($byType25)], JSON_UNESCAPED_UNICODE));
$product25 = $byType25['product'] ?? [];
check(($product25['count'] ?? null) === 3 && ($product25['bodies'] ?? null) === 1 && ($product25['images'] ?? null) === 1, 'the products: 3 (not the one in the bin), 1 with a body, 1 with a featured image: ' . json_encode(array_intersect_key($product25, ['count' => 1, 'bodies' => 1, 'images' => 1])));
check(($product25['fields']['field_prod_price'] ?? null) === ['longest' => 4, 'notInt' => 1] && ($product25['fields']['field_prod_catch'] ?? null) === ['longest' => 300, 'notInt' => 2] && !isset($product25['fields']['field_prod_specs_size_x']), 'each field key\'s longest value and how many are not whole numbers: ' . json_encode([$product25['fields']['field_prod_price'] ?? null, $product25['fields']['field_prod_catch'] ?? null]));
check(array_intersect(['catch', '_catch', '_thumbnail_id', 'price_note', 'secret'], $product25['metaKeys'] ?? []) === ['catch', '_catch', '_thumbnail_id', 'price_note', 'secret'], 'the meta keys by name (those of "_" too): ' . json_encode(array_slice($product25['metaKeys'] ?? [], 0, 6)));
check(($byType25['event']['taxonomies'] ?? null) === [['taxonomy' => 'event_area', 'label' => '', 'terms' => ['北地区'], 'most' => 1]], 'the taxonomies: their terms\' names and the most one item has: ' . json_encode($byType25['event']['taxonomies'] ?? null, JSON_UNESCAPED_UNICODE));
check(!str_contains((string) json_encode($sum25), 'not-kept-anywhere-24') && !str_contains((string) json_encode($sum25), '000-0000-0000') && !str_contains((string) json_encode($sum25, JSON_UNESCAPED_UNICODE), '合成県見本市'), 'no value is in the summary (only names and numbers)');

// A line end (\r\n) in a meta value's CDATA: with the image's libxml2 it comes as it is and a
// serialized string with one is read; a libxml2 that makes it \n (as XML says) makes it shorter, and
// it is refused as of a wrong length (bad-length, counted). Either is taken here (the version varies).
$crlf25 = serialize(["赤\r\n青"]);
$kept25 = Wxr::fromString($export25([$wp(91, 'product', '', ['extra' => $f25('colors', 'field_prod_colors', $crlf25)])]), ['field_prod_colors' => true])['items'][0]['fields']['field_prod_colors'] ?? null;
$crlfRead25 = PhpSerialized::readMeta((string) $kept25);
check(($kept25 === $crlf25 && ($crlfRead25['value'] ?? null) === ["赤\r\n青"]) || ($kept25 === str_replace("\r\n", "\n", $crlf25) && ($crlfRead25['reason'] ?? null) === 'bad-length'), 'a line end in a CDATA meta value: as it is and read, or made \n and refused as of a wrong length (libxml2 ' . LIBXML_DOTTED_VERSION . '): ' . json_encode($kept25, JSON_UNESCAPED_UNICODE));
$plain25 = Wxr::fromString($export25([$wp(92, 'product', '', ['extra' => $f25('colors', 'field_prod_colors', $crlf25)])]));
check(!array_key_exists('fields', $plain25['items'][0]) && !array_key_exists('metaKeys', $plain25['items'][0]) && !array_key_exists('termIds', $plain25), 'read without acf: no field, no meta key, no term id (as before)');

// The check with the plan: what would be made, nothing written.
[$s, $check25] = $imp25->handle('POST', '/api/import', $send25($xml25, true, $acf25), 'chief');
check($s === 200 && tablesOf($db25) === $tables25 && (int) $db25->query("SELECT COUNT(*) FROM pages WHERE id LIKE 'data-%'")->fetchColumn() === 0, 'the check with acf: 200, nothing written: ' . json_encode([$s, $check25['reason'] ?? null, $check25['message'] ?? null], JSON_UNESCAPED_UNICODE));
$types25 = static fn (?array $r): array => array_map(static fn (array $t): array => [$t['id'], $t['state'], $t['create'], $t['exists'], $t['skip'], $t['archive']['state'] ?? null], $r['acf']['types'] ?? []);
check($types25($check25['report'] ?? null) === [['product', 'ok', 3, 0, 0, 'create'], ['shop', 'ok', 2, 0, 0, 'taken'], ['event', 'ok', 1, 0, 0, 'create'], ['staff', 'ok', 1, 0, 0, 'create']], 'by type: the things to make, and each list\'s page (not where a page is): ' . json_encode($types25($check25['report'] ?? null)));

// The import.
[$s, $done25] = $imp25->handle('POST', '/api/import', $send25($xml25, false, $acf25), 'chief');
$r25 = $done25['report'] ?? [];
check($s === 200 && $types25($r25) === $types25($check25['report'] ?? null), 'taken in: as the check said: ' . json_encode([$s, $done25['reason'] ?? null, $done25['message'] ?? null, $types25($r25)], JSON_UNESCAPED_UNICODE));
check(($r25['acf']['entries'] ?? null) === ($check25['report']['acf']['entries'] ?? false), 'each thing and what is said of it, as the check said');
check(($r25['counts']['create'] ?? null) === 3 && ($r25['counts']['createPosts'] ?? null) === 1 && ($r25['counts']['createPages'] ?? null) === 2, 'the counts of posts and pages are as before (the things and the lists\' pages are counted apart): ' . json_encode($r25['counts'] ?? null));
$sneaker25 = $fields25($db25, 'data-product-sneaker');
$expected25 = ['title' => 'スニーカー', 'body' => 'はき心地のよい靴です。', 'catch' => '春の 新作', 'notes' => "1行目\n2行目", 'price' => 1200, 'rating' => '4.5', 'maker_site' => 'https://maker.example.com/shoes', 'manual' => $upload25 . 'manual.pdf',
    'detail' => '説明&注意', 'video' => 'https://video.example.com/watch?v=abc', 'size' => '中', 'colors' => '赤、緑', 'options' => 'ギフト対応、手書きのカード', 'condition' => '訳あり', 'align' => '右', 'in_stock' => 'あり',
    'buy_link' => 'https://store.example.com/item/1', 'shop' => 'ekimae', 'guide_page' => '会社概要', 'related' => 'ブーツ', 'tags_extra' => '限定、新作', 'release' => '2026-12-11', 'sale_start' => '2026-12-11 10:00', 'open_time' => '09:30',
    'theme_color' => '#c0392b', 'specs_size' => '27cm', 'specs_origin' => '海外', 'specs_inner_material' => '綿'];
check($sneaker25 === $expected25, 'a product\'s values, each made as the core makes it, in the declared order: ' . json_encode($sneaker25, JSON_UNESCAPED_UNICODE));
check($codes25($entryOf25($r25, 31)) === ['image:image', 'photo:image', 'related:missing'] && ($entryOf25($r25, 31)['images'] ?? null) === [['url' => $upload25 . 'shoe.jpg', 'alt' => '', 'where' => 'acf', 'near' => 'アイキャッチ画像'], ['url' => $upload25 . 'shoe.jpg', 'alt' => '', 'where' => 'acf', 'near' => '写真']], 'and what is said of it: its pictures (their old addresses), a related post not in the file: ' . json_encode($entryOf25($r25, 31), JSON_UNESCAPED_UNICODE));
$shops25 = array_map('strval', $db25->query("SELECT id FROM pages WHERE id LIKE 'data-shop-%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
$harbour25 = array_values(array_diff($shops25, ['data-shop-ekimae']))[0] ?? '';
check(count($shops25) === 2 && preg_match('/^data-shop-[0-9a-f]{4}$/D', $harbour25) === 1, 'a post\'s name not of a thing\'s form: four hexadecimal digits: ' . json_encode($shops25));
$boots25 = $fields25($db25, 'data-product-boots');
check($boots25 === ['title' => 'ブーツ', 'in_stock' => 'あり', 'shop' => substr($harbour25, strlen('data-shop-'))] && $codes25($entryOf25($r25, 32)) === ['was-private', 'price:not-int', 'colors:unread'], 'another: a ref to the thing another item of the file becomes, a price not whole left empty, a serialized value of a wrong length not read, said as private: ' . json_encode([$boots25, $codes25($entryOf25($r25, 32))], JSON_UNESCAPED_UNICODE));
$old25 = array_values(array_filter(array_map('strval', $db25->query("SELECT id FROM pages WHERE id LIKE 'data-product-%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)), static fn (string $id): bool => !in_array($id, ['data-product-sneaker', 'data-product-boots'], true)));
$oldFields25 = $fields25($db25, $old25[0] ?? '');
check(count($old25) === 1 && $oldFields25 === ['title' => '古い商品', 'catch' => str_repeat('x', 200)] && $codes25($entryOf25($r25, 33)) === ['catch:cut', 'notes:unread', 'maker_site:not-url', 'colors:unread', 'options:unread', 'related:cut', 'related:missing'], 'values not read (an object, a cut serialized value, one past 100,000 bytes) left empty and said; one cut, an address not one, a list past 200: ' . json_encode([$old25, $oldFields25, $codes25($entryOf25($r25, 33))], JSON_UNESCAPED_UNICODE));
check(($r25['acf']['counts']['unread'] ?? null) === ['bad-length' => 1, 'object' => 2, 'too-big' => 1, 'truncated' => 1], 'why values were not read, counted (the things\' and the tables\'): ' . json_encode($r25['acf']['counts']['unread'] ?? null));
check($fields25($db25, 'data-shop-ekimae') === ['title' => '駅前店', 'map' => '合成県見本市 1-2-3', 'mail' => 'info@shop.example.com', 'tel' => '000-0000-0000', 'featured' => 'sneaker', 'seats' => 40] && $fields25($db25, 'data-event-haru') === ['title' => '春祭り', 'body' => '春のお祭りです。', 'day' => '2026-04-01', 'place' => '公園', 'area' => '新作', 'memo' => 'メモ', 'extra' => '追加', 'event_area' => '北地区'] && $fields25($db25, 'data-staff-tencho') === ['title' => '店長', 'body' => '店長です。'], 'a shop (an address read from a map, an int read from i:), an event (a term by its id, the item\'s own term as a choice), the staff');
$checked25 = true;
foreach ($db25->query("SELECT id, draft_source FROM pages WHERE id LIKE 'data-%'")->fetchAll(PDO::FETCH_NUM) as [$id, $src]) {
    $of = explode('-', (string) $id)[1];
    $checked25 = $checked25 && Data::checkEntry($api25->dataTypes()['data']?->type($of) ?? [], (string) $src) === null && str_ends_with((string) $src, "\n");
}
check($checked25 && (int) $db25->query("SELECT COUNT(*) FROM pages WHERE id LIKE 'data-%'")->fetchColumn() === 7, 'every thing made is one its type takes (Data::checkEntry), as the editor writes it');
check((int) $db25->query("SELECT COUNT(*) FROM page_meta WHERE id LIKE 'data-%'")->fetchColumn() === 0 && (int) $db25->query("SELECT COUNT(*) FROM pages WHERE id LIKE 'data-%' AND published IS NOT NULL")->fetchColumn() === 0, 'things have no page meta (data.md §3) and are drafts');
$items24r = $db25->query("SELECT kind, COUNT(*) FROM wp_import_items GROUP BY kind ORDER BY kind")->fetchAll(PDO::FETCH_KEY_PAIR);
check($items24r === ['entry' => 7, 'page' => 5, 'post' => 1], 'remembered: the things, the pages and the lists\' pages (wp_import_items): ' . json_encode($items24r));
[, $list25] = $api25->handle('GET', '/api/pages', '', []);
check(count(array_filter($list25['entries'] ?? [], static fn (array $e): bool => $e['type'] === 'product')) === 3, 'the things are listed as the site\'s things');
$listPage25 = (string) $db25->query("SELECT p.draft_source FROM pages p JOIN page_meta m ON m.id = p.id WHERE m.path = 'events/index.html'")->fetchColumn();
check(str_contains($listPage25, '<Heading level="1">イベント</Heading>') && str_contains($listPage25, '<Collection type="event" />') && $format->serializeCanonical($format->parse($listPage25)) === $listPage25 && $db25->query("SELECT title FROM page_meta WHERE path = 'product/index.html'")->fetchColumn() === 'product' && $db25->query("SELECT p.id FROM pages p JOIN page_meta m ON m.id = p.id WHERE m.path = 'shop/index.html'")->fetchColumn() === 'shops', 'each list\'s page: a draft at the old list\'s address with its things\' list; not where a page is already: ' . $listPage25);
// The post's and the page's table (§3.6): at the end of the draft, after its comment; the picture listed, not in it.
$post25 = $sourceOf($db25, itemOf($r25, 61)['id'] ?? null);
check(str_contains($post25, "    <!-- WordPress のカスタムフィールド（ACF） -->\n    <Table>\n      <Row>\n        <HeaderCell scope=\"row\">サブタイトル</HeaderCell>\n        <Cell>副題</Cell>\n      </Row>\n      <Row>\n        <HeaderCell scope=\"row\">おすすめ</HeaderCell>\n        <Cell>はい</Cell>\n      </Row>\n      <Row>\n        <HeaderCell scope=\"row\">雰囲気</HeaderCell>\n        <Cell>にぎやか</Cell>\n      </Row>\n      <Row>\n        <HeaderCell scope=\"row\">補足</HeaderCell>\n        <Cell>補足の文<Br />2 行目</Cell>\n      </Row>\n    </Table>") && !str_contains($post25, 'x@shop.example.com') && $format->serializeCanonical($format->parse($post25)) === $post25, 'the post\'s table: a row a value (not the e-mail address, not chosen), lines as line breaks: ' . $post25);
check(in_array('acf-table', kindsOf(itemOf($r25, 61)), true) && in_array(['url' => $upload25 . 'shoe.jpg', 'alt' => '', 'where' => 'acf', 'near' => '大きな画像'], itemOf($r25, 61)['images'] ?? [], true) && str_contains($sourceOf($db25, itemOf($r25, 62)['id'] ?? null), '<Cell>固定ページの副題</Cell>') && !str_contains($sourceOf($db25, itemOf($r25, 2)['id'] ?? null), 'Table'), 'said on the post, its picture listed; the page\'s table too; none where a page has no value');
$value25 = array_values(array_filter(itemOf($r25, 62)['notes'] ?? [], static fn (array $n): bool => $n['kind'] === 'acf-value'));
check(kindsOf(itemOf($r25, 62)) === ['acf-table', 'acf-value'] && ($value25[0]['detail'] ?? null) === '補足：値の形が想定と違うため、空にしました。' && !str_contains($sourceOf($db25, itemOf($r25, 62)['id'] ?? null), '補足'), 'a value of a page\'s table not read: no row, said with the field\'s name: ' . json_encode(itemOf($r25, 62)['notes'] ?? null, JSON_UNESCAPED_UNICODE));
check(!str_contains((string) json_encode($r25), 'not-kept-anywhere-24') && !str_contains(implode("\n", $db25->query('SELECT draft_source FROM pages')->fetchAll(PDO::FETCH_COLUMN)), 'not-kept-anywhere-24') && !str_contains((string) $db25->query('SELECT report FROM wp_imports')->fetchColumn(), '000-0000-0000'), 'a password is never read; no value is in the report or the record');

// The same file again: nothing twice.
$pages25 = (int) $db25->query('SELECT COUNT(*) FROM pages')->fetchColumn();
[$s, $again25] = $imp25->handle('POST', '/api/import', $send25($xml25, false, $acf25), 'chief');
check($s === 200 && $types25($again25['report'] ?? null) === [['product', 'ok', 0, 3, 0, 'exists'], ['shop', 'ok', 0, 2, 0, 'taken'], ['event', 'ok', 0, 1, 0, 'exists'], ['staff', 'ok', 0, 1, 0, 'exists']] && (int) $db25->query('SELECT COUNT(*) FROM pages')->fetchColumn() === $pages25, 'the same file again: every thing and list\'s page there already, nothing made: ' . json_encode($types25($again25['report'] ?? null)));

// A site of a blog only: no thing, said in one of two ways; the posts' tables all the same.
[$dbB25, $apiB25, $impB25] = $acfSite25('acf-blog', null, false);
[$s, $blog25] = $impB25->handle('POST', '/api/import', $send25($xml25, false, $acf25), 'chief');
check($s === 200 && ($blog25['report']['acf']['refused']['code'] ?? null) === 'no-pages' && str_contains($blog25['report']['acf']['refused']['message'] ?? '', 'サイトの形を「ホームページとブログ」にすると') && (int) $dbB25->query("SELECT COUNT(*) FROM pages WHERE id LIKE 'data-%'")->fetchColumn() === 0 && str_contains($sourceOf($dbB25, itemOf($blog25['report'] ?? ['items' => []], 61)['id'] ?? null), '<Cell>副題</Cell>'), 'a blog alone, never published: no thing, told how to have data types; the post\'s table made: ' . json_encode($blog25['report']['acf']['refused'] ?? null, JSON_UNESCAPED_UNICODE));
$dbB25->prepare("INSERT INTO versions (page, id, kind, at, revision, source) VALUES (?, 99, 'publish', 0, 0, '')")->execute([itemOf($blog25['report'] ?? ['items' => []], 61)['id'] ?? '']);
[$s, $blog24b] = $impB25->handle('POST', '/api/import', $send25($xml25, true, $acf25), 'chief');
check(($blog24b['report']['acf']['refused']['message'] ?? null) === 'このサイト（ブログだけ）では、データの種類を作成できません。', 'published once: said it cannot: ' . json_encode($blog24b['report']['acf']['refused'] ?? null, JSON_UNESCAPED_UNICODE));
[$dbB25, $apiB25, $impB25] = [null, null, null];

// A site whose types are not saved: the check reads the plan's own; the import makes none (import-types).
// The pages whose ids a declaration would keep for things (data.md §7) are said.
[$dbN25, $apiN25, $impN25] = $acfSite25('acf-undeclared', null);
(new PageStore($dbN25, 'data-old'))->load("<Text>古いページ</Text>\n");
$dbN25->prepare('INSERT INTO page_meta (id, title, date, description, path) VALUES (?, ?, ?, ?, ?)')->execute(['data-old', '古いページ', '', '', 'data-old/index.html']);
[$s, $checkN25] = $impN25->handle('POST', '/api/import', $send25($xml25, true, $acf25), 'chief');
check($s === 200 && $types25($checkN25['report'] ?? null) === [['product', 'ok', 3, 0, 0, 'create'], ['shop', 'ok', 2, 0, 0, 'create'], ['event', 'ok', 1, 0, 0, 'create'], ['staff', 'ok', 1, 0, 0, 'create']] && ($checkN25['report']['acf']['dataPages'] ?? null) === ['count' => 1, 'pages' => [['id' => 'data-old', 'title' => '古いページ']]], 'types not saved yet: the check reads the plan\'s, and says the page a declaration would hide: ' . json_encode([$types25($checkN25['report'] ?? null), $checkN25['report']['acf']['dataPages'] ?? null], JSON_UNESCAPED_UNICODE));
check(($checkN25['report']['acf']['entries'] ?? null) === ($r25['acf']['entries'] ?? false), 'and says of each thing what the import with the types saved says');
[$s, $doneN25] = $impN25->handle('POST', '/api/import', $send25($xml25, false, $acf25), 'chief');
$statesN25 = array_map(static fn (array $t): array => [$t['id'], $t['state'], $t['reason'] ?? null], $doneN25['report']['acf']['types'] ?? []);
check($s === 200 && $statesN25 === [['product', 'refused', 'import-types'], ['shop', 'refused', 'import-types'], ['event', 'refused', 'import-types'], ['staff', 'refused', 'import-types']] && (int) $dbN25->query("SELECT COUNT(*) FROM pages WHERE id LIKE 'data-%' AND id != 'data-old'")->fetchColumn() === 0 && ($doneN25['report']['counts']['create'] ?? null) === 3, 'the import without the types saved: no thing, each type said; the posts and pages made: ' . json_encode($statesN25));
[$dbN25, $apiN25, $impN25] = [null, null, null];

// A type saved otherwise than the plan says (another screen changed it): that type's things not made.
$changed25 = $shared25['declaration'];
$changed25['types'][0]['fields'][5] = ['name' => 'price', 'label' => '価格', 'type' => 'text', 'max' => 50];
[$dbC25, $apiC25, $impC25] = $acfSite25('acf-changed', $changed25);
[$s, $doneC25] = $impC25->handle('POST', '/api/import', $send25($xml25, false, $acf25), 'chief');
check($s === 200 && array_map(static fn (array $t): array => [$t['id'], $t['state']], $doneC25['report']['acf']['types'] ?? []) === [['product', 'refused'], ['shop', 'ok'], ['event', 'ok'], ['staff', 'ok']] && (int) $dbC25->query("SELECT COUNT(*) FROM pages WHERE id LIKE 'data-product-%'")->fetchColumn() === 0 && !array_key_exists('featured', $fields25($dbC25, 'data-shop-ekimae') ?? ['featured' => true]), 'a type saved otherwise: its things not made, the others made (a ref to one not made left empty): ' . json_encode($doneC25['report']['acf']['types'] ?? null, JSON_UNESCAPED_UNICODE));
[$dbC25, $apiC25, $impC25] = [null, null, null];

// Under the lock (§2.11's way): a thing of the same id made meanwhile → 409, nothing made.
[$dbR25, $apiR25] = $acfSite25('acf-race', $shared25['declaration']);
[$s, $race25] = (new WpImport($dbR25, $apiR25, $format, now: $now, testHook: static function (string $at) use ($dbR25): void {
    if ($at === 'planned') {
        (new PageStore($dbR25, 'data-product-sneaker'))->load("{\"v\": 1, \"fields\": {}}\n");
    }
}))->handle('POST', '/api/import', $send25($xml25, false, $acf25), 'chief');
check($s === 409 && ($race25['reason'] ?? null) === 'import-busy' && (int) $dbR25->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 1, 'a thing of the same id made meanwhile: 409, nothing made: ' . json_encode([$s, $race25['reason'] ?? null]));
[$dbR25, $apiR25] = [null, null];

// What is sent is checked as the sender's: 422 (code acf) saying where; too large: 413.
$bad25 = [
    'not an object' => 'x',
    'a key of its own' => $empty25 + ['extra' => 1],
    'another version' => ['v' => 2] + $empty25,
    'a type\'s id' => ['types' => [['id' => 'Product'] + $acf25['types'][0]]] + $acf25,
    'two types of one id' => ['types' => [$acf25['types'][3], $acf25['types'][3]]] + $acf25,
    'a field of a key of its own' => ['types' => [array_replace($acf25['types'][3], ['fields' => [$acf25['types'][3]['fields'][0] + ['secret' => 'x']]])]] + $acf25,
    'a kind not known' => ['types' => [array_replace($acf25['types'][3], ['fields' => [array_replace($acf25['types'][3]['fields'][0], ['kind' => 'date'])]])]] + $acf25,
    'no title' => ['types' => [array_replace($acf25['types'][3], ['fields' => [$acf25['types'][3]['fields'][1]]])]] + $acf25,
    '31 fields' => ['types' => [array_replace($acf25['types'][3], ['fields' => [$acf25['types'][3]['fields'][0], ...array_map(static fn (int $n): array => ['name' => 'f' . $n, 'label' => 'F', 'kind' => 'text', 'how' => 'text', 'from' => 'acf', 'key' => 'field_x' . $n, 'meta' => 'f' . $n, 'max' => 10], range(1, 30))]])]] + $acf25,
    'a ref to no type sent' => ['types' => [$acf25['types'][0]]] + $acf25,
    'a table\'s ref' => ['posts' => [['label' => 'x', 'kind' => 'ref', 'how' => 'post', 'from' => 'acf', 'key' => 'field_x', 'meta' => 'x', 'to' => 'shop', 'target' => 'shop']]] + $empty25,
    'a field key not of ACF\'s' => ['posts' => [['label' => 'x', 'kind' => 'text', 'how' => 'text', 'from' => 'acf', 'key' => 'price', 'meta' => 'x', 'max' => 10]]] + $empty25,
    'a post type the import takes otherwise' => ['types' => [array_replace($acf25['types'][3], ['cpt' => 'post'])]] + $acf25,
    // The review of D3b (2026-12-12): a ref's post type another type's than its "to"'s, or none sent;
    // two specs of one field key in one list; the choices' pairs past 20,000 in all (ImportData::MAX_MAPS).
    'a ref whose post type is another type\'s' => ['types' => [array_replace($acf25['types'][0], ['fields' => array_replace($acf25['types'][0]['fields'], [19 => array_replace($acf25['types'][0]['fields'][19], ['target' => 'product'])])]), $acf25['types'][1]]] + $acf25,
    'a ref to a post type not sent' => ['types' => [array_replace($acf25['types'][0], ['fields' => array_replace($acf25['types'][0]['fields'], [19 => array_replace($acf25['types'][0]['fields'][19], ['target' => 'store'])])]), $acf25['types'][1]]] + $acf25,
    'two rows of a table of one key' => ['posts' => [$acf25['posts'][0], array_replace($acf25['posts'][0], ['label' => '別の副題'])]] + $empty25,
    'two fields of a type of one key' => ['types' => [array_replace($acf25['types'][3], ['fields' => [...$acf25['types'][3]['fields'], ['name' => 'a', 'label' => 'A', 'kind' => 'text', 'how' => 'text', 'from' => 'acf', 'key' => 'field_same', 'meta' => 'a', 'max' => 10], ['name' => 'b', 'label' => 'B', 'kind' => 'text', 'how' => 'text', 'from' => 'acf', 'key' => 'field_same', 'meta' => 'b', 'max' => 10]]])]] + $acf25,
    'choices past 20,000 pairs in all' => ['posts' => array_map(static fn (int $i): array => ['label' => 'c' . $i, 'kind' => 'text', 'how' => 'select', 'from' => 'acf', 'key' => 'field_c' . $i, 'meta' => 'c' . $i, 'max' => 500, 'map' => array_map(static fn (int $j): array => ['k' . $j, 'L' . $j], range(0, 999))], range(0, 20))] + $empty25,
];
$refusals25 = [];
$where25 = [];
foreach ($bad25 as $what => $acf) {
    [$s, $r] = $imp25->handle('POST', '/api/import', $send25($xml25, true, $acf), 'chief');
    $refusals25[$what] = [$s, $r['reason'] ?? null, $r['code'] ?? null, str_ends_with($r['message'] ?? '', '。')];
    $where25[$what] = preg_match('/（詳細: ([^）]*)）/u', $r['message'] ?? '', $m) === 1 ? $m[1] : null;
}
check(count($refusals25) === 18 && array_filter($refusals25, static fn (array $r): bool => $r !== [422, 'import-invalid', 'acf', true]) === [], 'what is not of the form: 422 (code acf), each said in a sentence: ' . json_encode(array_filter($refusals25, static fn (array $r): bool => $r !== [422, 'import-invalid', 'acf', true]), JSON_UNESCAPED_UNICODE));
$whereWant25 = ['a ref whose post type is another type\'s' => 'acf.types[0].fields[19].target', 'a ref to a post type not sent' => 'acf.types[0].fields[19].target', 'two rows of a table of one key' => 'acf.posts[1].key', 'two fields of a type of one key' => 'acf.types[0].fields[4].key', 'choices past 20,000 pairs in all' => 'acf.posts[20].map'];
check(array_intersect_key($where25, $whereWant25) === $whereWant25, 'each said where: ' . json_encode(array_intersect_key($where25, $whereWant25)));
// A choice's label looked up in a table made once (AcfValue::labels): the first pair of a key wins, as the core's find does.
$pairs25 = [['1', 'いち'], ['1', '二度目'], ['01', 'ゼロいち'], ['2', 'に']];
$byMap25 = $hasAcf25 ? AcfValue::convert(['how' => 'choices', 'kind' => 'text', 'max' => 500, 'map' => $pairs25], ['1', '01', '3']) : null;
$byLabels25 = $hasAcf25 && method_exists(AcfValue::class, 'labels') ? AcfValue::convert(['how' => 'choices', 'kind' => 'text', 'max' => 500, 'labels' => AcfValue::labels($pairs25)], ['1', '01', '3']) : null;
check($byMap25 === ['value' => 'いち、ゼロいち、3', 'notes' => []] && $byLabels25 === $byMap25, 'a choice\'s labels from their pairs or from the table made of them once: the same, the first pair of a key winning: ' . json_encode([$byMap25, $byLabels25], JSON_UNESCAPED_UNICODE));
[$s, $large25] = $imp25->handle('POST', '/api/import', $send25($xml25, true, ['v' => 1, 'x' => str_repeat('a', 9_000_000)]), 'chief');
check($s === 413 && str_contains($large25['message'] ?? '', 'ACF'), 'acf counted with the file: past the limit, 413 saying ACF\'s values: ' . json_encode([$s, $large25['message'] ?? null], JSON_UNESCAPED_UNICODE));

// One record a guid (wp_import_items): an item of a custom post type with a post's guid is not made a
// thing (the post keeps its record); a post with the guid of a thing made before is not made a post.
$staff25 = ['types' => [$acf25['types'][3]], 'posts' => [], 'pages' => [], 'v' => 1];
[$dbG25, $apiG25, $impG25] = $acfSite25('acf-guid', $shared25['declaration']);
[$s, $guid25] = $impG25->handle('POST', '/api/import', $send25($export25([$wp(81, 'post', '<p>記事。</p>'), $wp(82, 'staff', '<p>同じ guid。</p>', ['guid' => 'https://old.example.com/?p=81'])]), false, $staff25), 'chief');
$rows25 = $dbG25->query("SELECT kind, page FROM wp_import_items WHERE source = 'https://old.example.com/?p=81'")->fetchAll(PDO::FETCH_NUM);
check($s === 200 && ($guid25['report']['counts']['createPosts'] ?? null) === 1 && (($entryOf25($guid25['report'] ?? null, 82)['reason'] ?? null) === 'duplicate') && count($rows25) === 1 && $rows25[0][0] === 'post', 'a thing of a post\'s guid: a duplicate, the post\'s record kept: ' . json_encode([$s, $rows25, $entryOf25($guid25['report'] ?? null, 82)], JSON_UNESCAPED_UNICODE));
[, $first25] = $impG25->handle('POST', '/api/import', $send25($export25([$wp(83, 'staff', '<p>先に件。</p>', ['name' => 'first'])]), false, $staff25), 'chief');
[$s, $later25] = $impG25->handle('POST', '/api/import', $send($export25([$wp(84, 'post', '<p>あとから記事。</p>', ['guid' => 'https://old.example.com/?p=83'])]), false), 'chief');
check($s === 200 && (itemOf($later25['report'] ?? ['items' => []], 84)['reason'] ?? null) === 'duplicate' && ($later25['report']['counts']['create'] ?? null) === 0 && $dbG25->query("SELECT kind FROM wp_import_items WHERE source = 'https://old.example.com/?p=83'")->fetchColumn() === 'entry', 'a post of the guid of a thing made before: a duplicate, not made, the thing\'s record kept: ' . json_encode(itemOf($later25['report'] ?? ['items' => []], 84), JSON_UNESCAPED_UNICODE));
// A list's address of no page's form: no page, said; more things than a report lists: all counted.
$many25 = array_map(static fn (int $i): string => $wp(1000 + $i, 'staff', '', ['name' => 's' . $i]), range(1, 201));
[$dbG25, $apiG25, $impG25] = $acfSite25('acf-many', $shared25['declaration']);
[$s, $listed25] = $impG25->handle('POST', '/api/import', $send25($export25($many25), true, ['types' => [array_replace($acf25['types'][3], ['archive' => ['path' => '/日本語/', 'known' => false]])]] + $staff25), 'chief');
check($s === 200 && ($listed25['report']['acf']['types'][0]['archive']['state'] ?? null) === 'invalid' && count($listed25['report']['acf']['entries'] ?? []) === 200 && ($listed25['report']['acf']['entriesTrimmed'] ?? false) === true && ($listed25['report']['acf']['counts']['create'] ?? null) === 201, 'a list\'s address of no page\'s form: none made, said; 201 things: 200 listed, all counted: ' . json_encode([$s, $listed25['report']['acf']['types'][0]['archive'] ?? null, $listed25['report']['acf']['counts']['create'] ?? null]));
// The lists' addresses the export's registered post types give (wp-plugin-data.md §10.1: known, of
// several segments, percent-encoded): only those of a page's form, not in the places kept for others.
foreach (['/%E3%81%8A%E7%9F%A5%E3%82%89%E3%81%9B/' => 'invalid', '/blog/' => 'invalid', '/blog/news/' => 'invalid', '/media/' => 'invalid', '/a/b/c/d/e/' => 'invalid', '/../staff/' => 'invalid', '/shop/staff_list/' => 'create'] as $path => $state) {
    [$s, $listed25] = $impG25->handle('POST', '/api/import', $send25($export25([$wp(1500, 'staff', '', ['name' => 'one'])]), true, ['types' => [array_replace($acf25['types'][3], ['archive' => ['path' => $path, 'known' => true]])]] + $staff25), 'chief');
    check($s === 200 && ($listed25['report']['acf']['types'][0]['archive']['state'] ?? null) === $state, "a registered post type's list at {$path}: {$state} (" . json_encode($listed25['report']['acf']['types'][0]['archive'] ?? $listed25) . ')');
}
[$dbG25, $apiG25, $impG25] = [null, null, null];

// One record a guid, the lists' pages' too (the review of D3b, 2026-12-12): a list's page is remembered
// by "wge-acf-list:", the old site and its post type; an item of a guid of that form (a page's, a
// thing's) is a duplicate, in the file of the list's page, the same file again, before it and after.
$listKey25 = 'wge-acf-list:https://old.example.com:staff';
$crafted25 = $wp(1102, 'page', '<p>細工したページ。</p>', ['title' => '細工', 'name' => 'crafted', 'guid' => $listKey25]);
$keyed25 = $export25([$wp(1101, 'staff', '<p>件。</p>', ['name' => 'mika']), $crafted25, $wp(1103, 'staff', '<p>件。</p>', ['name' => 'other', 'guid' => 'wge-acf-list:https://old.example.com:shop'])]);
$listRows25 = static fn (PDO $db): array => $db->query("SELECT source, page, kind FROM wp_import_items WHERE source LIKE 'wge-acf-list:%' ORDER BY source")->fetchAll(PDO::FETCH_NUM);
$pagesIn25 = static fn (PDO $db): int => (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn();
[$dbK25, $apiK25, $impK25] = $acfSite25('acf-list-key', $shared25['declaration']);
[$s, $keyedR25] = $impK25->handle('POST', '/api/import', $send25($keyed25, false, $staff25), 'chief');
$listId25 = (string) $dbK25->query("SELECT id FROM page_meta WHERE path = 'staff/index.html'")->fetchColumn();
check($s === 200 && (itemOf($keyedR25['report'] ?? ['items' => []], 1102)['reason'] ?? null) === 'duplicate' && ($entryOf25($keyedR25['report'] ?? null, 1103)['reason'] ?? null) === 'duplicate' && ($keyedR25['report']['acf']['types'][0]['archive']['state'] ?? null) === 'create' && $listId25 !== '' && $listRows25($dbK25) === [[$listKey25, $listId25, 'page']] && $pagesIn25($dbK25) === 2, 'a page and a thing of a list\'s page\'s guid: duplicates; the list\'s page made and its record its own: ' . json_encode([$s, itemOf($keyedR25['report'] ?? ['items' => []], 1102)['reason'] ?? null, $keyedR25['report']['acf']['types'][0]['archive'] ?? null, $listRows25($dbK25)], JSON_UNESCAPED_UNICODE));
[$s, $keyedAgain25] = $impK25->handle('POST', '/api/import', $send25($keyed25, false, $staff25), 'chief');
check($s === 200 && (itemOf($keyedAgain25['report'] ?? ['items' => []], 1102)['reason'] ?? null) === 'duplicate' && ($keyedAgain25['report']['acf']['types'][0]['archive'] ?? null) === ['path' => '/staff/', 'state' => 'exists', 'id' => $listId25] && $listRows25($dbK25) === [[$listKey25, $listId25, 'page']] && $pagesIn25($dbK25) === 2, 'the same file again: the page a duplicate still, the list\'s page there already: ' . json_encode([$s, itemOf($keyedAgain25['report'] ?? ['items' => []], 1102), $keyedAgain25['report']['acf']['types'][0]['archive'] ?? null], JSON_UNESCAPED_UNICODE));
[$dbK25, $apiK25, $impK25] = $acfSite25('acf-list-key-2', $shared25['declaration']);
[$s1, $before25] = $impK25->handle('POST', '/api/import', $send($export25([$crafted25]), false), 'chief');
[$s2, $made25] = $impK25->handle('POST', '/api/import', $send25($export25([$wp(1101, 'staff', '<p>件。</p>', ['name' => 'mika'])]), false, $staff25), 'chief');
[$s3, $after25] = $impK25->handle('POST', '/api/import', $send($export25([$crafted25]), false), 'chief');
$listId25 = (string) $dbK25->query("SELECT id FROM page_meta WHERE path = 'staff/index.html'")->fetchColumn();
check([$s1, $s2, $s3] === [200, 200, 200] && (itemOf($before25['report'] ?? ['items' => []], 1102)['reason'] ?? null) === 'duplicate' && ($made25['report']['acf']['types'][0]['archive']['state'] ?? null) === 'create' && (itemOf($after25['report'] ?? ['items' => []], 1102)['reason'] ?? null) === 'duplicate' && $listRows25($dbK25) === [[$listKey25, $listId25, 'page']] && $pagesIn25($dbK25) === 2, 'such a page before the list\'s page (an import without acf) and after it: a duplicate both times, the list\'s page made and its record kept: ' . json_encode([itemOf($before25['report'] ?? ['items' => []], 1102)['reason'] ?? null, $made25['report']['acf']['types'][0]['archive'] ?? null, itemOf($after25['report'] ?? ['items' => []], 1102)['reason'] ?? null, $listRows25($dbK25)], JSON_UNESCAPED_UNICODE));
[$dbK25, $apiK25, $impK25] = [null, null, null];

// A cell of many lines (the review of D3b): its first 49 lines as lines, the rest one line, said.
[$dbL25, $apiL25, $impL25] = $acfSite25('acf-lines', null);
$memo25 = implode("\n", array_map(static fn (int $n): string => '行' . $n, range(1, 120)));
[$s, $linesR25] = $impL25->handle('POST', '/api/import', $send25($export25([$wp(71, 'post', '<p>本文。</p>', ['extra' => $f25('memo', 'field_post_memo', $memo25)])]), false, ['v' => 1, 'types' => [], 'posts' => [['label' => 'メモ', 'kind' => 'longtext', 'how' => 'longtext', 'from' => 'acf', 'key' => 'field_post_memo', 'meta' => 'memo', 'max' => 5000]], 'pages' => []]), 'chief');
$linesSrc25 = $sourceOf($dbL25, itemOf($linesR25['report'] ?? ['items' => []], 71)['id'] ?? null);
check($s === 200 && substr_count($linesSrc25, '<Br />') === 49 && str_contains($linesSrc25, '行49<Br />行50 行51 行52') && str_contains($linesSrc25, '行119 行120</Cell>') && kindsOf(itemOf($linesR25['report'] ?? ['items' => []], 71)) === ['acf-table', 'acf-lines'], 'a value of 120 lines in a cell: 50 lines, the last of them the rest, said: ' . json_encode([$s, substr_count($linesSrc25, '<Br />'), kindsOf(itemOf($linesR25['report'] ?? ['items' => []], 71))]));
[$dbL25, $apiL25, $impL25] = [null, null, null];

// The sentences said (wording.md): each ends with 「。」, none with the words replaced.
$said25 = $hasAcf25 ? $inJa([...array_values(AcfValue::NOTES), ...array_values(ImportData::MESSAGES)]) : [];
$said25 = [...$said25, ...array_values(array_filter($tableOf('ja'), static fn (string $k): bool => str_starts_with($k, 'import-data.refused.'), ARRAY_FILTER_USE_KEY))];
preg_match_all("/(?:取り込|固定ページ|箱（Html）|確かめ|書き出)/u", implode("\n", $said25), $old24w);
check(count($said25) > 10 && array_filter($said25, static fn (string $m): bool => !str_ends_with($m, '。')) === [] && $old24w[0] === [], 'every sentence of ACF\'s import ends with 「。」 and uses the screens\' words: ' . json_encode(array_values(array_filter($said25, static fn (string $m): bool => !str_ends_with($m, '。'))), JSON_UNESCAPED_UNICODE));

// The memory (§9.6.1): each value read is converted and let go. 60 values of 98 KB nested 12 deep
// (4,095 arrays each), some 1.5 MB each read: held all, past 128M; read one by one, far within it.
[$code25, $out25] = $isolated(<<<'PHP'
    $node = static function (int $depth) use (&$node): string {
        return $depth === 0 ? 'N;' : 'a:2:{s:1:"a";' . $node($depth - 1) . 's:1:"b";' . $node($depth - 1) . '}';
    };
    $big = $node(12);
    $items = [];
    for ($i = 1; $i <= 60; $i++) {
        $items[] = $item($i, '', 'product', '<wp:postmeta><wp:meta_key>colors</wp:meta_key><wp:meta_value><![CDATA[' . $big . ']]></wp:meta_value></wp:postmeta><wp:postmeta><wp:meta_key>_colors</wp:meta_key><wp:meta_value>field_prod_colors</wp:meta_value></wp:postmeta>');
    }
    $acf = ['v' => 1, 'types' => [['cpt' => 'product', 'id' => 'product', 'label' => '商品', 'isNew' => true, 'archive' => null, 'fields' => [['name' => 'title', 'label' => 'タイトル', 'kind' => 'text', 'how' => 'title', 'from' => 'title', 'max' => 500], ['name' => 'colors', 'label' => '色', 'kind' => 'text', 'how' => 'choices', 'from' => 'acf', 'key' => 'field_prod_colors', 'meta' => 'colors', 'max' => 500, 'map' => [['0', '赤']]]]]], 'posts' => [], 'pages' => []];
    [$s, $r] = $imp->handle('POST', '/api/import', json_encode(['name' => 'e.xml', 'data' => base64_encode($export($items)), 'dryRun' => true, 'acf' => $acf]), 'chief');
    echo json_encode([$s, $r['message'] ?? null, $r['report']['acf']['types'][0]['create'] ?? null, strlen($big), round(memory_get_peak_usage() / 1048576)]);
    PHP, '128M');
$mem25 = json_decode($out25, true);
check($code25 === 0 && is_array($mem25) && $mem25[0] === 200 && $mem25[2] === 60 && $mem25[3] < 100_000 && $mem25[4] < 100, '60 values of 98 KB nested deep, checked at 128M: each read and let go (' . $out25 . ')');

// The review of D3b (2026-12-12), at 128M. A picture's old address in the report cut to 300
// characters, the report within MAX_REPORT (fitReport trims the things' notes and pictures too): one
// attachment's address of 60,000 bytes named by the 10 image fields of each of 20, then 200 things (the
// check, then the import), and of the tables of 30, then 300 posts.
[$code25, $out25] = $isolated(<<<'PHP'
    $cd = static fn (string $s): string => '<![CDATA[' . $s . ']]>';
    $meta = static fn (string $k, string $v): string => '<wp:postmeta><wp:meta_key>' . $cd($k) . '</wp:meta_key><wp:meta_value>' . $cd($v) . '</wp:meta_value></wp:postmeta>';
    $fields = [['name' => 'title', 'label' => 'タイトル', 'type' => 'text', 'max' => 500]];
    $specs = [['name' => 'title', 'label' => 'タイトル', 'kind' => 'text', 'how' => 'title', 'from' => 'title', 'max' => 500]];
    $rows = [];
    $extra = '';
    for ($i = 1; $i <= 10; $i++) {
        $fields[] = ['name' => 'img' . $i, 'label' => '画像' . $i, 'type' => 'image'];
        $specs[] = ['name' => 'img' . $i, 'label' => '画像' . $i, 'kind' => 'image', 'how' => 'image', 'from' => 'acf', 'key' => 'field_i' . $i, 'meta' => 'img' . $i];
        $rows[] = ['label' => '画像' . $i, 'kind' => 'image', 'how' => 'image', 'from' => 'acf', 'key' => 'field_i' . $i, 'meta' => 'img' . $i];
        $extra .= $meta('img' . $i, '9') . $meta('_img' . $i, 'field_i' . $i);
    }
    $picture = $item(9, '', 'attachment', '<wp:attachment_url>https://old.example.com/wp-content/uploads/' . str_repeat('画', 20_000) . '.jpg</wp:attachment_url>');
    $file = static fn (int $n, string $type): string => $export([$picture, ...array_map(static fn (int $p): string => $item(100 + $p, '<p>本文</p>', $type, $extra), range(1, $n))]);
    $acf = ['v' => 1, 'types' => [['cpt' => 'product', 'id' => 'product', 'label' => '商品', 'isNew' => false, 'archive' => null, 'fields' => $specs]], 'posts' => [], 'pages' => []];
    $db2 = WebGenEngine\Server\PageStore::openDatabase('sqlite::memory:');
    $api2 = new WebGenEngine\Server\Api($db2, sys_get_temp_dir() . '/wge-isolated-' . bin2hex(random_bytes(3)), $format, $renderer, null, siteUrl: 'https://new.example.com/', blog: new WebGenEngine\Server\Blog('b', $format, $renderer, 'https://new.example.com/blog/'), site: new WebGenEngine\Server\Site('s', $schema), data: WebGenEngine\Server\Data::fromDeclaration(['version' => 1, 'types' => [['id' => 'product', 'label' => '商品', 'title' => 'title', 'fields' => $fields]]]));
    $imp2 = new WebGenEngine\Server\WpImport($db2, $api2, $format);
    $longest = static fn (array $urls): int => max([0, ...array_map('mb_strlen', $urls)]);
    $out = [];
    foreach ([[20, true], [200, true], [200, false]] as [$n, $dry]) {
        [$s, $r] = $imp2->handle('POST', '/api/import', json_encode(['name' => 'e.xml', 'data' => base64_encode($file($n, 'product')), 'dryRun' => $dry, 'acf' => $acf]), 'chief');
        $urls = array_merge([], ...array_map(static fn (array $e): array => [...array_column($e['notes'], 'url'), ...array_column($e['images'], 'url')], $r['report']['acf']['entries'] ?? []));
        $out[] = [$s, strlen((string) json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) <= 2_000_000, $r['report']['trimmed'] ?? false, count($r['report']['acf']['entries'] ?? []), $r['report']['acf']['counts']['images'] ?? null, $longest($urls)];
    }
    $out[] = (int) $db2->query('SELECT length(report) FROM wp_imports')->fetchColumn() <= 2_000_000;
    foreach ([30, 300] as $n) {
        [$s, $r] = $imp->handle('POST', '/api/import', json_encode(['name' => 'e.xml', 'data' => base64_encode($file($n, 'post')), 'dryRun' => true, 'acf' => ['v' => 1, 'types' => [], 'posts' => $rows, 'pages' => []]]), 'chief');
        $out[] = [$s, strlen((string) json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) <= 2_000_000, $r['report']['trimmed'] ?? false, $r['report']['counts']['images'] ?? null, $longest(array_merge([], ...array_map(static fn (array $i): array => array_column($i['images'], 'url'), $r['report']['items'] ?? [])))];
    }
    $out[] = round(memory_get_peak_usage(true) / 1048576);
    echo json_encode($out);
    PHP, '128M');
$urls25 = json_decode($out25, true);
check($code25 === 0 && is_array($urls25) && $urls25[0] === [200, true, false, 20, 200, 300] && $urls25[1] === [200, true, true, 200, 2000, 0] && $urls25[2] === [200, true, true, 200, 2000, 0] && $urls25[3] === true && $urls25[4] === [200, true, false, 300, 300] && $urls25[5] === [200, true, true, 3000, 0] && $urls25[6] < 100,'a long old address named by many pictures: cut in the report, the report (and the record) within 2 MB, all counted (' . substr($out25, 0, 400) . ')');

// A table of too many parts for a page (190 values of 2,500 lines each, the core's own output): not
// added, said; counted as it is made, never made whole. At 128M, the check and the import.
[$code25, $out25] = $isolated(<<<'PHP'
    $cd = static fn (string $s): string => '<![CDATA[' . $s . ']]>';
    $meta = static fn (string $k, string $v): string => '<wp:postmeta><wp:meta_key>' . $cd($k) . '</wp:meta_key><wp:meta_value>' . $cd($v) . '</wp:meta_value></wp:postmeta>';
    $specs = [];
    $extra = '';
    for ($i = 1; $i <= 190; $i++) {
        $specs[] = ['label' => '文' . $i, 'kind' => 'longtext', 'how' => 'longtext', 'from' => 'acf', 'key' => 'field_t' . $i, 'meta' => 't' . $i, 'max' => 5000];
        $extra .= $meta('t' . $i, str_repeat("x\n", 2_500)) . $meta('_t' . $i, 'field_t' . $i);
    }
    $xml = $export([$item(1, '<p>本文</p>', 'post', $extra)]);
    $out = [];
    foreach ([true, false] as $dry) {
        [$s, $r] = $imp->handle('POST', '/api/import', json_encode(['name' => 'e.xml', 'data' => base64_encode($xml), 'dryRun' => $dry, 'acf' => ['v' => 1, 'types' => [], 'posts' => $specs, 'pages' => []]]), 'chief');
        $it = $r['report']['items'][0] ?? [];
        $out[] = [$s, $it['action'] ?? null, array_values(array_unique(array_column($it['notes'] ?? [], 'kind'))), $r['report']['acf']['counts']['tables'] ?? null];
    }
    $source = (string) $db->query('SELECT draft_source FROM pages WHERE id = ' . $db->quote((string) ($it['id'] ?? '')))->fetchColumn();
    $out[] = [str_contains($source, '本文'), str_contains($source, '<Table>')];
    $out[] = round(memory_get_peak_usage(true) / 1048576);
    echo json_encode($out);
    PHP, '128M');
$parts25 = json_decode($out25, true);
check($code25 === 0 && is_array($parts25) && $parts25[0] === [200, 'create', ['acf-table-left'], 0] && $parts25[1] === [200, 'create', ['acf-table-left'], 0] && $parts25[2] === [true, false] && $parts25[3] < 100, 'a table of too many parts: the post made without it, said, at 128M (' . substr($out25, 0, 300) . ')');

// The choices sent: their pairs counted before what is sent is measured (decoded, a pair is some 20
// times its JSON): 190 + 190 table rows of 1,000 pairs each (the core's own output then): 422 at 128M.
// Since part 27 (the review of D3, 2026-12-12) refused before it is decoded: it would decode to some
// 114 MB of the 128M (Api::jsonFits), 413; pairs past 20,000 that decode are still 422 (above).
[$code25, $out25] = $isolated(<<<'PHP'
    $map = '[' . implode(',', array_map(static fn (int $j): string => '["k' . $j . '","L' . $j . '"]', range(0, 999))) . ']';
    $specs = implode(',', array_map(static fn (int $i): string => '{"label":"c' . $i . '","kind":"text","how":"select","from":"acf","key":"field_s' . $i . '","meta":"s' . $i . '","max":500,"map":' . $map . '}', range(0, 189)));
    $body = '{"name":"e.xml","data":"' . base64_encode($export([$item(1, '<p>本文</p>')])) . '","dryRun":true,"acf":{"v":1,"types":[],"posts":[' . $specs . '],"pages":[' . $specs . ']}}';
    $bytes = strlen($body);
    unset($specs, $map);
    [$s, $r] = $imp->handle('POST', '/api/import', $body, 'chief');
    echo json_encode([$s, $r['code'] ?? null, str_contains($r['message'] ?? '', 'acf.posts[20].map'), $bytes > 5_000_000, round(memory_get_peak_usage(true) / 1048576)]);
    PHP, '128M');
$maps25 = json_decode($out25, true);
check($code25 === 0 && is_array($maps25) && array_slice($maps25, 0, 4) === [413, null, false, true] && $maps25[4] < 64, 'choices of 380,000 pairs in all: 413 before they are decoded, at 128M (' . substr($out25, 0, 300) . ')');

[$db25, $api25, $imp25] = [null, null, null];

// ------------------------------------------------- part 25b: what ACF's values point to, across the export's files (classic-theme-import.md §3.12, 3 and 4)
// Found in a real export: a reference to a post of another of the export's WXR files was said to be
// "not in the export", and a page link to the old site's list of a post type kept the old address
// though the import made that list. With the export's table of addresses (content/links.json) sent:
// a post of another file is said as such (not moved: its title is not in this file), and an address of
// the old site goes where the import put it (a page, the list of a data type), else is said.
[$db25b, $api25b, $imp25b] = $acfSite25('acf-links', $shared25['declaration']);
$xml25b = $export25([
    $wp(2, 'page', '<p>会社の紹介。</p>', ['title' => '会社概要', 'name' => 'company', 'link' => 'https://old.example.com/company/']),
    $wp(31, 'product', '', ['title' => 'スニーカー', 'name' => 'sneaker', 'extra' => $f25('guide_page', 'field_prod_guide', '70') . $f25('related', 'field_prod_related', serialize(['99', '98']))]),
    $wp(36, 'product', '', ['title' => '一覧へ', 'name' => 'to-list', 'extra' => $f25('guide_page', 'field_prod_guide', 'https://old.example.com/product/')]),
    $wp(37, 'product', '', ['title' => '会社へ', 'name' => 'to-company', 'extra' => $f25('guide_page', 'field_prod_guide', 'https://old.example.com/company/')]),
    $wp(38, 'product', '', ['title' => 'どこにも', 'name' => 'to-gone', 'extra' => $f25('guide_page', 'field_prod_guide', 'https://old.example.com/gone/')]),
    $wp(39, 'product', '', ['title' => 'よそへ', 'name' => 'to-other', 'extra' => $f25('guide_page', 'field_prod_guide', 'https://other.example.org/page/')]),
    // The old site's host as the import takes it: "www.", a port and no last "/" are the same list.
    $wp(40, 'product', '', ['title' => 'wwwへ', 'name' => 'to-www', 'extra' => $f25('guide_page', 'field_prod_guide', 'https://www.old.example.com:8443/product')]),
    // A post's table (made before the things): the list's address too.
    $wp(63, 'post', '<p>本文。</p>', ['title' => '一覧のお知らせ', 'extra' => $f25('list_link', 'field_post_list', 'https://old.example.com/product/')]),
]);
$links25b = ['version' => 1, 'base' => 'https://old.example.com', 'items' => [
    ['id' => 70, 'type' => 'post', 'status' => 'publish', 'guid' => 'https://old.example.com/?p=70', 'link' => 'https://old.example.com/2026/12/far/', 'date' => '2026-12-01 10:00:00', 'name' => 'far', 'parent' => 0, 'file' => 2],
    ['id' => 99, 'type' => 'product', 'status' => 'publish', 'guid' => 'https://old.example.com/?p=99', 'link' => 'https://old.example.com/product/far/', 'date' => '2026-12-01 10:00:00', 'name' => 'far', 'parent' => 0, 'file' => 2],
    // One the table puts in no file: not said to be in another.
    ['id' => 98, 'type' => 'product', 'status' => 'publish', 'guid' => 'https://old.example.com/?p=98', 'link' => 'https://old.example.com/product/nowhere/', 'date' => '2026-12-01 10:00:00', 'name' => 'nowhere', 'parent' => 0, 'file' => null],
]];
$acfL25b = $acf25;
$acfL25b['posts'][] = ['label' => '一覧へのリンク', 'kind' => 'text', 'how' => 'post', 'from' => 'acf', 'key' => 'field_post_list', 'meta' => 'list_link', 'max' => 500];
$sendL25b = static fn (bool $dryRun): string => json_encode(['name' => 'acf.xml', 'data' => base64_encode($xml25b), 'dryRun' => $dryRun, 'acf' => $acfL25b, 'links' => $links25b]);
[$s, $done25b] = $imp25b->handle('POST', '/api/import', $sendL25b(false), 'chief');
$r25b = $done25b['report'] ?? null;
check($s === 200 && ($r25b['acf'] ?? null) !== null, 'with the table of addresses: 200: ' . json_encode([$s, $done25b['reason'] ?? null, $done25b['message'] ?? null], JSON_UNESCAPED_UNICODE));
check($codes25($entryOf25($r25b, 31)) === ['guide_page:elsewhere', 'related:elsewhere', 'related:missing'], 'a post and a product of another of the export\'s files: said as such, not as missing (one of no file: missing): ' . json_encode($entryOf25($r25b, 31), JSON_UNESCAPED_UNICODE));
check(str_contains(Words::in('ja')->t(AcfValue::NOTES['elsewhere'] ?? ''), '別の WordPress のエクスポートファイル'), 'and in words that say so: ' . Words::in('ja')->t(AcfValue::NOTES['elsewhere'] ?? '(none)'));
check(($fields25($db25b, 'data-product-to-list')['guide_page'] ?? null) === '/product/' && $codes25($entryOf25($r25b, 36)) === [], 'a page link to the old list of the post type: the list the import made (/product/): ' . json_encode([$fields25($db25b, 'data-product-to-list'), $entryOf25($r25b, 36)], JSON_UNESCAPED_UNICODE));
check(($fields25($db25b, 'data-product-to-company')['guide_page'] ?? null) === '/company/' && $codes25($entryOf25($r25b, 37)) === [], 'a page link to a page taken in: its new address: ' . json_encode($fields25($db25b, 'data-product-to-company'), JSON_UNESCAPED_UNICODE));
check(($fields25($db25b, 'data-product-to-gone')['guide_page'] ?? null) === 'https://old.example.com/gone/' && $codes25($entryOf25($r25b, 38)) === ['guide_page:old-address'], 'an address of the old site where nothing was taken in: kept, and said: ' . json_encode([$fields25($db25b, 'data-product-to-gone'), $entryOf25($r25b, 38)], JSON_UNESCAPED_UNICODE));
check(($fields25($db25b, 'data-product-to-other')['guide_page'] ?? null) === 'https://other.example.org/page/' && $codes25($entryOf25($r25b, 39)) === [], 'an address of another site: as it is, nothing said');
check(($fields25($db25b, 'data-product-to-www')['guide_page'] ?? null) === '/product/', 'the old site\'s host with "www.", a port, no last "/": the same list: ' . json_encode($fields25($db25b, 'data-product-to-www'), JSON_UNESCAPED_UNICODE));
$post25b = $sourceOf($db25b, itemOf($r25b, 63)['id'] ?? null);
check(str_contains($post25b, '<Cell>/product/</Cell>') && !str_contains($post25b, 'old.example.com/product'), 'a post\'s table, made before the things: the list\'s address too: ' . $post25b);
// The list's page moved in the editor after the first import, and another page put at its old place
// (#214's review, low 1): a second import's page link to the old list goes where the list is now.
$listId25b = '';
foreach ($r25b['acf']['types'] ?? [] as $t) {
    if (($t['cpt'] ?? null) === 'product') {
        $listId25b = (string) ($t['archive']['id'] ?? '');
    }
}
[$sMoved25b] = $api25b->handle('POST', '/api/pages/' . $listId25b . '/meta', json_encode(['title' => '商品', 'path' => 'items/index.html']), $json);
[$sOther25b] = $api25b->handle('POST', '/api/pages/campaign/load', json_encode(['initialSource' => "<Text>キャンペーン</Text>\n", 'meta' => ['title' => 'キャンペーン', 'path' => 'product/index.html']]), $json);
$xmlMoved25b = $export25([$wp(41, 'product', '', ['title' => '移した一覧へ', 'name' => 'to-moved', 'extra' => $f25('guide_page', 'field_prod_guide', 'https://old.example.com/product/')])]);
[$s, $moved25b] = $imp25b->handle('POST', '/api/import', $send25($xmlMoved25b, false, $acfL25b), 'chief');
check($listId25b !== '' && $sMoved25b === 200 && $sOther25b === 200 && $s === 200 && ($fields25($db25b, 'data-product-to-moved')['guide_page'] ?? null) === '/items/', 'the list moved after the first import, another page at its old place: a second import\'s page link to the old list goes where the list is now (/items/), not to that page: ' . json_encode([$listId25b, $sMoved25b, $sOther25b, $s, $fields25($db25b, 'data-product-to-moved'), $entryOf25($moved25b['report'] ?? null, 41)], JSON_UNESCAPED_UNICODE));
// An old site in a folder (#214's review, info 2): an address of the same host outside the folder is not
// one of its lists (WordPress did not make it): kept, and said as an old address.
[$dbBase25b, , $impBase25b] = $acfSite25('acf-base', $shared25['declaration']);
$xmlBase25b = str_replace(
    ['<wp:base_site_url>https://old.example.com</wp:base_site_url>', '<wp:base_blog_url>https://old.example.com</wp:base_blog_url>'],
    ['<wp:base_site_url>https://old.example.com/wp</wp:base_site_url>', '<wp:base_blog_url>https://old.example.com/wp</wp:base_blog_url>'],
    $export25([
        $wp(42, 'product', '', ['title' => '中の一覧へ', 'name' => 'in-base', 'extra' => $f25('guide_page', 'field_prod_guide', 'https://old.example.com/wp/product/')]),
        $wp(43, 'product', '', ['title' => '外の一覧へ', 'name' => 'out-of-base', 'extra' => $f25('guide_page', 'field_prod_guide', 'https://old.example.com/product/')]),
    ]),
);
[$s, $based25b] = $impBase25b->handle('POST', '/api/import', $send25($xmlBase25b, false, $acfL25b), 'chief');
check($s === 200 && ($fields25($dbBase25b, 'data-product-in-base')['guide_page'] ?? null) === '/product/', 'an old site in /wp: its list\'s address (/wp/product/) goes to the list made: ' . json_encode([$s, $based25b['reason'] ?? null, $fields25($dbBase25b, 'data-product-in-base')], JSON_UNESCAPED_UNICODE));
check(($fields25($dbBase25b, 'data-product-out-of-base')['guide_page'] ?? null) === 'https://old.example.com/product/' && $codes25($entryOf25($based25b['report'] ?? null, 43)) === ['guide_page:old-address'], 'and the same host\'s /product/ outside /wp: not its list; kept and said: ' . json_encode([$fields25($dbBase25b, 'data-product-out-of-base'), $entryOf25($based25b['report'] ?? null, 43)], JSON_UNESCAPED_UNICODE));
[$dbBase25b, $impBase25b] = [null, null];
// Without the table of addresses, as before: the post of the other file is "missing".
[$dbN25b, , $impN25b] = $acfSite25('acf-nolinks', $shared25['declaration']);
[$s, $noLinks25b] = $impN25b->handle('POST', '/api/import', $send25($xml25b, false, $acfL25b), 'chief');
check($s === 200 && $codes25($entryOf25($noLinks25b['report'] ?? null, 31)) === ['guide_page:missing', 'related:missing'], 'without the table of addresses: missing, as before: ' . json_encode($entryOf25($noLinks25b['report'] ?? null, 31), JSON_UNESCAPED_UNICODE));
[$db25b, $api25b, $imp25b, $dbN25b, $impN25b] = [null, null, null, null, null];

// ------------------------------------------------- part 26: a top page as it was made (classic-theme-import.md §3.11)

// The top page the editor makes when it is first opened (nobody wrote in it, never published, not
// taken in from an export): taken as none, so that WordPress's front page becomes the site's top page.
// Its draft is kept as the version before the import; one someone wrote in, published, or taken in
// before stays (part 7: the front page at its slug).
$madeTop = "<Section>\n  <Text>ようこそ</Text>\n</Section>\n";
// As the editor opens it: its source, no names of its own (the editor's http-store sends no meta).
$openTop = static fn (Api $api) => $api->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => $madeTop], JSON_UNESCAPED_UNICODE), $json);
[$db26, $api26] = $siteWithBlog('top-as-made');
$openTop($api26);
$imp26 = new WpImport($db26, $api26, $format, now: $now);
[$status, $c26] = $imp26->handle('POST', '/api/import', $send($blocksXml, true), 'chief');
$front26 = itemOf($c26['report'] ?? ['items' => []], 202);
check($status === 200 && ($front26['id'] ?? null) === 'top' && ($front26['action'] ?? null) === 'create' && kindsOf($front26) === ['became-top'] && ($front26['replaces'] ?? null) === 'top-as-made', 'the check: WordPress\'s front page becomes the top page made as it was: ' . json_encode($front26, JSON_UNESCAPED_UNICODE));
check($db26->query("SELECT draft_source FROM pages WHERE id = 'top'")->fetchColumn() === $madeTop, 'the check writes nothing');
[$status, $d26] = $imp26->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
$top26 = $db26->query("SELECT draft_source, draft_revision, published FROM pages WHERE id = 'top'")->fetch(PDO::FETCH_ASSOC);
$kept26 = $db26->query("SELECT kind, source FROM versions WHERE page = 'top'")->fetchAll(PDO::FETCH_ASSOC);
$meta26 = $db26->query("SELECT title, path FROM page_meta WHERE id = 'top'")->fetch(PDO::FETCH_ASSOC);
check($status === 200 && $top26['draft_source'] !== $madeTop && $top26['published'] === null && (int) $top26['draft_revision'] === 1, 'the import: the top page\'s draft is WordPress\'s front page\'s, not published: ' . json_encode([$status, $top26, $d26['reason'] ?? null], JSON_UNESCAPED_UNICODE));
check($kept26 === [['kind' => 'import', 'source' => $madeTop]], 'its draft as it was made kept as the version before the import: ' . json_encode($kept26, JSON_UNESCAPED_UNICODE));
check(($meta26['path'] ?? null) === 'index.html' && ($meta26['title'] ?? null) === 'ホーム', 'its title WordPress\'s front page\'s, its path the top page\'s: ' . json_encode($meta26, JSON_UNESCAPED_UNICODE));
check($db26->query('SELECT page FROM wp_import_items WHERE wp_id = 202')->fetchColumn() === 'top', 'and remembered as taken in from it');
// Another export's front page: the top page taken in before stays (front-page).
$other26 = str_replace(['https://old.example.com/?page_id=202', '<wp:post_id>202</wp:post_id>'], ['https://old.example.com/?page_id=902', '<wp:post_id>902</wp:post_id>'], $blocksXml);
[$status, $o26] = $imp26->handle('POST', '/api/import', $send($other26, true, 'other.xml'), 'chief');
check($status === 200 && (itemOf($o26['report'] ?? ['items' => []], 902)['id'] ?? 'top') !== 'top' && kindsOf(itemOf($o26['report'] ?? ['items' => []], 902)) === ['front-page'], 'a top page taken in from an export stays: ' . json_encode(itemOf($o26['report'] ?? ['items' => []], 902), JSON_UNESCAPED_UNICODE));
// A top page published, or someone wrote in it between the check and the import: not taken.
[$db26p, $api26p] = $siteWithBlog('top-published');
$api26p->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => $madeTop, 'meta' => ['title' => 'トップページ', 'path' => 'index.html']], JSON_UNESCAPED_UNICODE), $json);
$api26p->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
[$status, $p26] = (new WpImport($db26p, $api26p, $format, now: $now))->handle('POST', '/api/import', $send($blocksXml, true), 'chief');
check(kindsOf(itemOf($p26['report'] ?? ['items' => []], 202)) === ['front-page'], 'a top page published stays');
[$db26r, $api26r] = $siteWithBlog('top-race');
$openTop($api26r);
$racing26 = new WpImport($db26r, $api26r, $format, now: $now, testHook: static function (string $at) use ($api26r, $json): void {
    if ($at === 'planned') {
        $api26r->handle('POST', '/api/pages/top/draft', json_encode(['source' => "<Text>今書いた</Text>\n", 'baseRevision' => 0], JSON_UNESCAPED_UNICODE), $json);
    }
});
[$status, $r26] = $racing26->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
check($status === 409 && ($r26['reason'] ?? null) === 'import-busy' && $db26r->query("SELECT draft_source FROM pages WHERE id = 'top'")->fetchColumn() === "<Text>今書いた</Text>\n", 'written in after the check: nothing imported (409), what was written stays: ' . json_encode([$status, $r26['reason'] ?? null]));
// The review of 5d8f228, low-1: a top page given only a title and a description (POST …/meta, a writer
// may: neither its time saved nor a version) is written in; its names stay, the front page a page.
[$db26m, $api26m] = $siteWithBlog('top-named');
$openTop($api26m);
$api26m->handle('POST', '/api/pages/top/meta', json_encode(['title' => '書き手が付けた題', 'description' => '書き手が書いた説明'], JSON_UNESCAPED_UNICODE), $json);
[$status, $m26] = (new WpImport($db26m, $api26m, $format, now: $now))->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
$named26 = $db26m->query("SELECT title, description FROM page_meta WHERE id = 'top'")->fetch(PDO::FETCH_ASSOC);
check($status === 200 && kindsOf(itemOf($m26['report'] ?? ['items' => []], 202)) === ['front-page'] && $named26 === ['title' => '書き手が付けた題', 'description' => '書き手が書いた説明'] && $db26m->query("SELECT draft_source FROM pages WHERE id = 'top'")->fetchColumn() === $madeTop, 'low-1: a top page given a title and a description stays, with them; the front page a page: ' . json_encode([$status, $named26, kindsOf(itemOf($m26['report'] ?? ['items' => []], 202))], JSON_UNESCAPED_UNICODE));
// Low-2: a top page made with its words and names, as the zip of a site's source makes a new page
// (SiteSource: load with its title and path, never saved): not as the editor made it; it stays.
[$db26z, $api26z] = $siteWithBlog('top-from-zip');
$api26z->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Section>\n  <Text>zip からのトップ</Text>\n</Section>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']], JSON_UNESCAPED_UNICODE), $json);
[$status, $z26] = (new WpImport($db26z, $api26z, $format, now: $now))->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
check($status === 200 && kindsOf(itemOf($z26['report'] ?? ['items' => []], 202)) === ['front-page'] && $db26z->query("SELECT draft_source FROM pages WHERE id = 'top'")->fetchColumn() === "<Section>\n  <Text>zip からのトップ</Text>\n</Section>\n" && $db26z->query("SELECT COUNT(*) FROM versions WHERE page = 'top'")->fetchColumn() == 0, 'low-2: a top page made with its names (as a site\'s zip makes one) stays: ' . json_encode([$status, kindsOf(itemOf($z26['report'] ?? ['items' => []], 202))]));
$db26 = $api26 = $imp26 = $db26p = $api26p = $db26r = $api26r = $racing26 = $db26m = $api26m = $db26z = $api26z = null;

// ------------------------------------------------- part 27: a body counted before it is decoded (the review of D3, low)

// A body within the screen's limit may decode to some 60 times its bytes (a list of [0], an array
// each): 1.4 million of them (5.6 MB) in "acf" ran 128M out in json_decode, before its size or its
// pairs were counted; so in "links", "yoast" or "forms". What decoding would take is counted first,
// outside the strings (Api::jsonFits): past half the memory left, 413, before it is decoded.
$dense27 = '[' . rtrim(str_repeat('[0],', 150_000), ',') . ']';
$fits27 = method_exists(Api::class, 'jsonFits') ? static fn (string $j): bool => Api::jsonFits($j, 100 * 1048576) : static fn (string $j): ?bool => null;
check($fits27($dense27) === false, 'a list of 150,000 [0] (0.6 MB, some 35 MB decoded) where 100 MB is left: it does not fit');
check($fits27(json_encode(['s' => str_repeat('[0],{"a":1},', 150_000)])) === true, 'the same characters in a string are words: not counted');
check($fits27(json_encode(['s' => str_repeat('\\"[0],', 150_000)])) === true, 'nor after a quote escaped in the string');
check($fits27('{"a":"\\\\","b":' . $dense27 . '}') === false, 'a string ending in a backslash (escaped) ends at its quote: what follows is counted');
$links27 = json_encode(['version' => 1, 'base' => 'https://old.example.com', 'items' => array_map(static fn (int $i): array => ['id' => $i, 'type' => 'post', 'status' => 'publish', 'guid' => 'https://old.example.com/?p=' . $i, 'link' => 'https://old.example.com/2020/01/post-' . $i . '/', 'date' => '2020-01-01 00:00:00', 'name' => 'post-' . $i, 'parent' => 0, 'file' => null], range(1, 20_000))], JSON_UNESCAPED_SLASHES);
check($fits27($links27) === true && $fits27(json_encode(['data' => base64_encode(str_repeat("\xff", 6_290_000))])) === true, 'what the screen sends fits: a table of 20,000 addresses (4.4 MB, 26 MB decoded), a file\'s base64 at the limit');
unset($links27);
// At 128M, as the review sent them, each in a PHP of its own: refused (413, said), never PHP run out.
$send27 = <<<'PHP'
    $dense = '[' . rtrim(str_repeat('[0],', 1_400_000), ',') . ']';
    $data = base64_encode($export([$item(1, '<p>x</p>')]));
    $value = ['acf' => '{"v":1,"types":[],"posts":[{"label":"c","kind":"text","how":"choices","from":"acf","key":"field_c","meta":"c","max":500,"map":' . $dense . '}],"pages":[]}', 'links' => '{"version":1,"base":"https://old.example.com","items":' . $dense . '}', 'yoast' => '{"version":1,"posts":' . $dense . '}', 'forms' => $dense, 'blocks' => $dense][KEY];
    unset($dense);
    [$s, $r] = KEY === 'blocks'
        ? $imp->handle('POST', '/api/import/blocks', '{"base":"https://old.example.com","items":[{"key":"a","markup":"<p>a</p>"}],"links":{"version":1,"base":"https://old.example.com","items":' . $value . '}}', 'chief')
        : $imp->handle('POST', '/api/import', '{"name":"e.xml","data":"' . $data . '","dryRun":true,"' . KEY . '":' . $value . '}', 'chief');
    echo json_encode([$s, $r['reason'] ?? null, $r['message'] ?? ''], JSON_UNESCAPED_UNICODE);
    PHP;
foreach (['acf', 'links', 'yoast', 'forms', 'blocks'] as $key) {
    [$code27, $out27] = $isolated(str_replace('KEY', var_export($key, true), $send27), '128M');
    $got27 = json_decode($out27, true);
    check($code27 === 0 && ($got27[0] ?? null) === 413 && ($got27[1] ?? null) === 'import-too-large' && str_contains($got27[2] ?? '', '大きすぎます') && str_ends_with($got27[2] ?? '', '。'), "1,400,000 [0] (5.6 MB) in {$key}, at 128M: 413, said, never PHP run out: " . ($got27 === null ? $code27 . ' ' . substr($out27, 0, 200) : json_encode($got27, JSON_UNESCAPED_UNICODE)));
}
// And a table of 20,000 addresses with a file, at 128M, is taken as before.
[$code27, $out27] = $isolated(<<<'PHP'
    $data = base64_encode($export([$item(1, '<p>x</p>')]));
    $links = json_encode(['version' => 1, 'base' => 'https://old.example.com', 'items' => array_map(static fn (int $i): array => ['id' => $i, 'type' => 'post', 'status' => 'publish', 'guid' => 'https://old.example.com/?p=' . $i, 'link' => 'https://old.example.com/2020/01/post-' . $i . '/', 'date' => '2020-01-01 00:00:00', 'name' => 'post-' . $i, 'parent' => 0, 'file' => null], range(1, 20_000))], JSON_UNESCAPED_SLASHES);
    [$s, $r] = $imp->handle('POST', '/api/import', '{"name":"e.xml","data":"' . $data . '","dryRun":true,"links":' . $links . '}', 'chief');
    echo json_encode([$s, $r['reason'] ?? null, count($r['report']['items'] ?? [])]);
    PHP, '128M');
check($code27 === 0 && json_decode($out27, true) === [200, null, 1], 'a table of 20,000 addresses (4.4 MB) with a file, at 128M: taken as before: ' . $code27 . ' ' . substr($out27, 0, 200));

// ------------------------------------------------- part 28: a post's title with the posts' layout published (classic-theme-import.md §8.3 の 2)

// While the posts' layout is published, a post's title is the layout's PostTitle: the import writes no
// heading 1 of it in the post's text (as the editor's new post then). The pages keep theirs. A site
// whose posts' layout is a draft only, or that has none: as before (the heading 1 first).
$xml28 = $export([
    $wp(1, 'post', '<p>記事の本文。</p>', ['title' => '記事の題', 'name' => 'post-one']),
    $wp(2, 'page', '<p>ページの本文。</p>', ['title' => 'ページの題', 'name' => 'page-one']),
    $wp(3, 'post', '', ['title' => '本文の無い記事', 'name' => 'post-empty', 'date' => '2024-01-03 03:04:05']),
]);
/** The site's import of $xml28 (checked, then taken in): [the check's report, the import's, wp id => the draft made, the site]. */
$import28 = static function (string $name, ?string $layout, bool $publish) use ($siteWithBlog, $format, $now, $send, $xml28, $json): array {
    [$db, $api] = $siteWithBlog($name);
    if ($layout !== null) {
        $api->handle('POST', '/api/pages/part-post/load', json_encode(['initialSource' => $layout]), $json);
        if ($publish) {
            $api->handle('POST', '/api/pages/part-post/publish', json_encode(['revision' => (int) $db->query("SELECT draft_revision FROM pages WHERE id = 'part-post'")->fetchColumn()]), $json);
        }
    }
    $imp = new WpImport($db, $api, $format, now: $now);
    [, $check] = $imp->handle('POST', '/api/import', $send($xml28, true), 'chief');
    [, $done] = $imp->handle('POST', '/api/import', $send($xml28, false), 'chief');
    $made = [];
    foreach ([1, 2, 3] as $wpId) {
        $id = itemOf($done['report'] ?? ['items' => []], $wpId)['id'] ?? '';
        $made[$wpId] = (string) $db->query('SELECT draft_source FROM pages WHERE id = ' . $db->quote($id))->fetchColumn();
    }
    return [$check['report'] ?? null, $done['report'] ?? null, $made, $api];
};
$layout28 = "<Stack>\n  <PostTitle />\n  <Content />\n</Stack>\n";
[, , $none28, $apiNone28] = $import28('title-none', null, false);
[, , $draft28, $apiDraft28] = $import28('title-draft', $layout28, false);
[$check28, $done28, $in28, $apiIn28] = $import28('title-in', $layout28, true);
check(!$apiNone28->postsInLayout() && str_contains($none28[1], "    <Heading level=\"1\">記事の題</Heading>\n") && str_contains($none28[3], '<Heading level="1">本文の無い記事</Heading>'), 'no posts\' layout: a post\'s text starts with its title, as before: ' . json_encode($none28[1], JSON_UNESCAPED_UNICODE));
check(!$apiDraft28->postsInLayout() && $draft28 === $none28, 'the posts\' layout as a draft only: the same, to the byte');
check($apiIn28->postsInLayout() && $in28[1] === str_replace("    <Heading level=\"1\">記事の題</Heading>\n", '', $none28[1]) && !str_contains($in28[1], 'Heading'),
    'the posts\' layout published: a post\'s text without its title (as before, the heading 1 alone left out): ' . json_encode($in28[1], JSON_UNESCAPED_UNICODE));
check($in28[2] === $none28[2] && str_contains($in28[2], '<Heading level="1">ページの題</Heading>'), 'a page keeps its title as its heading 1');
check($in28[3] !== '' && $format->serializeCanonical($format->parse($in28[3])) === $in28[3] && !str_contains($in28[3], 'Heading') && !str_contains($in28[3], '本文の無い記事'),
    'a post of no text: its section and group alone, read back as written: ' . json_encode($in28[3]));
check(is_array($check28) && is_array($done28) && $check28['counts']['create'] === $done28['counts']['create'] && $done28['counts']['createPosts'] === 2 && $done28['counts']['createPages'] === 1, 'the check and the import make the same: two posts, one page');
$apiNone28 = $apiDraft28 = $apiIn28 = null;

// ------------------------------------------------- part 29: WordPress's [audio], [video] and [playlist]; page builders (wp-import.md §4.2, §4.4)

$buildersXml = (string) file_get_contents($fixtures . '/builders.xml');
[$db29, $api29] = $siteWithBlog('builders');
$imp29 = new WpImport($db29, $api29, $format, now: $now);
[$status, $dry29] = $imp29->handle('POST', '/api/import', $send($buildersXml, true, 'builders.xml'), 'chief');
$builder29 = static function (array $report, int $wp): ?string {
    foreach (itemOf($report, $wp)['notes'] ?? [] as $n) {
        if ($n['kind'] === 'page-builder') {
            return $n['detail'];
        }
    }
    return null;
};
$found29 = array_map(static fn (int $wp): ?string => $builder29($dry29['report'] ?? [], $wp), [301, 310, 311, 312, 313, 314, 315, 316]);
check($status === 200 && $found29 === [null, 'WPBakery Page Builder', 'Elementor', 'Divi Builder', 'Beaver Builder', 'Elementor・Oxygen', null, null], 'page builders found by their meta or shortcodes, each named; a builder\'s shortcode as words and meta left behind are not: ' . json_encode($found29, JSON_UNESCAPED_UNICODE));
check(in_array('page-builder', array_column(itemOf($dry29['report'], 310)['notes'] ?? [], 'kind'), true) && in_array('shortcode', array_column(itemOf($dry29['report'], 310)['notes'] ?? [], 'kind'), true), 'a builder\'s page: said, its shortcodes too (as before)');
[$status, $done29] = $imp29->handle('POST', '/api/import', $send($buildersXml, false, 'builders.xml'), 'chief');
$source29 = static fn (int $wp): string => (string) $db29->query("SELECT draft_source FROM pages WHERE id = '" . (itemOf($done29['report'] ?? [], $wp)['id'] ?? '') . "'")->fetchColumn();
$s29 = $source29(301);
$kinds29 = array_column(itemOf($done29['report'] ?? [], 301)['notes'] ?? [], 'kind');
check($status === 200 && str_contains($s29, '<Link href="https://old.example.com/wp-content/uploads/2024/06/talk.mp3">音声：talk.mp3</Link>') && str_contains($s29, '<Link href="https://old.example.com/wp-content/uploads/2024/06/lesson.mp4">動画：lesson.mp4</Link>'), '[audio] and [video] (an address from the root read as the old site\'s): links to the old site\'s files: ' . $s29);
check(str_contains($s29, '<Embed src="https://www.youtube-nocookie.com/embed/abcdefghijk" title="YouTube の動画" />'), '[video] of YouTube: embedded');
check(substr_count($s29, '音声：talk.mp3') === 2 && substr_count($s29, '動画：lesson.mp4') === 2 && !str_contains($s29, '音声：lesson.mp4') && !str_contains($s29, 'room.jpg'), '[playlist ids]: each attachment of its kind (a video not in a playlist of audio); [playlist type="video"]: the post\'s videos (not its picture)');
check(str_contains($s29, '<Text>[audio] は、音声のショートコードの書き方の例です。</Text>') && in_array('media', $kinds29, true) && !in_array('shortcode', $kinds29, true), '[[audio]] is the words [audio]; the files said (media), no shortcode left: ' . json_encode($kinds29));
check($builder29($done29['report'] ?? [], 311) === 'Elementor' && str_contains($source29(311), 'ピアノとギターのレッスンがあります。'), 'the import says the builder too, the words of the page kept');
// Hostile: a script's address, one from the root of another host, attachments that are not there or many
// times over, ten thousand never closed, a long address; never read on to the end, never a script's link.
$content29 = new WpContent($format, WpContent::sanitizerFor($format), [1 => ['url' => 'https://old.example.com/wp-content/uploads/a.mp3', 'alt' => '', 'parent' => 5]], [], static fn (string $u): ?string => null, ['old.example.com'], 'https://old.example.com');
$m29 = $content29->page('音', '[audio src="javascript:alert(1)"][video mp4="//evil.example/x.mp4"][playlist ids="99999,-1,abc"][playlist ids="' . implode(',', array_fill(0, 2000, 1)) . '"]', 'narrow', null, 'https://old.example.com/?p=5', 5);
check(!str_contains($m29['source'], 'javascript:') && str_contains($m29['source'], 'href="https://evil.example/x.mp4"') && substr_count($m29['source'], '音声：a.mp3') === 1 && str_contains($m29['source'], '[playlist ids="99999,-1,abc"]') && in_array('shortcode', array_column($m29['notes'], 'kind'), true), 'a script\'s address not linked; one from another host\'s root made https; an attachment once; none there left as words (said): ' . $m29['source']);
$t29 = microtime(true);
$m29b = $content29->page('音', str_repeat('[video]', 10_000) . str_repeat('[audio src="x', 3000) . '[audio mp3="https://old.example.com/' . str_repeat('a', 100_000) . '.mp3"]', 'narrow', null, 'https://old.example.com/?p=6', 6);
check(microtime(true) - $t29 < 10 && is_string($m29b['source']), 'ten thousand [video] never closed and a long address: made in time (' . round(microtime(true) - $t29, 2) . ' s)');
// A builder's design as large as a real one (Elementor's data of 200,000 bytes, past Wxr's MAX_TEXT, read
// as empty before): the file is taken, both pages made and said, in Elementor's mode or by its data alone.
// The blocks that hold a builder's layout (Divi 5's, SiteOrigin's) are its marks too; a library of blocks,
// and a block whose name only starts so, are not.
$big29 = '[' . str_repeat('{"id":"a1b2c3","elType":"widget","settings":{"title":"x"}},', 3400) . '{}]';
$meta29 = static fn (array $kv): string => implode('', array_map(static fn (string $k, string $v): string => '<wp:postmeta><wp:meta_key><![CDATA[' . $k . ']]></wp:meta_key><wp:meta_value><![CDATA[' . $v . ']]></wp:meta_value></wp:postmeta>', array_keys($kv), $kv));
$xml29 = $export([
    $wp(401, 'page', '<div class="elementor"><p>大きなページ</p></div>', ['extra' => $meta29(['_elementor_edit_mode' => 'builder', '_elementor_data' => $big29])]),
    $wp(402, 'page', '<div class="elementor"><p>モードの無いページ</p></div>', ['extra' => $meta29(['_elementor_data' => $big29])]),
    $wp(403, 'page', '<!-- wp:divi/section --><!-- wp:divi/text {"content":"x"} /--><!-- /wp:divi/section --><!-- wp:paragraph --><p>Divi 5</p><!-- /wp:paragraph -->'),
    $wp(404, 'page', '<!-- wp:siteorigin-panels/layout-block {"panelsData":{}} /--><!-- wp:paragraph --><p>SiteOrigin</p><!-- /wp:paragraph -->'),
    $wp(405, 'page', '<!-- wp:kadence/rowlayout --><div class="kb-row"><p>Kadence</p></div><!-- /wp:kadence/rowlayout --><!-- wp:divider-blocks/line /--><!-- wp:paragraph --><p>&lt;!-- wp:divi/section --&gt;</p><!-- /wp:paragraph -->'),
]);
[$db29b, $api29b] = $siteWithBlog('builders-big');
$imp29b = new WpImport($db29b, $api29b, $format, now: $now);
[$status, $big29r] = $imp29b->handle('POST', '/api/import', $send($xml29, true, 'big.xml'), 'chief');
check(strlen($big29) > 200_000 && $status === 200 && itemOf($big29r['report'] ?? [], 401)['action'] === 'create' && itemOf($big29r['report'] ?? [], 402)['action'] === 'create' && $builder29($big29r['report'], 401) === 'Elementor', 'Elementor\'s data of ' . strlen($big29) . ' bytes: the file taken, both pages made, the one in its mode said: ' . json_encode([$status, $builder29($big29r['report'] ?? [], 401), $builder29($big29r['report'] ?? [], 402), $big29r['reason'] ?? null], JSON_UNESCAPED_UNICODE));
check($builder29($big29r['report'], 402) === 'Elementor', 'its data alone (past the text Wxr reads whole) with "elementor" in the page: said too');
check($builder29($big29r['report'], 403) === 'Divi Builder' && $builder29($big29r['report'], 404) === 'SiteOrigin Page Builder' && $builder29($big29r['report'], 405) === null && in_array('plugin-block', kindsOf(itemOf($big29r['report'], 405)), true), 'the blocks of a builder\'s layout are its marks; a library of blocks, a name that only starts so and the words of one are not: ' . json_encode([$builder29($big29r['report'], 403), $builder29($big29r['report'], 404), $builder29($big29r['report'], 405), kindsOf(itemOf($big29r['report'], 405))], JSON_UNESCAPED_UNICODE));
$db29 = $api29 = $imp29 = $content29 = $db29b = $api29b = $imp29b = null;
// ------------------------------------------------- part 30: SEO SIMPLE PACK's title and description (post meta, wp-import.md §12.6)

// Its post meta as WordPress exports it (no plugin's files: the keys and snippet tags as its documents
// say them). The site's name is the WXR's (channel title "old").
$meta30 = static fn (array $pairs): string => implode('', array_map(static fn (string $k, string $v): string => '<wp:postmeta><wp:meta_key><![CDATA[' . $k . ']]></wp:meta_key><wp:meta_value><![CDATA[' . $v . ']]></wp:meta_value></wp:postmeta>', array_keys($pairs), $pairs));
$xml30 = $export([
    $wp(1, 'post', '<p>本文。</p>', ['title' => '春のセール', 'name' => 'spring', 'extra' => $meta30(['ssp_meta_description' => '%_page_title_%のご案内です（%_site_title_%）。', 'ssp_meta_title' => '%_page_title_% %_sep_% %_site_title_%', 'ssp_meta_robots' => 'noindex'])]),
    $wp(2, 'post', '<p>本文。</p>', ['title' => '夏のセール', 'name' => 'summer', 'extra' => $meta30(['ssp_meta_title' => '特別な  タイトル'])]),
    $wp(3, 'page', '<p>本文。</p>', ['title' => '会社概要', 'name' => 'company', 'extra' => $meta30(['ssp_meta_title' => '%_page_title_%', 'ssp_meta_description' => '会社の概要です。'])]),
    $wp(4, 'post', '<p>本文。</p>', ['title' => '両方', 'name' => 'both', 'extra' => $meta30(['_yoast_wpseo_metadesc' => 'Yoast の説明文です。', 'ssp_meta_description' => 'SSP の説明文です。'])]),
    $wp(5, 'post', '<p>本文。</p>', ['title' => '同じ', 'name' => 'same', 'extra' => $meta30(['_yoast_wpseo_metadesc' => '同じ説明文です。', 'ssp_meta_description' => ' 同じ説明文です。 '])]),
    $wp(6, 'post', '<p>本文。</p>', ['title' => '残るタグ', 'name' => 'tags', 'extra' => $meta30(['ssp_meta_description' => '%_tagline_% の店です。'])]),
    $wp(7, 'post', '<p>本文。</p>', ['title' => '空白', 'name' => 'blank', 'extra' => $meta30(['ssp_meta_description' => "  \n "])]),
    $wp(8, 'post', '<p>本文。</p>', ['title' => '危ない', 'name' => 'hostile', 'extra' => $meta30(['ssp_meta_description' => "<script>alert(1)</script>説明\x7f文\t\r\nです。" . str_repeat('長', 400), 'ssp_meta_title' => '<b>太字</b>'])]),
]);
[$db30, $api30] = $siteWithBlog('ssp');
$imp30 = new WpImport($db30, $api30, $format, now: $now);
[$s, $check30] = $imp30->handle('POST', '/api/import', $send($xml30, true), 'chief');
[$s2, $done30] = $imp30->handle('POST', '/api/import', $send($xml30, false), 'chief');
$r30 = $done30['report'] ?? ['items' => []];
$desc30 = static fn (int $wp): ?string => ($d = $db30->query('SELECT description FROM page_meta WHERE id = ' . $db30->quote((string) (itemOf($r30, $wp)['id'] ?? '')))->fetchColumn()) === false ? null : (string) $d;
$note30 = static fn (int $wp, string $kind): ?string => array_values(array_filter(itemOf($r30, $wp)['notes'] ?? [], static fn (array $n): bool => $n['kind'] === $kind))[0]['detail'] ?? null;
check($s === 200 && $s2 === 200 && array_map(static fn (array $i): array => kindsOf($i), $check30['report']['items'] ?? []) === array_map(static fn (array $i): array => kindsOf($i), $r30['items']), 'the check says what the import does: ' . $s . ' ' . mb_substr((string) json_encode($check30['message'] ?? null, JSON_UNESCAPED_UNICODE), 0, 300));
check($desc30(1) === '春のセールのご案内です（old）。' && $desc30(3) === '会社の概要です。', 'its description goes in, the page\'s title and the site\'s name filled: ' . json_encode([$desc30(1), $desc30(3)], JSON_UNESCAPED_UNICODE));
check($note30(1, 'ssp-title-variables') === '春のセール %_sep_% old' && $note30(2, 'ssp-title') === '特別な タイトル' && array_intersect(kindsOf(itemOf($r30, 3)), ['ssp-title', 'ssp-title-variables']) === [], 'its title for search results: said, with its separator left and said as a tag; one that is the page\'s title not said: ' . json_encode([kindsOf(itemOf($r30, 1)), kindsOf(itemOf($r30, 2)), kindsOf(itemOf($r30, 3))]));
check($desc30(4) === 'Yoast の説明文です。' && $note30(4, 'seo-other') === 'SEO SIMPLE PACK：SSP の説明文です。' && $desc30(5) === '同じ説明文です。' && !in_array('seo-other', kindsOf(itemOf($r30, 5)), true), 'both: Yoast SEO\'s first, SEO SIMPLE PACK\'s said when it is not the same: ' . json_encode([$desc30(4), kindsOf(itemOf($r30, 5))], JSON_UNESCAPED_UNICODE));
check($desc30(6) === '%_tagline_% の店です。' && $note30(6, 'ssp-variables') === '%_tagline_% の店です。' && !in_array('yoast-variables', kindsOf(itemOf($r30, 6)), true), 'a tag this import does not know is left, and said as SEO SIMPLE PACK\'s');
check($desc30(7) === '' && ($r30['ssp'] ?? null) === ['used' => 4], 'a description of spaces only is none; the report counts the pages its description went to: ' . json_encode($r30['ssp'] ?? null));
$hostile30 = (string) $desc30(8);
check(!str_contains($hostile30, '<') && !str_contains($hostile30, 'script') && preg_match('/[\x00-\x1f\x7f]/', $hostile30) === 0 && mb_strlen($hostile30) === 300 && in_array('description-long', kindsOf(itemOf($r30, 8)), true) && $note30(8, 'ssp-title') === '太字', 'the old site\'s words as Yoast SEO\'s are read: no markup, no control characters, 300 characters at most: ' . json_encode(mb_substr($hostile30, 0, 20), JSON_UNESCAPED_UNICODE));
// (ssp_meta_robots is read since B11, wp-import.md §12.9: no longer a custom field.)
check(array_column($r30['others']['customFields'] ?? [], 'key') === [], 'its keys read are not custom fields: ' . json_encode($r30['others']['customFields'] ?? null));
check(!isset($r30['yoast']) && !isset(($plain20['report'] ?? [])['ssp']), 'no "yoast" without Yoast\'s data; no "ssp" where none of its descriptions went in');
// With Yoast's data (as its export writes it), on a site of its own: Yoast's description of the post first, SSP's said.
[$db30, $api30] = $siteWithBlog('ssp-yoast');
$imp30 = new WpImport($db30, $api30, $format, now: $now);
[$s, $y30] = $imp30->handle('POST', '/api/import', json_encode(['name' => 'export.xml', 'data' => base64_encode($xml30), 'dryRun' => true, 'yoast' => ['version' => 1, 'plugin' => '26.0', 'titles' => [], 'posts' => [['id' => 1, 'type' => 'post', 'title' => '', 'description' => 'Yoast が書き出す説明文。', 'noindex' => false]]]]), 'chief');
$item30 = itemOf($y30['report'] ?? ['items' => []], 1);
check($s === 200 && array_values(array_filter($item30['notes'] ?? [], static fn (array $n): bool => $n['kind'] === 'seo-other'))[0]['detail'] === 'SEO SIMPLE PACK：春のセールのご案内です（old）。' && ($y30['report']['yoast'] ?? null) === ['posts' => 1, 'used' => 1] && ($y30['report']['ssp'] ?? null) === ['used' => 3], 'Yoast\'s data first: the post\'s description is Yoast\'s, SSP\'s said: ' . json_encode([kindsOf($item30), $y30['report']['ssp'] ?? null]));
[$db30, $api30, $imp30] = [null, null, null];

// ------------------------------------------------- part 31: All in One SEO's data (plugins/aioseo.json, wp-import.md §12.7)

// Its values as the migration plugin writes them (made up here: no plugin's files). Post 1 has a title
// of its own and a description; page 3's id is given as a post's (another kind: not used); post 4 has
// Yoast's post meta too; post 6 is not in it.
$aioseo31 = ['version' => 1, 'plugin' => '4.9.8', 'unread' => 2, 'posts' => [
    ['id' => 1, 'type' => 'post', 'title' => '春のセール | old', 'description' => 'All in One SEO の説明文です。', 'noindex' => false, 'canonical' => 'https://old.example.com/?p=1'],
    ['id' => 2, 'type' => 'post', 'title' => '', 'description' => '夏の説明文です。', 'noindex' => true, 'canonical' => ''],
    ['id' => 3, 'type' => 'post', 'title' => '別の種類', 'description' => '使わない説明文です。', 'noindex' => false, 'canonical' => ''],
    ['id' => 4, 'type' => 'post', 'title' => '両方', 'description' => 'AIOSEO の説明文です。', 'noindex' => false, 'canonical' => ''],
]];
$send31 = static fn (array $aioseo, bool $dryRun = true, array $more = []): string => json_encode(['name' => 'export.xml', 'data' => base64_encode($xml30), 'dryRun' => $dryRun, 'aioseo' => $aioseo] + $more);
[$db31, $api31] = $siteWithBlog('aioseo');
$imp31 = new WpImport($db31, $api31, $format, now: $now);
[$s, $done31] = $imp31->handle('POST', '/api/import', $send31($aioseo31, false), 'chief');
$r31 = $done31['report'] ?? ['items' => []];
$desc31 = static fn (int $wp): ?string => ($d = $db31->query('SELECT description FROM page_meta WHERE id = ' . $db31->quote((string) (itemOf($r31, $wp)['id'] ?? '')))->fetchColumn()) === false ? null : (string) $d;
$note31 = static fn (int $wp, string $kind): ?string => array_values(array_filter(itemOf($r31, $wp)['notes'] ?? [], static fn (array $n): bool => $n['kind'] === $kind))[0]['detail'] ?? null;
check($s === 200 && $desc31(1) === 'All in One SEO の説明文です。' && $note31(1, 'seo-other') === 'SEO SIMPLE PACK：春のセールのご案内です（old）。', 'its description as it wrote it out goes in, before SEO SIMPLE PACK\'s (said): ' . json_encode([$s, $desc31(1), kindsOf(itemOf($r31, 1))], JSON_UNESCAPED_UNICODE));
check($note31(1, 'aioseo-title') === '春のセール | old' && $desc31(2) === '夏の説明文です。' && !in_array('aioseo-title', kindsOf(itemOf($r31, 2)), true), 'its title of the post\'s own is said; none without one');
check($desc31(3) === '会社の概要です。' && !in_array('aioseo-title', kindsOf(itemOf($r31, 3)), true), 'a post of another kind with the page\'s id is not the page\'s');
check($desc31(4) === 'AIOSEO の説明文です。' && $note31(4, 'seo-other') === 'Yoast SEO：Yoast の説明文です。' && !in_array('aioseo-title', kindsOf(itemOf($r31, 4)), true), 'before Yoast SEO\'s post meta (said); a title that is the page\'s not said: ' . json_encode([$desc31(4), kindsOf(itemOf($r31, 4))], JSON_UNESCAPED_UNICODE));
check(($r31['aioseo'] ?? null) === ['posts' => 4, 'used' => 3, 'unread' => 2] && ($r31['ssp'] ?? null) === ['used' => 3], 'the report: its posts, the pages its values went to, those it could not read: ' . json_encode([$r31['aioseo'] ?? null, $r31['ssp'] ?? null]));
check(!str_contains((string) $desc31(1), '%') && !in_array('yoast-variables', kindsOf(itemOf($r31, 1)), true), 'its words are not read for another plugin\'s variables');
// Yoast's data first, when both were sent (two plugins active at once).
[$db31b, $api31b] = $siteWithBlog('aioseo-yoast');
[$s, $both31] = (new WpImport($db31b, $api31b, $format, now: $now))->handle('POST', '/api/import', $send31($aioseo31, true, ['yoast' => ['version' => 1, 'plugin' => '26.0', 'titles' => [], 'posts' => [['id' => 2, 'type' => 'post', 'title' => '', 'description' => 'Yoast が書き出す説明文。', 'noindex' => false]]]]), 'chief');
$item31 = itemOf($both31['report'] ?? ['items' => []], 2);
check($s === 200 && array_values(array_filter($item31['notes'] ?? [], static fn (array $n): bool => $n['kind'] === 'seo-other'))[0]['detail'] === 'All in One SEO：夏の説明文です。' && ($both31['report']['aioseo']['used'] ?? null) === 2, 'Yoast\'s data before All in One SEO\'s: ' . json_encode([kindsOf($item31), $both31['report']['aioseo'] ?? null]));
[$db31b, $api31b] = [null, null];
// Its data is the sender's (a migration source taken over writes what it likes): checked again here, as Yoast's.
[$db31c, $api31c] = $siteWithBlog('aioseo-checked');
$imp31c = new WpImport($db31c, $api31c, $format, now: $now);
$post31 = $aioseo31['posts'][0];
$said31 = [];
foreach ([
    'version' => ['version' => 2] + $aioseo31,
    'plugin' => ['plugin' => str_repeat('9', 51)] + $aioseo31,
    'unread' => ['unread' => -1] + $aioseo31,
    'posts' => ['posts' => ['a' => $post31]] + $aioseo31,
    'posts[0].title' => ['posts' => [['title' => str_repeat('長', 10_001)] + $post31]] + $aioseo31,
    'posts[0].description' => ['posts' => [['description' => null] + $post31]] + $aioseo31,
    'posts[1].id' => ['posts' => [$post31, $post31]] + $aioseo31,
    'posts[0].type' => ['posts' => [['type' => 'Post'] + $post31]] + $aioseo31,
    'posts[0].noindex' => ['posts' => [['noindex' => 'no'] + $post31]] + $aioseo31,
] as $where => $bad) {
    [$status, $reply] = $imp31c->handle('POST', '/api/import', $send31($bad), 'chief');
    $said31[] = (string) ($reply['message'] ?? '');
    check($status === 422 && ($reply['code'] ?? null) === 'aioseo' && str_contains($reply['message'] ?? '', '（詳細: ' . $where . '）'), "All in One SEO's data that is not that is refused, saying where ({$where}): {$status}");
}
foreach (['javascript:alert(1)', 'JAVASCRIPT:alert(1)', 'data:text/html,x', '//evil.example.com/', '/relative', "https://old.example.com/a\tb", "https://old.example.com/a\x00b", "https://old.example.com/a b", 'https://old.example.com/' . str_repeat('a', 2048), 'mailto:a@example.com', 1] as $canonical) {
    [$status, $reply] = $imp31c->handle('POST', '/api/import', $send31(['posts' => [['canonical' => $canonical] + $post31]] + $aioseo31), 'chief');
    $said31[] = (string) ($reply['message'] ?? '');
    check($status === 422 && ($reply['code'] ?? null) === 'aioseo' && str_contains($reply['message'] ?? '', 'posts[0].canonical'), 'a canonical address that is not http(s) is refused: ' . json_encode($canonical) . " {$status}");
}
check(array_filter($said31, static fn (string $m): bool => !str_ends_with($m, '。')) === [], 'each refusal ends with 「。」');
// Small posts, so that it is their number that is refused, not their size.
$small31 = static fn (int $n): array => ['posts' => array_map(static fn (int $i): array => ['id' => $i, 'type' => '', 'title' => '', 'description' => '', 'noindex' => false, 'canonical' => ''], range(1, $n))] + $aioseo31;
[$status, $reply] = $imp31c->handle('POST', '/api/import', $send31($small31(WpImport::MAX_LINKS + 1)), 'chief');
check($status === 422 && str_contains($reply['message'] ?? '', 'posts（' . WpImport::MAX_LINKS . ' 件まで）'), 'more posts than the table of addresses may have: refused, saying how many (' . $status . ' ' . ($reply['message'] ?? '') . ')');
[$status] = $imp31c->handle('POST', '/api/import', $send31($small31(WpImport::MAX_LINKS)), 'chief');
check($status === 200, 'as many as it may have: taken (' . $status . ')');
[$db31c, $api31c, $imp31c] = [null, null, null];
// Counted with the file against the screen's limit, as Yoast's (extraBytes): too large together is 413, naming --aioseo.
[$code31, $out31] = $isolated('$big = ["version" => 1, "plugin" => "4.9.8", "unread" => 0, "posts" => array_map(static fn (int $i): array => ["id" => $i, "type" => "post", "title" => str_repeat("あ", 3000), "description" => str_repeat("い", 3000), "noindex" => false, "canonical" => ""], range(1, 500))];'
    . '[$status, $reply] = $imp->handle("POST", "/api/import", json_encode(["name" => "x.xml", "data" => base64_encode($export([])), "dryRun" => true, "aioseo" => $big], JSON_UNESCAPED_UNICODE), "chief");'
    . 'echo json_encode([$status, $reply["message"] ?? ""], JSON_UNESCAPED_UNICODE);', '128M');
$said = json_decode((string) $out31, true);
check($code31 === 0 && is_array($said) && $said[0] === 413 && str_contains((string) $said[1], '--aioseo'), 'with its data too large for the screen: 413, naming --aioseo (' . $code31 . ' ' . mb_substr((string) $out31, 0, 200) . ')');
// The command line: --aioseo (with --yoast, in any order); a file that is not its data, refused.
file_put_contents($tmp . '/aioseo.json', json_encode($aioseo31));
file_put_contents($tmp . '/wxr-ssp.xml', $xml30);
[$code, $out, $err] = $runEntry(['--import-wxr', $tmp . '/wxr-ssp.xml', '--aioseo', $tmp . '/aioseo.json', '--dry-run', '--yoast', $packages . '/source/fixtures/wp-export/plugins/yoast.json']);
check($code === 0 && preg_match('/would make \d+ drafts/', $out) === 1, '--import-wxr --aioseo --yoast (' . $code . ' ' . $out . $err . ')');
[$code, , $err] = $runEntry(['--import-wxr', $tmp . '/wxr-ssp.xml', '--aioseo', $packages . '/source/fixtures/wp-export/plugins/yoast.json']);
check($code === 1 && str_contains($err, 'plugins/aioseo.json'), '--aioseo with a file that is not its data: refused (' . $err . ')');
[$db31, $api31, $imp31] = [null, null, null];

// The characters that turn the direction of what follows (U+202A–202E, U+2066–2069; the review of #207):
// not in a line of metadata (the description, a note's detail: one line, where they could make the
// admin's screen read otherwise); the page's title keeps them as the old site's words (as its text
// does), and the marks RLM and LRM (U+200F, U+200E), which right-to-left words need, stay (§12.8).
$turns31 = "\u{202A}\u{202B}\u{202C}\u{202D}\u{202E}\u{2066}\u{2067}\u{2068}\u{2069}";
$xmlTurn31 = $export([
    $wp(1, 'post', '<p>本文。</p>', ['title' => "題名\u{202E}txt.exe", 'name' => 'turn-a', 'extra' => $meta30(['ssp_meta_description' => "SSP\u{202E}説明\u{200F}です{$turns31}。", 'ssp_meta_title' => "SSP 題名\u{2066}x"])]),
    $wp(2, 'post', '<p>本文。</p>', ['title' => '二つ目', 'name' => 'turn-b']),
    $wp(3, 'post', '<p>本文。</p>', ['title' => str_repeat('長', 130) . "\u{202E}", 'name' => 'turn-c']),
]);
$aioseoTurn31 = ['version' => 1, 'plugin' => '4.9.8', 'unread' => 0, 'posts' => [['id' => 2, 'type' => 'post', 'title' => "AIOSEO\u{202E}題名", 'description' => "AIOSEO\u{2067}説明\u{200E}。", 'noindex' => false, 'canonical' => '']]];
[$dbT31, $apiT31] = $siteWithBlog('turns');
[$s, $doneT31] = (new WpImport($dbT31, $apiT31, $format, now: $now))->handle('POST', '/api/import', json_encode(['name' => 'export.xml', 'data' => base64_encode($xmlTurn31), 'dryRun' => false, 'aioseo' => $aioseoTurn31]), 'chief');
$rT31 = $doneT31['report'] ?? ['items' => []];
$metaT31 = static fn (int $wp): array => (array) $dbT31->query('SELECT title, description FROM page_meta WHERE id = ' . $dbT31->quote((string) (itemOf($rT31, $wp)['id'] ?? '')))->fetch(PDO::FETCH_ASSOC);
$detailsT31 = implode("\n", array_merge(...array_map(static fn (array $i): array => array_column($i['notes'] ?? [], 'detail'), $rT31['items'])));
check($s === 200 && ($metaT31(1)['description'] ?? null) === "SSP説明\u{200F}です。" && ($metaT31(2)['description'] ?? null) === "AIOSEO説明\u{200E}。", 'the descriptions without the turning characters, the marks RLM and LRM kept: ' . json_encode([$s, $metaT31(1), $metaT31(2)]));
check(preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $detailsT31) === 0 && str_contains($detailsT31, 'SSP 題名x') && str_contains($detailsT31, 'AIOSEO題名') && str_contains($detailsT31, str_repeat('長', 10)), 'no note\'s detail has them (the titles for search results, a long title): ' . json_encode($detailsT31));
check(($metaT31(1)['title'] ?? null) === "題名\u{202E}txt.exe", 'the page\'s title keeps them, as the old site\'s words: ' . json_encode($metaT31(1)['title'] ?? null));
[$dbT31, $apiT31] = [null, null];

// ------------------------------------------------- part 30: the review of #203 (L-1, information 1)

// L-1: [playlist] and [gallery] without ids looked through every attachment each time (4,990 attachments
// and 86,363 [playlist]: 16 s); the page's own are found once a page now, by an index of the attachments
// by their post made once.
$many30 = [];
for ($i = 1; $i <= 4990; $i++) {
    $many30[1000 + $i] = ['url' => "https://old.example.com/wp-content/uploads/a{$i}.mp3", 'alt' => '', 'parent' => 9];
}
$many30[9001] = ['url' => 'https://old.example.com/wp-content/uploads/own.jpg', 'alt' => '', 'parent' => 600];
$many30[9002] = ['url' => 'https://old.example.com/wp-content/uploads/own.mp3', 'alt' => '', 'parent' => 600];
$content30 = new WpContent($format, WpContent::sanitizerFor($format), $many30, [], static fn (string $u): ?string => null, ['old.example.com'], 'https://old.example.com');
$t30 = microtime(true);
try {
    $m30 = $content30->page('多', str_repeat('[playlist] ', 40_000) . str_repeat('[gallery] ', 40_000), 'narrow', null, 'https://old.example.com/?p=500', 500);
} catch (\WebGenEngine\Server\ContentTooBig $e) {
    $m30 = ['source' => 'refused: ' . $e->reason];
}
$secs30 = round(microtime(true) - $t30, 2);
check($secs30 < 4 && is_string($m30['source']), 'forty thousand [playlist] and [gallery] each in a page, 4,990 attachments of another post: done in time (' . $secs30 . ' s; ' . mb_substr($m30['source'], 0, 40) . ')');
// Each counted, written or not: past 200 in a page, the rest stay as words (said), never looked up.
$m30b = $content30->page('多', str_repeat('[gallery]', 150) . str_repeat('[playlist]', 100), 'narrow', null, 'https://old.example.com/?p=600', 600);
check(substr_count($m30b['source'], '[gallery]') === 0 && substr_count($m30b['source'], '[playlist]') === 50 && substr_count($m30b['source'], '音声：own.mp3') === 50 && in_array('shortcode', array_column($m30b['notes'], 'kind'), true), '[gallery] and [playlist] past 200 in a page stay as words, said: ' . json_encode([substr_count($m30b['source'], '[gallery]'), substr_count($m30b['source'], '[playlist]'), substr_count($m30b['source'], '音声：own.mp3')]));
// The page's own still found per page (the next page's, not the first's).
$m30c = $content30->page('次', '[playlist][gallery]', 'narrow', null, 'https://old.example.com/?p=9', 9);
check(substr_count($m30c['source'], '音声：a') === 100 && str_contains($m30c['source'], '音声：a1.mp3') && !str_contains($m30c['source'], 'own.mp3'), 'another page: its own attachments, MAX_GALLERY at most, in the export\'s order');

// Information 1: the words made of a file's name (its %xx read) keep no control character, nothing that
// turns the writing's direction and nothing unseen (as Plugins::wordsProblem refuses them).
$names30 = ['x%00y', 'x%E2%80%AEy', 'x%E2%80%8B%C2%A0y', 'x%0A%0Ay', 'x%C2%ADy', 'x%F3%A0%81%81y', 'x%EF%BB%BFy', 'x%C2%85y', 'x%E2%81%A6y', 'x%1Fy%7F', 'x%D8%9Cy', 'x%EF%B8%8Fy'];
$labels30 = [];
foreach ($names30 as $n) {
    $l30 = $content30->page('名', '[audio src="https://old.example.com/wp-content/uploads/' . $n . '.mp3"]<p><a href="https://old.example.com/wp-content/uploads/' . $n . '.pdf"></a></p>', 'narrow', null, 'https://old.example.com/?p=700', 700);
    preg_match_all('/(?:音声：|>)(x[^<]*y[^<]*?)\.(?:mp3|pdf)/u', $l30['source'], $found30);
    $labels30[$n] = $found30[1];
}
$bad30 = array_filter($labels30, static fn (array $ls): bool => $ls === [] || array_filter($ls, static fn (string $l): bool => preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $l) === 1 || Plugins::wordsProblem($l) !== null) !== []);
check($bad30 === [], 'a file\'s name as words: no control character, no direction mark, nothing unseen: ' . json_encode(array_map(static fn (array $ls): array => array_map('bin2hex', $ls), $bad30)));
check(WpContent::decoded('x%00y%E2%80%AEz%E2%80%8B.mp3') === 'xyz.mp3' && WpContent::decoded('%E3%81%82%C2%A0b') === "\u{3042}\u{00A0}b" && WpContent::decoded('%FF%FE') === '%FF%FE', 'decoded: the unseen taken out, a space kept, what is not UTF-8 as it was');
$content30 = $m30 = $m30b = $m30c = $many30 = null;

// ------------------------------------------------- part 32: a type's meta keys cut in the summary, said (the review of #215, low 2)

// The summary keeps 500 meta keys a type and 2,000 a file, an item's 500, a key of 200 bytes: past them a
// type's keys were cut and nothing said, so a type whose keys of people's details were cut was taken as
// holding none (wp-plugin-data.md §10.6). A type with keys cut says so ("metaKeysCut"); one whole, not.
$meta32 = static fn (string $k, string $v = 'x'): string => '<wp:postmeta><wp:meta_key><![CDATA[' . $k . ']]></wp:meta_key><wp:meta_value><![CDATA[' . $v . ']]></wp:meta_value></wp:postmeta>';
$summary32 = static function (array $items) use ($siteWithBlog, $format, $now, $export): array {
    [$db, $api] = $siteWithBlog('keys-cut-' . bin2hex(random_bytes(3)));
    [$s, $r] = (new WpImport($db, $api, $format, now: $now))->handle('POST', '/api/import', json_encode(['name' => 'e.xml', 'data' => base64_encode($export($items)), 'dryRun' => true, 'acf' => ['v' => 1, 'types' => [], 'posts' => [], 'pages' => []]]), 'chief');
    return [$s, array_column($r['report']['acf']['summary'] ?? [], null, 'type')];
};
$keys32 = static fn (string $prefix, int $from, int $n): string => implode('', array_map(static fn (int $i): string => $meta32($prefix . $i), range($from, $from + $n - 1)));
// The file's 2,000 used up by four types before "voice" (its e-mail and phone then not kept).
$items32 = [];
foreach (['post', 'page', 'product', 'event'] as $n => $type) {
    $items32[] = $wp(100 + $n * 2, $type, '<p>x</p>', ['extra' => $keys32('_oembed_' . $type . '_', 0, 250)]);
    $items32[] = $wp(101 + $n * 2, $type, '<p>x</p>', ['extra' => $keys32('_oembed_' . $type . '_', 250, 250)]);
}
$items32[] = $wp(200, 'voice', '<p>x</p>', ['extra' => $meta32('email', 'someone@example.com') . $meta32('phone', '000-0000-0000')]);
[$s, $by32] = $summary32($items32);
check($s === 200 && ($by32['voice']['metaKeys'] ?? null) === [] && ($by32['voice']['metaKeysCut'] ?? null) === true, 'a type whose keys the file\'s 2,000 left out: said cut: ' . json_encode([$s, $by32['voice'] ?? null]));
check(count($by32['event']['metaKeys'] ?? []) === 500 && !isset($by32['event']['metaKeysCut']) && !isset($by32['post']['metaKeysCut']), 'the types kept whole: not said: ' . json_encode(array_map(static fn (array $t): array => [count($t['metaKeys']), $t['metaKeysCut'] ?? null], $by32)));
// A type's 500: its 501st key left out.
[, $by32] = $summary32([$wp(300, 'shop', '<p>x</p>', ['extra' => $keys32('k', 0, 300)]), $wp(301, 'shop', '<p>x</p>', ['extra' => $keys32('k', 300, 201)])]);
check(count($by32['shop']['metaKeys'] ?? []) === 500 && ($by32['shop']['metaKeysCut'] ?? null) === true, 'a type of more than 500 keys: said cut');
[, $by32] = $summary32([$wp(300, 'shop', '<p>x</p>', ['extra' => $keys32('k', 0, 300)]), $wp(301, 'shop', '<p>x</p>', ['extra' => $keys32('k', 100, 300)])]);
check(count($by32['shop']['metaKeys'] ?? []) === 400 && !isset($by32['shop']['metaKeysCut']), 'the same keys twice are one: 400, not cut');
// An item's 500, and a key longer than 200 bytes.
[, $by32] = $summary32([$wp(400, 'shop', '<p>x</p>', ['extra' => $keys32('k', 0, 501)])]);
check(($by32['shop']['metaKeysCut'] ?? null) === true, 'an item of more than 500 keys: said cut');
[, $by32] = $summary32([$wp(401, 'shop', '<p>x</p>', ['extra' => $meta32(str_repeat('e', 190) . '_email_address')])]);
check(($by32['shop']['metaKeys'] ?? null) === [] && ($by32['shop']['metaKeysCut'] ?? null) === true, 'a key longer than 200 bytes: said cut');
$summary32 = $by32 = $items32 = null;

// ------------------------------------------------- part 33: the fixed pages' width the zip's screen sends (B14, classic-theme-import.md §3.7.7)

// "narrow" (the theme's measured pages say so): the pages' sections narrow, the posts as before; the
// check and the import the same; without it, normal as before; any other value refused.
$xml33 = $export([$wp(901, 'page', '<p>固定ページの本文</p>'), $wp(902, 'post', '<p>記事の本文</p>')]);
$send33 = static fn (array $extra, bool $dryRun): string => json_encode(['name' => 'zip / content/wxr-001.xml', 'data' => base64_encode($xml33), 'dryRun' => $dryRun] + $extra);
// Each width on a site of its own: the page's and the post's sections as imported, and the check's counts as the import's.
$made33 = static function (string $name, array $extra) use ($siteWithBlog, $format, $now, $send33, $sourceOf): array {
    [$db, $api] = $siteWithBlog($name);
    $imp = new WpImport($db, $api, $format, now: $now);
    [$s1, $checked] = $imp->handle('POST', '/api/import', $send33($extra, true), 'chief');
    [$s2, $done] = $imp->handle('POST', '/api/import', $send33($extra, false), 'chief');
    $head = static fn (int $wp): string => strtok($sourceOf($db, itemOf($done['report'] ?? ['items' => []], $wp)['id'] ?? null), "\n") ?: '';
    return [$s1, $s2, $head(901), $head(902), ($checked['report']['counts'] ?? null) === ($done['report']['counts'] ?? false)];
};
$narrow33 = $made33('page-width', ['pageWidth' => 'narrow']);
check($narrow33 === [200, 200, '<Section padding="lg" width="narrow">', '<Section padding="lg" width="narrow">', true], 'pageWidth "narrow": the page\'s section narrow, the post\'s narrow as before; the check as the import: ' . json_encode($narrow33));
check($made33('page-width-none', []) === [200, 200, '<Section padding="lg" width="normal">', '<Section padding="lg" width="narrow">', true], 'without it, the page\'s section normal as before');
check($made33('page-width-normal', ['pageWidth' => 'normal']) === [200, 200, '<Section padding="lg" width="normal">', '<Section padding="lg" width="narrow">', true], '"normal": as without it');
[$db33, $api33] = $siteWithBlog('page-width-bad');
$imp33 = new WpImport($db33, $api33, $format, now: $now);
$pages33 = (int) $db33->query('SELECT COUNT(*) FROM pages')->fetchColumn();
foreach (['wide', 'full', 'NARROW', 3, ['narrow'], '', false] as $bad33) {
    [$status, $body] = $imp33->handle('POST', '/api/import', $send33(['pageWidth' => $bad33], false), 'chief');
    check($status === 422 && ($body['reason'] ?? null) === 'import-invalid' && ($body['code'] ?? null) === 'pageWidth' && (int) $db33->query('SELECT COUNT(*) FROM pages')->fetchColumn() === $pages33, 'a width not one of the two is refused, nothing made: ' . json_encode($bad33));
}
$db33 = $api33 = $imp33 = $made33 = $narrow33 = null;

// ------------------------------------------------- part 34: the SEO plugins' titles for search results and noindex, put in (B11, wp-import.md §12.9)

// Post meta as WordPress exports it (made up here). Yoast SEO's noindex: 1 hidden, 2 shown, else not said
// (from memory); SEO SIMPLE PACK's robots: hidden when the word noindex is in it.
$xml34 = $export([
    $wp(1, 'post', '<p>本文。</p>', ['title' => 'Yoast の記事', 'name' => 'y1', 'extra' => $meta30(['_yoast_wpseo_title' => 'Yoast で決めたタイトル', '_yoast_wpseo_meta-robots-noindex' => '1'])]),
    $wp(2, 'post', '<p>本文。</p>', ['title' => 'SSP の記事', 'name' => 's2', 'extra' => $meta30(['ssp_meta_title' => 'SSP で決めた タイトル', 'ssp_meta_robots' => 'noindex,follow'])]),
    $wp(3, 'post', '<p>本文。</p>', ['title' => '両方の記事', 'name' => 'b3', 'extra' => $meta30(['_yoast_wpseo_title' => 'Yoast の方', '_yoast_wpseo_meta-robots-noindex' => '2', 'ssp_meta_title' => 'SSP の方', 'ssp_meta_robots' => 'noindex'])]),
    $wp(4, 'page', '<p>本文。</p>', ['title' => '固定ページ', 'name' => 'p4', 'extra' => $meta30(['_yoast_wpseo_title' => '%%title%% %%primary_category%%', 'ssp_meta_robots' => 'index'])]),
    $wp(5, 'post', '<p>本文。</p>', ['title' => '長い', 'name' => 'l5', 'extra' => $meta30(['_yoast_wpseo_title' => "<b>長い</b>\u{202E}" . str_repeat('題', 130)])]),
    $wp(6, 'post', '<p>本文。</p>', ['title' => '何も無い', 'name' => 'n6', 'extra' => $meta30(['_yoast_wpseo_meta-robots-noindex' => '0'])]),
    $wp(7, 'post', '<p>本文。</p>', ['title' => '同じタイトル', 'name' => 'e7', 'extra' => $meta30(['_yoast_wpseo_title' => '同じタイトル'])]),
    $wp(8, 'post', '<p>本文。</p>', ['title' => '下書き', 'name' => 'd8', 'status' => 'draft', 'extra' => $meta30(['_yoast_wpseo_meta-robots-noindex' => '2'])]),
]);
[$db34, $api34] = $siteWithBlog('seo-title');
$imp34 = new WpImport($db34, $api34, $format, now: $now);
[$s, $check34] = $imp34->handle('POST', '/api/import', $send($xml34, true), 'chief');
[$s2, $done34] = $imp34->handle('POST', '/api/import', $send($xml34, false), 'chief');
$r34 = $done34['report'] ?? ['items' => []];
$seo34 = static fn (array $r, $db, int $wp): array => ($row = $db->query('SELECT seo_title, noindex FROM page_meta WHERE id = ' . $db->quote((string) (itemOf($r, $wp)['id'] ?? '')))->fetch(PDO::FETCH_NUM)) === false ? [] : [(string) $row[0], (int) $row[1]];
$note34 = static fn (array $r, int $wp, string $kind): ?string => array_values(array_filter(itemOf($r, $wp)['notes'] ?? [], static fn (array $n): bool => $n['kind'] === $kind))[0]['detail'] ?? null;
check($s === 200 && $s2 === 200 && array_map(static fn (array $i): array => kindsOf($i), $check34['report']['items'] ?? []) === array_map(static fn (array $i): array => kindsOf($i), $r34['items']), 'the check says what the import does');
check($seo34($r34, $db34, 1) === ['Yoast で決めたタイトル', 1] && $note34($r34, 1, 'yoast-title') === 'Yoast で決めたタイトル' && $note34($r34, 1, 'seo-noindex') === 'Yoast SEO', 'Yoast SEO\'s title and noindex (1) go in, said: ' . json_encode([$seo34($r34, $db34, 1), itemOf($r34, 1)['notes'] ?? null], JSON_UNESCAPED_UNICODE));
check($seo34($r34, $db34, 2) === ['SSP で決めた タイトル', 1] && $note34($r34, 2, 'ssp-title') === 'SSP で決めた タイトル' && $note34($r34, 2, 'seo-noindex') === 'SEO SIMPLE PACK', 'SEO SIMPLE PACK\'s title and noindex go in');
check($seo34($r34, $db34, 3) === ['Yoast の方', 0] && $note34($r34, 3, 'yoast-title') === 'Yoast の方' && $note34($r34, 3, 'seo-title-other') === 'SEO SIMPLE PACK：SSP の方' && !in_array('ssp-title', kindsOf(itemOf($r34, 3)), true) && $note34($r34, 3, 'seo-noindex') === null,
    'both: Yoast SEO\'s title first, the other said as not used; Yoast\'s 2 (shown) before SEO SIMPLE PACK\'s noindex: ' . json_encode([$seo34($r34, $db34, 3), itemOf($r34, 3)['notes'] ?? null], JSON_UNESCAPED_UNICODE));
check($seo34($r34, $db34, 4) === ['', 0] && in_array('yoast-title-variables', kindsOf(itemOf($r34, 4)), true), 'a title with variables left does not go in (said as before); robots "index" is shown');
$long34 = $seo34($r34, $db34, 5)[0] ?? '';
check(mb_strlen($long34) === 120 && str_starts_with($long34, '長い題') && str_ends_with($long34, '…') && !str_contains($long34, "\u{202E}") && !str_contains($long34, '<') && in_array('seo-title-long', kindsOf(itemOf($r34, 5)), true), 'a long one: no markup, no turning character, cut to 120 with …, said: ' . json_encode($long34, JSON_UNESCAPED_UNICODE));
check($seo34($r34, $db34, 6) === ['', 0] && $seo34($r34, $db34, 7) === ['', 0] && !in_array('yoast-title', kindsOf(itemOf($r34, 7)), true), 'none (0 is not said), and a title that is the page\'s: nothing goes in');
// Published, the page shows them (the same as one set in the editor, wp-import.md §12.9).
$api34->handle('POST', '/api/pages/' . itemOf($r34, 1)['id'] . '/publish', json_encode(['revision' => 0]), $json);
$page34 = (string) @file_get_contents($tmp . '/seo-title/blog/' . itemOf($r34, 1)['id'] . '/index.html');
check(str_contains($page34, '<title>Yoast で決めたタイトル</title>') && str_contains($page34, '<meta name="robots" content="noindex, follow">') && str_contains($page34, '<meta property="og:title" content="Yoast の記事">'), 'published: its <title> and robots, og:title the page\'s: ' . mb_substr($page34, 0, 600));
// The plugins' exports first: Yoast SEO's noindex (shown) over the post meta's, All in One SEO's title and noindex.
[$db34, $api34] = $siteWithBlog('seo-title-data');
$imp34 = new WpImport($db34, $api34, $format, now: $now);
[$s, $d34] = $imp34->handle('POST', '/api/import', json_encode(['name' => 'export.xml', 'data' => base64_encode($xml34), 'dryRun' => false,
    'yoast' => ['version' => 1, 'plugin' => '26.0', 'titles' => [], 'posts' => [['id' => 1, 'type' => 'post', 'title' => 'Yoast が書き出したタイトル', 'description' => '', 'noindex' => false]]],
    'aioseo' => ['version' => 1, 'plugin' => '4.9.8', 'unread' => 0, 'posts' => [['id' => 2, 'type' => 'post', 'title' => 'AIOSEO のタイトル', 'description' => '', 'noindex' => true, 'canonical' => ''], ['id' => 6, 'type' => 'post', 'title' => '', 'description' => '', 'noindex' => true, 'canonical' => ''],
        ['id' => 8, 'type' => 'post', 'title' => '', 'description' => '', 'noindex' => true, 'canonical' => '']]]]), 'chief');
$rd34 = $d34['report'] ?? ['items' => []];
check($s === 200 && $seo34($rd34, $db34, 1) === ['Yoast が書き出したタイトル', 0] && $note34($rd34, 1, 'seo-noindex') === null, 'Yoast SEO\'s export: its title, and its noindex (false) over the post meta\'s 1: ' . json_encode([$s, $seo34($rd34, $db34, 1)], JSON_UNESCAPED_UNICODE));
check($seo34($rd34, $db34, 2) === ['AIOSEO のタイトル', 1] && $note34($rd34, 2, 'aioseo-title') === 'AIOSEO のタイトル' && $note34($rd34, 2, 'seo-title-other') === 'SEO SIMPLE PACK：SSP で決めた タイトル' && $note34($rd34, 2, 'seo-noindex') === 'All in One SEO', 'All in One SEO\'s export before SEO SIMPLE PACK\'s post meta');
check($seo34($rd34, $db34, 6) === ['', 1] && $note34($rd34, 6, 'seo-noindex') === 'All in One SEO', 'its noindex alone goes in');
check($seo34($rd34, $db34, 8) === ['', 0] && $note34($rd34, 8, 'seo-noindex') === null, 'a draft: the export\'s noindex (maybe "not public") is not taken; the post meta\'s (2, shown) is');
check(!array_key_exists('blogPublic', $rd34), 'an export that does not say whether the site let search engines in: as before, nothing said');
// A site that discouraged search engines (site.json's blogPublic 0, the review of #253 I1): the exports'
// noindex (which may say only that) is not taken; each post's own (its post meta) still is; said once.
$hidden34 = static function (string $name, mixed $blogPublic) use ($siteWithBlog, $format, $now, $xml34): array {
    [$db, $api] = $siteWithBlog($name);
    [$s, $d] = (new WpImport($db, $api, $format, now: $now))->handle('POST', '/api/import', json_encode(['name' => 'export.xml', 'data' => base64_encode($xml34), 'dryRun' => false, 'blogPublic' => $blogPublic,
        'yoast' => ['version' => 1, 'plugin' => '26.0', 'titles' => [], 'posts' => [['id' => 3, 'type' => 'post', 'title' => '', 'description' => '', 'noindex' => true]]],
        'aioseo' => ['version' => 1, 'plugin' => '4.9.8', 'unread' => 0, 'posts' => [['id' => 6, 'type' => 'post', 'title' => '', 'description' => '', 'noindex' => true, 'canonical' => '']]]]), 'chief');
    return [$s, $d['report'] ?? ['items' => []], $db, $d];
};
[$s, $rh34, $dbh34] = $hidden34('seo-hidden', 0);
check($s === 200 && $seo34($rh34, $dbh34, 6) === ['', 0] && $note34($rh34, 6, 'seo-noindex') === null, 'blogPublic 0: All in One SEO\'s export noindex is not taken: ' . json_encode([$s, $seo34($rh34, $dbh34, 6)]));
check($seo34($rh34, $dbh34, 3) === ['Yoast の方', 0], 'blogPublic 0: Yoast SEO\'s export noindex is not taken; the post meta\'s 2 (shown) is');
check($seo34($rh34, $dbh34, 1) === ['Yoast で決めたタイトル', 1] && $note34($rh34, 1, 'seo-noindex') === 'Yoast SEO', 'blogPublic 0: a post\'s own (its post meta 1) is still taken');
check(($rh34['blogPublic'] ?? null) === 0 && count(array_filter($rh34['items'], static fn (array $i): bool => in_array('seo-blog-hidden', kindsOf($i), true))) === 0, 'said once, in the report, not for each page: ' . json_encode($rh34['blogPublic'] ?? null));
[$s, $rs34, $dbs34] = $hidden34('seo-shown', 1);
check($s === 200 && $seo34($rs34, $dbs34, 6) === ['', 1] && $seo34($rs34, $dbs34, 3) === ['Yoast の方', 1] && !array_key_exists('blogPublic', $rs34), 'blogPublic 1: the exports\' noindex taken, as without it');
foreach (['0', '1', 2, -1, true, [0], 0.5] as $bad34) {
    [$s, , $dbb34, $body34] = $hidden34('seo-bad-' . md5(json_encode($bad34)), $bad34);
    check($s === 422 && ($body34['reason'] ?? null) === 'import-invalid' && ($body34['code'] ?? null) === 'blogPublic' && (int) $dbb34->query("SELECT COUNT(*) FROM page_meta WHERE date <> ''")->fetchColumn() === 0, 'blogPublic is 0 or 1 only, nothing made: ' . json_encode([$bad34, $s, $body34['code'] ?? null]));
}
$db34 = $api34 = $imp34 = $r34 = $rd34 = $dbh34 = $dbs34 = $dbb34 = null;

// ------------------------------------------------- part 35: an import in steps, where the time limit is short (wp-import.md §13, 2026-12-13)

// Where the installer found the time limit short (php-limits.json), the reading and converting is done
// a request's time at a time (here two pages a request, stepPages), kept in a folder of the data folder,
// then written in one transaction as before. The screen sends the next request until it is done.
$limits35 = $tmp . '/php-limits-steps.json';
file_put_contents($limits35, json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'time' => ['limit' => 30, 'extend' => false], 'memory' => ['limit' => -1, 'raise' => null]]));
$stepsDir35 = $tmp . '/steps-data/import-steps';
$hasSteps35 = class_exists(\WebGenEngine\Server\ImportSteps::class);
/** An importer in steps of two pages, on a site of its own. */
$stepper35 = static function (string $name) use ($siteWithBlog, $format, $now, $limits35, $stepsDir35): array {
    [$db, $api] = $siteWithBlog($name);
    $imp = new WpImport($db, $api, $format, now: $now, limits: new \WebGenEngine\Server\Limits($limits35), steps: $stepsDir35, stepPages: 2);
    return [$db, $api, $imp];
};
/** Every request until the last: [status, the last answer, the answers that said there is more]. */
$steps35 = static function (WpImport $imp, string $body, string $actor = 'chief'): array {
    [$s, $r] = $imp->handle('POST', '/api/import', $body, $actor);
    $more = [];
    while ($s === 200 && ($r['more'] ?? false) === true && count($more) < 100) {
        $more[] = $r;
        [$s, $r] = $imp->handle('POST', '/api/import/steps/' . $r['step'], '', $actor);
    }
    return [$s, $r, $more];
};
$rows35 = static fn (PDO $db): array => $db->query('SELECT p.id, p.draft_source, p.draft_revision, p.published, m.title, m.date, m.description, m.path, m.seo_title, m.noindex FROM pages p JOIN page_meta m ON m.id = p.id ORDER BY p.id')->fetchAll(PDO::FETCH_ASSOC);
$sessions35 = static fn (): array => is_dir($stepsDir35) ? array_values(array_filter(scandir($stepsDir35), static fn (string $n): bool => preg_match('/^[0-9a-f]{32}$/D', $n) === 1)) : [];
check($hasSteps35, 'an import can be done in steps (ImportSteps)');
if ($hasSteps35) {
    // The same file at once, on a site of its own, to compare with.
    [$dbOne35, $apiOne35] = $siteWithBlog('steps-at-once');
    $one35 = new WpImport($dbOne35, $apiOne35, $format, now: $now);
    [, $dryOne35] = $one35->handle('POST', '/api/import', $send($blocksXml, true), 'chief');
    [, $doneOne35] = $one35->handle('POST', '/api/import', $send($blocksXml, false), 'chief');

    [$db35, $api35, $imp35] = $stepper35('steps');
    $tables35 = tablesOf($db35);
    [$s, $dry35, $more35] = $steps35($imp35, $send($blocksXml, true));
    check($s === 200 && count($more35) >= 5 && preg_match('/^[0-9a-f]{32}$/D', (string) ($more35[0]['step'] ?? '')) === 1 && ($more35[0]['done'] ?? null) === 2 && ($more35[0]['total'] ?? null) === 12 && count(array_unique(array_column($more35, 'step'))) === 1,
        'the check in steps: each answer says what is done of the whole, under one mark that cannot be guessed: ' . json_encode(array_map(static fn (array $m): array => [$m['done'] ?? null, $m['total'] ?? null], $more35)));
    check(($dry35['dryRun'] ?? null) === true && json_encode($dry35['report'] ?? null) === json_encode($dryOne35['report']), 'and its report is the one of the check at once');
    check(tablesOf($db35) === $tables35 && (int) $db35->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 0 && $sessions35() === [], 'the check in steps writes nothing, and what it kept is gone at the end');
    [$s, $done35, $more35] = $steps35($imp35, $send($blocksXml, false));
    check($s === 200 && count($more35) >= 5 && ($done35['run'] ?? null) === 1 && !isset($done35['more']), 'the import in steps: taken in at the last request: ' . json_encode([$s, $done35['reason'] ?? null, $done35['message'] ?? null, count($more35)], JSON_UNESCAPED_UNICODE));
    check(json_encode($done35['report'] ?? null) === json_encode($doneOne35['report']), 'its report is the one of the import at once');
    check($rows35($db35) === $rows35($dbOne35) && count($rows35($db35)) === 12, 'and the pages are the same, written as at once');
    check($sessions35() === [], 'what was kept between the requests is gone once it is taken in');
    // Taken in in steps, the same file again: nothing made twice.
    [$s, $again35] = $steps35($imp35, $send($blocksXml, false));
    check($s === 200 && ($again35['report']['counts']['create'] ?? null) === 0 && ($again35['report']['counts']['exists'] ?? null) === 12, 'the same file again in steps: all taken in before');

    // Stopped halfway (the screen's cancel): nothing written, what was kept is gone, the mark no more.
    [$dbC35, , $impC35] = $stepper35('steps-cancel');
    $tablesC35 = tablesOf($dbC35);
    [$s, $first35] = $impC35->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    [$s2, $second35] = $impC35->handle('POST', '/api/import/steps/' . ($first35['step'] ?? ''), '', 'chief');
    check($s === 200 && $s2 === 200 && ($second35['more'] ?? null) === true && ($second35['done'] ?? null) === 4 && count($sessions35()) === 1, 'halfway: two requests, four pages converted, kept');
    check(tablesOf($dbC35) === $tablesC35 && (int) $dbC35->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 0, 'halfway, nothing is written (not even the tables)');
    [$s, $other35] = $impC35->handle('POST', '/api/import/steps/' . ($first35['step'] ?? '') . '/cancel', '', 'someone');
    check($s === 404 && count($sessions35()) === 1, 'another admin cannot cancel it: ' . json_encode([$s, $other35['reason'] ?? null]));
    [$s, $cancel35] = $impC35->handle('POST', '/api/import/steps/' . ($first35['step'] ?? '') . '/cancel', '', 'chief');
    check($s === 200 && ($cancel35['ok'] ?? null) === true && $sessions35() === [] && tablesOf($dbC35) === $tablesC35 && (int) $dbC35->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 0, 'cancelled: nothing written, what was kept gone');
    [$s, $after35] = $impC35->handle('POST', '/api/import/steps/' . ($first35['step'] ?? ''), '', 'chief');
    check($s === 404 && ($after35['reason'] ?? null) === 'import-step-unknown' && str_contains((string) ($after35['message'] ?? ''), 'もう一度'), 'its mark goes on to nothing after: ' . json_encode($after35, JSON_UNESCAPED_UNICODE));

    // The marks: one not given, another's, one not of the form.
    [$dbM35, $apiM35, $impM35] = $stepper35('steps-marks');
    [, $firstM35] = $impM35->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    $markM35 = (string) ($firstM35['step'] ?? '');
    [$s, $r] = $impM35->handle('POST', '/api/import/steps/' . bin2hex(random_bytes(16)), '', 'chief');
    check($s === 404 && ($r['reason'] ?? null) === 'import-step-unknown', 'a mark not given: 404');
    [$s, $r] = $impM35->handle('POST', '/api/import/steps/' . $markM35, '', 'someone');
    check($s === 404 && ($r['reason'] ?? null) === 'import-step-unknown', 'another admin\'s mark: 404, as one not given');
    [$s] = $impM35->handle('POST', '/api/import/steps/' . strtoupper($markM35), '', 'chief');
    [$s2] = $impM35->handle('POST', '/api/import/steps/../' . $markM35, '', 'chief');
    [$s3] = $impM35->handle('GET', '/api/import/steps/' . $markM35, '', 'chief');
    check($s === 404 && $s2 === 404 && $s3 === 405, 'a mark not of the form (upper case, a path) is not one; GET is not the way: ' . json_encode([$s, $s2, $s3]));
    [$s, $r] = $impM35->handle('POST', '/api/import', $send($blocksXml, false), 'someone');
    check($s === 409 && ($r['reason'] ?? null) === 'import-running' && count($sessions35()) === 1, 'another admin cannot start one while it goes on: ' . json_encode([$s, $r['reason'] ?? null]));
    // The one lock: another request of the import holding it, the next is refused (never two at once).
    $lock35 = fopen($stepsDir35 . '/.lock', 'c');
    flock($lock35, LOCK_EX);
    [$s, $r] = $impM35->handle('POST', '/api/import/steps/' . $markM35, '', 'chief');
    flock($lock35, LOCK_UN);
    fclose($lock35);
    check($s === 409 && ($r['reason'] ?? null) === 'import-running' && !str_contains((string) ($r['message'] ?? ''), 'ほかの管理者'), 'while another request of an import runs, the next is refused, not as another admin\'s: ' . json_encode([$s, $r['reason'] ?? null, $r['message'] ?? null], JSON_UNESCAPED_UNICODE));
    [$s, $r] = $impM35->handle('POST', '/api/import/steps/' . $markM35, '', 'chief');
    check($s === 200 && ($r['more'] ?? null) === true && ($r['done'] ?? null) === 4, 'and goes on once it is free: ' . json_encode([$s, $r['reason'] ?? null, $r['done'] ?? null]));
    // The same admin starting again (the screen opened anew): the one before is given up.
    [$s, $r] = $impM35->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    [$s2] = $impM35->handle('POST', '/api/import/steps/' . $markM35, '', 'chief');
    check($s === 200 && ($r['step'] ?? '') !== $markM35 && $s2 === 404 && count($sessions35()) === 1, 'the same admin starting again gives up the one before');
    // The site changed between two requests (a page made on another screen): what was kept is not used.
    $markN35 = (string) ($r['step'] ?? '');
    $apiM35->handle('POST', '/api/pages/made-meanwhile/load', json_encode(['initialSource' => "<Text>あいだに</Text>\n", 'meta' => ['title' => 'あいだに', 'path' => 'meanwhile.html']]), $json);
    [$s, $r] = $impM35->handle('POST', '/api/import/steps/' . $markN35, '', 'chief');
    check($s === 409 && ($r['reason'] ?? null) === 'import-busy' && $sessions35() === [] && (int) $dbM35->query("SELECT COUNT(*) FROM pages WHERE id <> 'made-meanwhile'")->fetchColumn() === 0, 'the site changed between two requests: refused, nothing written, what was kept gone: ' . json_encode([$s, $r['reason'] ?? null]));

    // What the requests before kept, read back: a sentence with nothing of the old site's in it is one
    // array for all the notes that say it, as the converter makes them (the review of stage 5e: each its
    // own took 128 MB where there was room before). And an update between two requests that changes the
    // form a report is kept in refuses the rest: the form is in what they are compared by.
    $session35 = \WebGenEngine\Server\ImportSteps::start($stepsDir35, '{}', 'chief', $now, 20.0, null, '128M');
    $meta35 = new \ReflectionProperty($session35, 'meta');
    $meta35->setValue($session35, ['parts' => 1, 'done' => 100, 'total' => 100] + $meta35->getValue($session35));
    $partFile35 = $stepsDir35 . '/' . $session35->id() . '/part-0.bin';
    file_put_contents($partFile35, json_encode(array_map(static fn (int $n): array => ['id' => "a{$n}", 'key' => "a{$n}", 'outcome' => ['tableLeft' => false, 'made' => ['source' => '', 'images' => [], 'notes' => array_fill(0, 200, ['kind' => 'shortcode', 'message' => Words::keep('import-content.note.shortcode'), 'detail' => '', 'near' => ''])]]], range(0, 99))));
    $inMemory35 = static function (\Closure $read): array {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $got = $read();
        return [$got, memory_get_usage() - $before, memory_get_peak_usage() - $before];
    };
    [$plain35, $plainBytes35, $plainPeak35] = $inMemory35(static fn (): array => json_decode((string) file_get_contents($partFile35), true));
    [$back35, $backBytes35, $backPeak35] = $inMemory35(static fn (): array => (new \ReflectionMethod($session35, 'parts'))->invoke($session35));
    check($back35 === $plain35 && $backBytes35 < 0.7 * $plainBytes35, "20,000 notes of one sentence read back: the same, the sentence in memory once ({$backBytes35} bytes, {$plainBytes35} as JSON makes them)");
    check($backPeak35 < 1.05 * $plainPeak35, "and no more memory on the way than JSON's own reading takes: a page is not there twice ({$backPeak35} bytes at most, {$plainPeak35})");
    $session35->end();
    unset($session35, $plain35, $back35);
    check(str_contains((string) file_get_contents(__DIR__ . '/WpImport.php'), 'serialize([self::KEPT_FORM, $site,') && (new \ReflectionClassConstant(WpImport::class, 'KEPT_FORM'))->getValue() === 2, 'the form a report is kept in is part of what an import in steps goes on with');

    // The browser closed halfway: nothing written; what was kept is gone after a while (when the
    // screen is next opened, or another import starts), and its mark with it.
    [$dbB35, , $impB35] = $stepper35('steps-closed');
    $tablesB35 = tablesOf($dbB35);
    [, $firstB35] = $impB35->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    [$s] = $impB35->handle('GET', '/api/import', '', 'chief');
    check($s === 200 && count($sessions35()) === 1, 'opening the screen meanwhile leaves one that is still going');
    $clock += \WebGenEngine\Server\ImportSteps::STALE_MS + 1;
    [$s] = $impB35->handle('GET', '/api/import', '', 'chief');
    check($s === 200 && $sessions35() === [] && tablesOf($dbB35) === $tablesB35 && (int) $dbB35->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 0, 'left longer than ' . (\WebGenEngine\Server\ImportSteps::STALE_MS / 60000) . ' minutes: gone when the screen is opened, nothing written');
    [$s, $r] = $impB35->handle('POST', '/api/import/steps/' . ($firstB35['step'] ?? ''), '', 'chief');
    check($s === 404 && ($r['reason'] ?? null) === 'import-step-unknown', 'and its mark goes on to nothing');
    // One left by another admin, old, does not stop a new one (it is cleared first).
    [, $old35] = $impB35->handle('POST', '/api/import', $send($blocksXml, false), 'someone');
    $clock += \WebGenEngine\Server\ImportSteps::STALE_MS + 1;
    [$s, $r] = $impB35->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    check($s === 200 && ($r['more'] ?? null) === true && count($sessions35()) === 1 && !in_array($old35['step'] ?? '', $sessions35(), true), 'another admin\'s, old, is cleared when a new one starts');
    $impB35->handle('POST', '/api/import/steps/' . ($r['step'] ?? '') . '/cancel', '', 'chief');
    // What is kept is the request as sent and the pages converted, only in that folder, the owner's alone.
    [, , $impP35] = $stepper35('steps-perms');
    [, $p35] = $impP35->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    $kept35 = $stepsDir35 . '/' . ($p35['step'] ?? 'x');
    check(is_dir($kept35) && (fileperms($kept35) & 0077) === 0 && array_filter(scandir($kept35), static fn (string $n): bool => is_file("{$kept35}/{$n}") && (fileperms("{$kept35}/{$n}") & 0077) !== 0) === [], 'the folder and its files are the owner\'s alone');
    $impP35->handle('POST', '/api/import/steps/' . ($p35['step'] ?? 'x') . '/cancel', '', 'chief');
    // A file refused (not an export) is refused at the first request, nothing kept.
    [$s, $r] = $impP35->handle('POST', '/api/import', $send('<html><body>x</body></html>', false), 'chief');
    check($s === 422 && ($r['reason'] ?? null) === 'import-invalid' && $sessions35() === [], 'a file refused: refused at once, nothing kept: ' . json_encode([$s, $r['reason'] ?? null]));
    // Without a record of the limits, all at once as before.
    [$dbW35, $apiW35] = $siteWithBlog('steps-without');
    [$s, $r] = (new WpImport($dbW35, $apiW35, $format, now: $now, steps: $stepsDir35, stepPages: 2))->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    check($s === 200 && ($r['run'] ?? null) === 1 && !isset($r['more']), 'without a record of the limits: at once, as before');
    // The command line: at once, whatever the record (its PHP has no limit as a rule).
    [$dbL35, $apiL35] = $siteWithBlog('steps-cli');
    [$s, $r] = (new WpImport($dbL35, $apiL35, $format, now: $now, limits: new \WebGenEngine\Server\Limits($limits35), steps: $stepsDir35, stepPages: 2))->fromFile($fixtures . '/blocks.xml', false, 'cli');
    check($s === 200 && ($r['run'] ?? null) === 1 && !isset($r['more']), 'the command line: at once');

    // The review of #319 (2026-12-13, wp-import.md §13.1). M1: memory_limit raised by each request of
    // the import (#318's raiseMemory, the next ones too), and what it decides (the screen's limit, the
    // sources kept, a page's elements) taken from the first request's, kept: never "busy" by it.
    // In a PHP of its own at 128M (as each request's PHP starts), the record saying 256M can be had.
    $raiseR35 = <<<'PHP'
        $limits = sys_get_temp_dir() . '/php-limits-raise-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($limits, json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'time' => ['limit' => 30, 'extend' => false], 'memory' => ['limit' => 134217728, 'raise' => true]]));
        $steps = sys_get_temp_dir() . '/steps-raise-' . bin2hex(random_bytes(4));
        $imp = new WebGenEngine\Server\WpImport($db, $api, $format, limits: new WebGenEngine\Server\Limits($limits), steps: $steps, stepPages: 2);
        $body = json_encode(['name' => 'export.xml', 'data' => base64_encode((string) file_get_contents($packages . '/server/fixtures/wxr/blocks.xml')), 'dryRun' => false]);
        [$s, $r] = $imp->handle('POST', '/api/import', $body, 'chief');
        $seen = [(string) ini_get('memory_limit')];
        $n = 0;
        while ($s === 200 && ($r['more'] ?? false) === true && $n++ < 100) {
            $back = ini_set('memory_limit', '128M') !== false; // the next request's PHP, as it starts
            [$s, $r] = $imp->handle('POST', '/api/import/steps/' . $r['step'], '', 'chief');
            $seen[] = ($back ? '' : 'not set back: ') . ini_get('memory_limit');
        }
        echo json_encode([$s, $r['run'] ?? ($r['reason'] ?? null), $n, array_values(array_unique($seen)), (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn()]);
        PHP;
    [$code, $out] = $isolated($raiseR35, '128M');
    $raisedR35 = json_decode($out, true);
    check($code === 0 && is_array($raisedR35) && $raisedR35[0] === 200 && $raisedR35[1] === 1 && $raisedR35[2] >= 5 && $raisedR35[3] === ['256M'] && $raisedR35[4] === 12,
        'memory_limit 128M in each request, 256M to be had: every request of the import raises it, and it goes on to the end: ' . $code . ' ' . mb_substr($out, 0, 300));
    // The first's cannot be had in a next request (here, kept as no limit at all PHP reads): refused,
    // said why, nothing written, what was kept gone.
    [$dbN35, , $impN35] = $stepper35('steps-memory-none');
    $tablesN35 = tablesOf($dbN35);
    $memoryN35 = (string) ini_get('memory_limit');
    @ini_set('memory_limit', '512M');
    [$s, $r] = $impN35->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    $metaN35 = $stepsDir35 . '/' . ($r['step'] ?? 'x') . '/step.json';
    file_put_contents($metaN35, json_encode(['memory' => 'not to be had'] + (array) json_decode((string) @file_get_contents($metaN35), true)));
    [$s2, $r2] = $impN35->handle('POST', '/api/import/steps/' . ($r['step'] ?? ''), '', 'chief');
    @ini_set('memory_limit', $memoryN35);
    check($s === 200 && $s2 === 409 && ($r2['reason'] ?? null) === 'import-memory' && str_contains((string) ($r2['message'] ?? ''), 'memory_limit') && $sessions35() === [] && tablesOf($dbN35) === $tablesN35 && (int) $dbN35->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 0,
        'a next request whose PHP cannot have the first\'s memory_limit: refused, nothing written: ' . json_encode([$s, $s2, $r2['reason'] ?? null, $sessions35()]));
    // Another memory_limit in a next request (another PHP of the server): the first's is asked for and
    // its values used, not refused as a change of the site.
    [, , $impT35] = $stepper35('steps-memory');
    $memory35 = (string) ini_get('memory_limit');
    @ini_set('memory_limit', '512M');
    [$s, $r] = $impT35->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    @ini_set('memory_limit', '256M');
    [$s2, $r2] = $impT35->handle('POST', '/api/import/steps/' . ($r['step'] ?? ''), '', 'chief');
    $afterT35 = (string) ini_get('memory_limit');
    @ini_set('memory_limit', $memory35);
    check($s === 200 && $s2 === 200 && ($r2['more'] ?? null) === true && ($r2['done'] ?? null) === 4 && $afterT35 === '512M', 'memory_limit 512M, then 256M in the next request: the first\'s asked for, not "busy": ' . json_encode([$s2, $r2['reason'] ?? ($r2['done'] ?? null), $afterT35]));
    $impT35->handle('POST', '/api/import/steps/' . ($r['step'] ?? '') . '/cancel', '', 'chief');

    // T4: a post of no date made on the first request's day, the requests across midnight (Tokyo).
    $clockWas35 = $clock;
    $clock = 1_796_914_790_000; // 2026-12-10 23:59:50 JST
    $nodate35 = str_replace('<wp:post_date><![CDATA[2024-05-10 09:00:00]]></wp:post_date>', '<wp:post_date><![CDATA[]]></wp:post_date>', $blocksXml);
    [$dbD35, , $impD35] = $stepper35('steps-midnight');
    [$s, $r] = $impD35->handle('POST', '/api/import', $send($nodate35, false), 'chief');
    $nD35 = 0;
    while ($s === 200 && ($r['more'] ?? false) === true && $nD35++ < 100) {
        $clock += 20_000;
        [$s, $r] = $impD35->handle('POST', '/api/import/steps/' . $r['step'], '', 'chief');
    }
    $daysD35 = $dbD35->query("SELECT DISTINCT date FROM page_meta WHERE date <> '' AND date NOT LIKE '2024-%' ORDER BY date")->fetchAll(PDO::FETCH_COLUMN);
    $clock = $clockWas35;
    check($nodate35 !== $blocksXml && $s === 200 && ($r['run'] ?? null) === 1 && $daysD35 === ['2026-12-10'], 'a post of no date, the requests across midnight: taken in, dated the first request\'s day: ' . json_encode([$s, $r['reason'] ?? null, $daysD35]));

    // M2: a request's time is two thirds of the limit, 25 seconds at most (a CDN may stop a request
    // at 100); no limit (0): at once.
    $secondsOf35 = static function (int $limit) use ($dbOne35, $apiOne35, $format, $now, $tmp, $stepsDir35): ?float {
        $file = $tmp . '/php-limits-' . $limit . '.json';
        file_put_contents($file, json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'time' => ['limit' => $limit, 'extend' => false], 'memory' => ['limit' => -1, 'raise' => null]]));
        return (new \ReflectionMethod(WpImport::class, 'stepSeconds'))->invoke(new WpImport($dbOne35, $apiOne35, $format, now: $now, limits: new \WebGenEngine\Server\Limits($file), steps: $stepsDir35));
    };
    $timesOf35 = [$secondsOf35(30), $secondsOf35(300), $secondsOf35(0)];
    check($timesOf35 === [20.0, 25.0, null], 'a request\'s time: 20 s of 30, 25 s of 300, none without a limit: ' . json_encode($timesOf35));

    // T6, T7: a file of what is kept that is a link (one who can write the data folder) is not read through.
    $linked35 = static function (string $name, string $file) use ($stepper35, $send, $blocksXml, $stepsDir35, $tmp, $sessions35): array {
        [$db, , $imp] = $stepper35($name);
        [, $r] = $imp->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
        $imp->handle('POST', '/api/import/steps/' . $r['step'], '', 'chief');
        $at = $stepsDir35 . '/' . $r['step'] . '/' . $file;
        $elsewhere = $tmp . '/elsewhere-' . $name;
        copy($at, $elsewhere);
        unlink($at);
        symlink($elsewhere, $at);
        [$s, $r] = $imp->handle('POST', '/api/import/steps/' . $r['step'], '', 'chief');
        return [$s, $r['reason'] ?? null, $sessions35() === [], (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn(), is_file($elsewhere)];
    };
    $linkPart35 = $linked35('steps-link-part', 'part-0.bin');
    check($linkPart35 === [500, 'import-failed', true, 0, true], 'a part that is a link: not read, the import failed, nothing written: ' . json_encode($linkPart35));
    $linkRequest35 = $linked35('steps-link-request', 'request.json');
    check($linkRequest35 === [500, 'import-failed', true, 0, true], 'the request kept that is a link: not read, the import failed, nothing written: ' . json_encode($linkRequest35));

    // T1, T3b: a part read back is checked as the page made was (its source reads back as written,
    // its forms of the shape made), never written as it is.
    $tampered35 = static function (string $name, \Closure $change) use ($stepper35, $send, $blocksXml, $stepsDir35, $sessions35, $steps35): array {
        [$db, , $imp] = $stepper35($name);
        [, $r] = $imp->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
        $file = $stepsDir35 . '/' . $r['step'] . '/part-0.bin';
        $part = json_decode((string) file_get_contents($file), true);
        $n = array_key_first($part);
        $part[$n]['outcome']['made'] = $change($part[$n]['outcome']['made']);
        file_put_contents($file, json_encode($part, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $s = 200;
        $k = 0;
        while ($s === 200 && ($r['more'] ?? false) === true && $k++ < 100) {
            [$s, $r] = $imp->handle('POST', '/api/import/steps/' . $r['step'], '', 'chief');
        }
        return [$s, $r['reason'] ?? null, $sessions35() === [], (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn()];
    };
    check($tampered35('steps-tampered-source', static fn (array $m): array => ['source' => "this is not a source <<< <script>alert(1)</script>\n"] + $m) === [500, 'import-failed', true, 0], 'a part\'s source changed in the data folder: not written, the import failed');
    check($tampered35('steps-tampered-forms', static fn (array $m): array => ['forms' => 'not a list'] + $m) === [500, 'import-failed', true, 0], 'a part\'s forms not of the shape made: the import failed');
    check($tampered35('steps-tampered-form', static fn (array $m): array => ['forms' => [['id' => 'x', 'name' => 1, 'placed' => true, 'kind' => null]]] + $m) === [500, 'import-failed', true, 0], 'a part\'s form not of the shape made: the import failed');

    // The request that writes stopped (its time limit; here a failure kept as a fatal error leaves it):
    // sent again by its mark, before COMMIT it writes again; after COMMIT it answers what was written,
    // never "nothing made" nor a second time.
    $stopped35 = static function (string $name, string $where) use ($siteWithBlog, $format, $now, $limits35, $stepsDir35, $send, $blocksXml, $tmp, $sessions35): array {
        [$db, $api] = $siteWithBlog($name);
        $mark = '';
        $hook = static function (string $at) use ($where, $stepsDir35, $tmp, $name, &$mark): void {
            if ($at === $where) {
                // What a fatal error would leave: the folder as it was (the failure clears it, here).
                exec('cp -a ' . escapeshellarg($stepsDir35 . '/' . $mark) . ' ' . escapeshellarg($tmp . '/kept-' . $name));
                throw new \RuntimeException('stopped here');
            }
        };
        $imp = new WpImport($db, $api, $format, testHook: $hook, now: $now, limits: new \WebGenEngine\Server\Limits($limits35), steps: $stepsDir35, stepPages: 2);
        [$s, $r] = $imp->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
        $k = 0;
        while ($s === 200 && ($r['more'] ?? false) === true && $k++ < 100) {
            $mark = $r['step'];
            [$s, $r] = $imp->handle('POST', '/api/import/steps/' . $mark, '', 'chief');
        }
        @rename($tmp . '/kept-' . $name, $stepsDir35 . '/' . $mark);
        $pages = (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn();
        $again = new WpImport($db, $api, $format, now: $now, limits: new \WebGenEngine\Server\Limits($limits35), steps: $stepsDir35, stepPages: 2);
        [$s2, $r2] = $again->handle('POST', '/api/import/steps/' . $mark, '', 'chief');
        return [$s, $pages, $s2, $r2['run'] ?? ($r2['reason'] ?? null), $r2['report']['counts']['create'] ?? null, (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn(), (int) $db->query('SELECT COUNT(*) FROM wp_imports')->fetchColumn(), $sessions35() === []];
    };
    $beforeCommit35 = $stopped35('steps-stopped-write', 'write');
    // The run's number is not held: MySQL's AUTO_INCREMENT keeps the one a rolled-back insert took, so the
    // run written on the second try may be 2 there (1 on SQLite). One run, written once, is what is held.
    check(is_int($beforeCommit35[3]) && $beforeCommit35[3] >= 1 && array_replace($beforeCommit35, [3 => 1]) === [500, 0, 200, 1, 12, 12, 1, true], 'stopped before COMMIT, sent again: written then, once: ' . json_encode($beforeCommit35));
    $afterCommit35 = $stopped35('steps-stopped-committed', 'committed');
    check($afterCommit35 === [500, 12, 200, 1, 12, 12, 1, true], 'stopped after COMMIT, sent again: what was written is the answer, nothing written twice: ' . json_encode($afterCommit35));
}
$dbOne35 = $apiOne35 = $one35 = $db35 = $api35 = $imp35 = $dbC35 = $impC35 = $dbM35 = $apiM35 = $impM35 = $dbB35 = $impB35 = $impP35 = $dbW35 = $apiW35 = $dbL35 = $apiL35 = $impT35 = $dbD35 = $impD35 = null;

// ------------------------------------------------- part 36: the screens in English (admin-english.md §34)

// An import's answers are in the language of the request; its report is kept as keys and what fills
// them, and read in the language of whoever opens it. What an import makes (the pages' sources, their
// titles, ids and addresses, the pictures) is the same whatever the language.
$in36 = static function (string $lang, \Closure $do): mixed {
    $before = Words::speak(Words::in($lang));
    try {
        return $do();
    } finally {
        Words::speak($before);
    }
};
$isJa36 = static fn (string $text): bool => preg_match('/[\x{3001}-\x{303F}\x{3040}-\x{30FF}\x{3400}-\x{9FFF}\x{FF01}-\x{FF60}]/u', $text) === 1;
/** What an answer says to people, in order (each message, detail and note), taken out of it. */
$said36 = static function (mixed &$value, string $at = '') use (&$said36): array {
    $out = [];
    if (is_array($value)) {
        foreach ($value as $k => &$v) {
            if (in_array($k, ['message', 'detail', 'note'], true)) {
                $out[] = [$at . '.' . $k, $v];
                $v = '*';
            } else {
                $out = [...$out, ...$said36($v, is_int($k) ? $at : $at . '.' . $k)];
            }
        }
    }
    return $out;
};
/** What a report keeps to say (the same places), as it is in the database. */
$keptOf36 = static function (PDO $db) use ($said36): array {
    $report = json_decode((string) $db->query('SELECT report FROM wp_imports ORDER BY id DESC LIMIT 1')->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
    return $said36($report);
};
/** A report as the screen gets it (an empty list of the numbers is {} in PHP's answer, an object: never ===). */
$asSent36 = static fn (array $report): array => json_decode(json_encode($report, JSON_THROW_ON_ERROR), true);
/** Every string that fills a kept sentence (the site's own words), at any depth. */
$fills36 = static function (mixed $kept) use (&$fills36): array {
    return is_string($kept) ? [$kept] : (is_array($kept) ? array_merge([], ...array_map($fills36, array_values($kept['with'] ?? $kept['list'] ?? []))) : []);
};
$made36 = static fn (PDO $db): array => [
    $db->query('SELECT p.id, p.draft_source, p.draft_revision, p.published, m.title, m.date, m.description, m.path, m.seo_title, m.noindex FROM pages p LEFT JOIN page_meta m ON m.id = p.id ORDER BY p.id')->fetchAll(PDO::FETCH_ASSOC),
    $db->query('SELECT source, page, kind, terms FROM wp_import_items ORDER BY source')->fetchAll(PDO::FETCH_ASSOC),
];
$site36 = static function (string $name) use ($siteWithBlog, $format, $now): array {
    [$db, $api] = $siteWithBlog($name);
    return [$db, new WpImport($db, $api, $format, now: $now)];
};
$acfSiteOf36 = static function (string $name, ?array $declaration) use ($acfSite25): array {
    [$db, , $imp] = $acfSite25($name, $declaration);
    return [$db, $imp];
};
// The files of parts 4, 6 and 25, and one of what those do not have: builders, a broken gradient, a
// title too long, SEO plugins' words, a reusable part that is not there, one that uses itself.
$more36 = $export([
    $wp(1, 'page', '<!-- wp:block {"ref":77} /-->' . "\n" . '<!-- wp:block {"ref":3} /-->', ['title' => '部品']),
    $wp(2, 'post', '[et_pb_section]<p>本文</p>[/et_pb_section][fusion_builder_container]文[/fusion_builder_container]', ['title' => '']),
    $wp(3, 'wp_block', '<!-- wp:block {"ref":3} /-->', ['title' => '自分自身']),
    $wp(4, 'post', str_repeat('あ', 400_000), ['title' => '長い本文']),
    $wp(4, 'post', '<p>二つ目</p>', ['title' => '同じもの']),
    $wp(5, 'post', '<p>英語の題</p>', ['title' => 'x', 'extra' => $f25('ssp_meta_title', 'x', '検索結果の題 | %_site_title_%') . $f25('_yoast_wpseo_title', 'x', '別の検索結果の題')]),
]);
// Two values of 120 lines in a post's table: both named in one detail.
$lines36 = $export25([$wp(71, 'post', '<p>本文。</p>', ['extra' => $f25('memo', 'field_post_memo', $memo25) . $f25('log', 'field_post_log', $memo25)])]);
$linesAcf36 = ['v' => 1, 'types' => [], 'posts' => array_map(static fn (array $f): array => ['label' => $f[0], 'kind' => 'longtext', 'how' => 'longtext', 'from' => 'acf', 'key' => 'field_post_' . $f[1], 'meta' => $f[1], 'max' => 5000], [['メモ', 'memo'], ['記録', 'log']]), 'pages' => []];
$kinds36 = [
    'blocks' => [static fn (string $l): array => $site36('en-blocks-' . $l), $send($blocksXml, false), $send($blocksXml, true)],
    'classic' => [static fn (string $l): array => $site36('en-classic-' . $l), $send($classicXml, false), $send($classicXml, true)],
    'more' => [static fn (string $l): array => $site36('en-more-' . $l), $send($more36, false), $send($more36, true)],
    'acf, lines' => [static fn (string $l): array => $acfSiteOf36('en-acf-lines-' . $l, null), $send25($lines36, false, $linesAcf36), $send25($lines36, true, $linesAcf36)],
    'acf' => [static fn (string $l): array => $acfSiteOf36('en-acf-' . $l, $shared25['declaration']), $send25($xml25, false, $acf25), $send25($xml25, true, $acf25)],
    'acf, no types' => [static fn (string $l): array => $acfSiteOf36('en-acf-none-' . $l, null), $send25($xml25, false, $acf25), $send25($xml25, true, $acf25)],
    'acf, a type changed' => [static fn (string $l): array => $acfSiteOf36('en-acf-changed-' . $l, $changed25), $send25($xml25, false, $acf25), $send25($xml25, true, $acf25)],
];
$used36 = [];
foreach ($kinds36 as $what36 => [$siteOf36, $body36, $dry36]) {
    $of36 = [];
    foreach (['ja', 'en'] as $lang36) {
        [$db36, $imp36] = $siteOf36($lang36);
        [$s, $check36] = $in36($lang36, static fn (): array => $imp36->handle('POST', '/api/import', $dry36, 'chief'));
        [$s2, $done36] = $in36($lang36, static fn (): array => $imp36->handle('POST', '/api/import', $body36, 'chief'));
        $read36 = static fn (string $lang): array => $asMade($in36($lang, static fn (): array => $imp36->handle('GET', '/api/import/runs/' . ($done36['run'] ?? 0), '', 'chief'))[1]['report'] ?? ['items' => []]);
        $of36[$lang36] = ['status' => [$s, $s2], 'check' => $asSent36($check36['report'] ?? []), 'done' => $asSent36($done36['report'] ?? []), 'ja' => $read36('ja'), 'en' => $read36('en'), 'kept' => $s2 === 200 ? $keptOf36($db36) : [], 'made' => $s2 === 200 ? $made36($db36) : [], 'db' => (string) $db36->query('SELECT report FROM wp_imports')->fetchColumn()];
        if ($lang36 === 'en' && $what36 === 'blocks') {
            // A report kept before there were keys: its text as it is, to whoever reads it.
            $old36 = $of36['ja']['done'];
            $db36->prepare('UPDATE wp_imports SET report = ?, file = ?')->execute([json_encode($old36, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '（名前なし）']);
            check($read36('ja') === $old36 && $read36('en') === $old36, 'a report of before 2026-12-22 (its sentences text, in Japanese) is shown as it is, in either language');
            check($in36('en', static fn (): array => $imp36->handle('GET', '/api/import', '', 'chief'))[1]['runs'][0]['file'] === '（名前なし）', 'and the name of its file as it was kept');
            // One not of the form a report has (a row changed by hand): not found, or as it is; never an error.
            $broken36 = [];
            foreach (['{"counts":{}}', '{"items":null}', '{"items":"x"}', '[]', '[1,2]', '{"items":["x"]}', '{"items":[{"id":"x","notes":"x"}]}', '{"items":[{"id":"x","notes":["x"]}]}', '{"items":[],"acf":{"types":null,"entries":"x"}}'] as $row36) {
                $db36->prepare('UPDATE wp_imports SET report = ?')->execute([$row36]);
                try {
                    $broken36[$row36] = $in36('en', static fn (): array => $imp36->handle('GET', '/api/import/runs/' . ($done36['run'] ?? 0), '', 'chief'))[0];
                } catch (\Throwable $e) {
                    $broken36[$row36] = get_class($e);
                }
            }
            check(array_values($broken36) === [404, 404, 404, 404, 404, 200, 200, 200, 200], 'a report not of its form: ' . json_encode($broken36));
        }
        [$db36, $imp36] = [null, null];
    }
    [$ja36, $en36] = [$of36['ja'], $of36['en']];
    check($ja36['status'] === [200, 200] && $en36['status'] === [200, 200] && $ja36['made'] === $en36['made'] && $ja36['made'][0] !== [], "{$what36}: what an import makes is the same, asked in Japanese or in English: " . json_encode([$ja36['status'], $en36['status'], count($ja36['made'][0] ?? [])]));
    check($ja36['db'] !== '' && $ja36['db'] === $en36['db'], "{$what36}: and the report kept is the same, byte for byte");
    check($ja36['ja'] === $ja36['done'] && $en36['ja'] === $ja36['done'] && $ja36['en'] === $en36['done'] && $en36['en'] === $en36['done'], "{$what36}: imported in either language, its report is read in that of whoever opens it");
    [$plainJa36, $plainEn36] = [$ja36['done'], $en36['done']];
    [$wordsJa36, $wordsEn36] = [$said36($plainJa36), $said36($plainEn36)];
    check($plainJa36 === $plainEn36 && array_column($wordsJa36, 0) === array_column($wordsEn36, 0) && count($wordsEn36) === count($en36['kept']) && $wordsEn36 !== [], "{$what36}: only what it says differs between the languages (" . count($wordsEn36) . ' texts)');
    [$checkJa36, $checkEn36] = [$ja36['check'], $en36['check']];
    $checkedEn36 = $said36($checkEn36);
    check(count($said36($checkJa36)) === count($checkedEn36) && $checkJa36 === $checkEn36, "{$what36}: the check too");
    $left36 = [];
    foreach ($wordsEn36 as $n => [$at36, $text36]) {
        $kept36 = $en36['kept'][$n][1] ?? null;
        if (is_string($kept36)) {
            // Words of the old site's, with none of WGE's: as they are, in both.
            $text36 === $kept36 && $wordsJa36[$n][1] === $kept36 && !str_ends_with($at36, 'message') || $left36[] = [$at36, $text36];
            continue;
        }
        $used36[$kept36['word'] ?? $kept36['between'] ?? '?'] = true;
        $bare36 = str_replace(array_filter($fills36($kept36), static fn (string $f): bool => $f !== ''), '', $text36);
        if ($isJa36($bare36) || $text36 === '' || $text36 === $wordsJa36[$n][1] && !str_starts_with((string) ($kept36['word'] ?? ''), 'import-content.detail.component')) {
            $left36[] = [$at36, $text36];
        }
    }
    check($left36 === [], "{$what36}: in English, no Japanese but the site's own words: " . json_encode(array_slice($left36, 0, 5), JSON_UNESCAPED_UNICODE));
}
check(count($used36) > 45 && isset($used36['import.detail.separator'], $used36['import.detail.plugin'], $used36['import-data.detail.separator'], $used36['import-data.detail.field'], $used36['import-data.refused.changed'], $used36['import-data.refused.not-saved'], $used36['import.skip.duplicate'], $used36['import.skip.too-long']), 'the sentences kept that these imports say: ' . count($used36) . ': ' . json_encode(array_keys($used36)));
$kinds36 = $of36 = $ja36 = $en36 = null;

// Every sentence a table of codes names is said in both languages (each code has its key).
$tables36 = [WpContent::MESSAGES, WpContent::FORM_MESSAGES, WpImport::MESSAGES, (new ReflectionClassConstant(WpImport::class, 'SKIPS'))->getValue(), (new ReflectionClassConstant(WpImport::class, 'BLOCK_REFUSALS'))->getValue(), AcfValue::NOTES, ImportData::MESSAGES];
[$jaTable36, $enTable36] = [$tableOf('ja'), $tableOf('en')];
$missing36 = array_filter(array_merge([], ...array_map('array_values', $tables36)), static fn (string $key): bool => !isset($jaTable36[$key], $enTable36[$key]));
check(count(array_merge([], ...array_map('array_values', $tables36))) === 125 && $missing36 === [], 'every code of the import\'s tables has its sentence in both languages: ' . json_encode(array_values($missing36)));

// The refusals and what is said at once, in the language of the request.
[$dbR36, $impR36] = $site36('en-refused');
$wrong36 = static fn (array $more): string => json_encode(['name' => 'export.xml', 'data' => base64_encode($blocksXml), 'dryRun' => true] + $more);
$asks36 = [
    'nothing sent' => $impR36->handle(...), 'not an export' => $send('<html></html>', true), 'empty' => $send('', true), 'a feed' => $send('<?xml version="1.0"?><rss version="2.0"><channel><title>x</title></channel></rss>', true),
    'broken' => $send(substr($blocksXml, 0, 3_000), true), 'a doctype' => $send('<?xml version="1.0"?><!DOCTYPE rss><rss></rss>', true), 'deep' => $send(str_repeat('<a>', 2_000), true),
    'the table of addresses' => $wrong36(['links' => 1]), 'Yoast' => $wrong36(['yoast' => 1]), 'All in One SEO' => $wrong36(['aioseo' => 1]), 'forms' => $wrong36(['forms' => 1]), 'too many forms' => $wrong36(['forms' => array_fill(0, 201, [])]), 'ACF' => $wrong36(['acf' => 1]),
    'the search engines' => $wrong36(['blogPublic' => 7]), 'the width' => $wrong36(['pageWidth' => 'x']),
];
$asks36['nothing sent'] = '';
$answers36 = [];
foreach (['ja', 'en'] as $lang36) {
    foreach ($asks36 as $what36 => $body36) {
        $answers36[$what36][$lang36] = $in36($lang36, static fn (): array => $impR36->handle('POST', '/api/import', $body36, 'chief'));
    }
    $answers36['too many blocks'][$lang36] = $in36($lang36, static fn (): array => $impR36->handle('POST', '/api/import/blocks', json_encode(['base' => 'https://old.example.com', 'items' => array_fill(0, 101, ['key' => 'a', 'markup' => 'x'])]), 'chief'));
    $answers36['a mark not given'][$lang36] = $in36($lang36, static fn (): array => $impR36->handle('POST', '/api/import/steps/' . str_repeat('0', 32), '', 'chief'));
    $answers36['no such file'][$lang36] = $in36($lang36, static fn (): array => $impR36->fromFile($tmp . '/no-such.xml', true, '#command-line'));
    $answers36['neither a site nor a blog'][$lang36] = $in36($lang36, static fn (): array => [409, ['reason' => 'import-site', 'message' => (new ReflectionMethod(WpImport::class, 'usable'))->invoke($impR36, ['edition' => false, 'site' => false, 'blog' => false])]]);
}
$bad36 = [];
foreach ($answers36 as $what36 => ['ja' => $a, 'en' => $b]) {
    $file36 = $what36 === 'no such file';
    if ($a[0] < 400 || $a[0] !== $b[0] || ($a[1]['reason'] ?? null) !== ($b[1]['reason'] ?? 0) || !$isJa36($a[1]['message'] ?? '') || $isJa36($b[1]['message'] ?? 'あ') || !$file36 && (!str_ends_with($a[1]['message'], '。') || !str_ends_with($b[1]['message'], '.'))) {
        $bad36[$what36] = [$a, $b];
    }
}
check(count($answers36) === 19 && $bad36 === [], 'each refusal in the language of the request, the same but for its words: ' . json_encode($bad36, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
// Pieces of block markup (a theme's parts): what is made is the same, its notes and refusals said.
$pieces36 = json_encode(['base' => 'https://old.example.com', 'items' => [['key' => 'a', 'markup' => '<!-- wp:latest-posts /--><!-- wp:shortcode -->[gallery_x id="1"]<!-- /wp:shortcode -->'], ['key' => 'b', 'markup' => str_repeat('a', Wxr::MAX_CONTENT + 1)]]]);
[$piecesJa36, $piecesEn36] = [$in36('ja', static fn (): array => $impR36->handle('POST', '/api/import/blocks', $pieces36, 'chief')), $in36('en', static fn (): array => $impR36->handle('POST', '/api/import/blocks', $pieces36, 'chief'))];
$sentences36 = array_map(static fn (array $w): string => (string) $w[1], array_values(array_filter($said36($piecesEn36), static fn (array $w): bool => !str_ends_with($w[0], 'detail'))));
$said36($piecesJa36);
check($piecesEn36[0] === 200 && $piecesJa36 === $piecesEn36 && count($sentences36) >= 3 && array_filter($sentences36, static fn (string $m): bool => $isJa36($m) || !str_ends_with($m, '.')) === [], 'block markup\'s notes and refusals in English, the sources the same: ' . json_encode($sentences36, JSON_UNESCAPED_UNICODE));
// The state: what is said of the server's limits, and a file without a name.
file_put_contents($tmp . '/php-limits-36.json', json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'time' => ['limit' => 30, 'extend' => false], 'memory' => ['limit' => 64 * 1024 * 1024, 'raise' => false]]));
$impL36 = new WpImport($dbR36, $siteWithBlog('en-limits')[1], $format, now: $now, limits: new \WebGenEngine\Server\Limits($tmp . '/php-limits-36.json', PHP_SAPI, static fn (): string => '64M'));
$notes36 = array_map(static fn (string $lang): array => array_map(static fn (?array $l): string => $l['note'] ?? '', array_intersect_key($in36($lang, static fn (): array => $impL36->state()), ['timeLimit' => 1, 'memoryLimit' => 1])), ['ja' => 'ja', 'en' => 'en']);
check(count($notes36['en']) === 2 && str_contains($notes36['en']['timeLimit'] ?? '', '30 seconds') && str_contains($notes36['en']['memoryLimit'] ?? '', '64 MB') && !$isJa36(implode('', $notes36['en'])) && $isJa36($notes36['ja']['timeLimit'] ?? ''), 'the server\'s limits said in English: ' . json_encode($notes36, JSON_UNESCAPED_UNICODE));
[$s, $nameless36] = $in36('en', static fn (): array => $impR36->handle('POST', '/api/import', $send($export([$wp(1, 'post', '<p>a</p>')]), false, " \n"), 'chief'));
$names36 = array_map(static fn (string $lang): array => [$in36($lang, static fn (): array => $impR36->state())['runs'][0]['file'] ?? null, $in36($lang, static fn (): array => $impR36->handle('GET', '/api/import/runs/1', '', 'chief'))[1]['report']['file']['name'] ?? null], ['ja' => 'ja', 'en' => 'en']);
check($s === 200 && $names36['ja'] === ['（名前なし）', '（名前なし）'] && $names36['en'][0] === $names36['en'][1] && $names36['en'][0] === ($nameless36['report']['file']['name'] ?? null) && $names36['en'][0] !== '' && !$isJa36((string) $names36['en'][0]), 'a file without a name: said so in the language of whoever reads: ' . json_encode($names36, JSON_UNESCAPED_UNICODE));
$dbR36 = $impR36 = $impL36 = null;

// In steps, the language changed between two of them (another tab): it goes on, and what it makes and
// keeps is what one at once does. (What it read is told by its fingerprint: never by its words.)
if ($hasSteps35) {
    [$dbS36, , $impS36] = $stepper35('en-steps');
    [$s, $r] = $in36('ja', static fn (): array => $impS36->handle('POST', '/api/import', $send($blocksXml, false), 'chief'));
    $turns36 = 0;
    while ($s === 200 && ($r['more'] ?? false) === true && $turns36 < 100) {
        $mark36 = $r['step'];
        [$s, $r] = $in36(++$turns36 % 2 === 1 ? 'en' : 'ja', static fn (): array => $impS36->handle('POST', '/api/import/steps/' . $mark36, '', 'chief'));
    }
    [$dbO36, $impO36] = $site36('en-steps-at-once');
    $impO36->handle('POST', '/api/import', $send($blocksXml, false), 'chief');
    $kept36 = static fn (PDO $db): string => (string) $db->query('SELECT report FROM wp_imports')->fetchColumn();
    check($s === 200 && $turns36 >= 5 && $made36($dbS36) === $made36($dbO36) && $kept36($dbS36) === $kept36($dbO36), 'the language changed between the steps: taken in as at once, the report kept the same: ' . json_encode([$s, $turns36, $r['reason'] ?? null, $r['message'] ?? null], JSON_UNESCAPED_UNICODE));
    [$dbS36, $impS36, $dbO36, $impO36] = [null, null, null, null];
}

// The report's limit (MAX_REPORT) is of what is kept and of what is answered: 1,500 pages of eight notes
// each, some 1.3 MB as keys but past 2 MB as sentences, is cut as it was before there were keys, and
// alike in both languages.
$sizes36 = [];
$noted36 = $export(array_map(static fn (int $i): string => $wp($i, 'post', implode("\n", array_fill(0, 8, '<!-- wp:html --><div><p>a</p></div><!-- /wp:html -->'))), range(1, 1_500)));
foreach (['ja', 'en'] as $lang36) {
    [$dbW36, $impW36] = $site36('en-large-' . $lang36);
    [$s, $large36] = $in36($lang36, static fn (): array => $impW36->handle('POST', '/api/import', $send($noted36, false), 'chief'));
    $sizes36[$lang36] = [$s, $large36['report']['trimmed'] ?? false, count($large36['report']['items'] ?? []), array_sum(array_map(static fn (array $i): int => count($i['notes']), $large36['report']['items'] ?? [])), strlen((string) $dbW36->query('SELECT report FROM wp_imports')->fetchColumn()) <= 2_000_000, strlen((string) json_encode($large36, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) <= 2_000_000];
    $dbW36 = $impW36 = $large36 = null;
}
check($sizes36['ja'] === $sizes36['en'] && $sizes36['ja'][0] === 200 && $sizes36['ja'][1] === true && $sizes36['ja'][4] === true && $sizes36['ja'][5] === true && $sizes36['en'][5] === true, 'a report large as sentences: cut within 2 MB, kept and answered, alike in both languages: ' . json_encode($sizes36));

// The command line speaks WGE_LANG's language (admin-english.md §4.3); its report is kept as any.
file_put_contents($tmp . '/en.xml', $export([$wp(3601, 'page', '<!-- wp:latest-posts /-->', ['title' => 'コマンドラインの英語'])]));
putenv('WGE_LANG=en');
[$codeE36, , $errE36] = $runEntry(['--import-wxr', $tmp . '/no-such.xml']);
[$codeF36, , $errF36] = $runEntry(['--import-wxr', $entryData . '/wge-origin-none.xml', '--dry-run']);
[$codeI36, $outI36, $errI36] = $runEntry(['--import-wxr', $tmp . '/en.xml']);
putenv('WGE_LANG');
[$codeJ36, , $errJ36] = $runEntry(['--import-wxr', $tmp . '/no-such.xml']);
check($codeE36 === 1 && str_contains($errE36, 'File not found: ' . $tmp . '/no-such.xml') && $codeF36 === 1 && !$isJa36($errF36) && $codeJ36 === 1 && str_contains($errJ36, 'ファイルがありません: ' . $tmp . '/no-such.xml'), 'the command line refuses in WGE_LANG\'s language, Japanese without it: ' . json_encode([$codeE36, $errE36, $codeJ36, $errJ36], JSON_UNESCAPED_UNICODE));
$edb36 = TestDb::open('sqlite:' . $entryData . '/wge.sqlite');
$row36 = json_decode((string) $edb36->query('SELECT report FROM wp_imports ORDER BY id DESC LIMIT 1')->fetchColumn(), true);
check($codeI36 === 0 && ($row36['items'][0]['notes'][0]['message'] ?? null) === Words::keep(WpContent::MESSAGES['dynamic']), 'and its report is kept as keys: ' . json_encode([$codeI36, $outI36, $errI36, $row36['items'][0]['notes'][0] ?? null], JSON_UNESCAPED_UNICODE));
$edb36 = null;

$db16 = $api16 = $db = $api = $importer = $db7 =$api7 = $imp7 = $db8 = $api8 = $failing = $racing = $db11 = $api11 = $db11b = $api11b = $withTerms = $refusing = $sdb = $sapi = $db14 = $api14 = $db15 = $api15 = $imp15 = null;
$blogOnlyDb = $blogOnly = $siteOnlyDb = $siteOnly = $plainDb = $plain = $plainImporter = $edDb = $edition = null;
removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (WordPress import): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
