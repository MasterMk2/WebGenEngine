<?php
// Tests for a blog's categories and tags (docs/design/taxonomy.md): names and slugs, the ways in,
// the posts' links and the pages of each (a blog alone and a site's blog), the ledger, publishing at
// a set time, --rebuild, a restore, the roles on its own (Standalone), the import's functions, and
// that a site which uses none stays as it was.
// Usage: php packages/server/test-taxonomy.php (WGE_TEST_MYSQL: its data in MySQL, test-db-open.php)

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
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Backups.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\Taxonomy;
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

/** Every file under $dir by its path from there, with its bytes. @return array<string, string> */
function snapshot(string $dir): array
{
    $out = [];
    $walk = static function (string $at) use (&$walk, &$out, $dir): void {
        foreach (is_dir($at) ? scandir($at) : [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = "{$at}/{$name}";
            if (is_dir($path)) {
                $walk($path);
            } else {
                $out[substr($path, strlen($dir) + 1)] = (string) file_get_contents($path);
            }
        }
    };
    $walk($dir);
    ksort($out);
    return $out;
}

/**
 * The pages in $dir as the version before 2026-12-12 wrote them: each <title> its own title (its
 * og:title), without the name (rendering.md §5.2). The paths of those changed.
 *
 * @return list<string>
 */
function asBefore(string $dir): array
{
    $changed = [];
    foreach (snapshot($dir) as $path => $html) {
        if (str_ends_with($path, '.html') && preg_match('#<meta property="og:title" content="([^"]*)">#', $html, $og) === 1 && preg_match('#<title>[^<]*</title>#', $html, $t) === 1 && $t[0] !== '<title>' . $og[1] . '</title>') {
            file_put_contents($dir . '/' . $path, str_replace($t[0], '<title>' . $og[1] . '</title>', $html));
            $changed[] = $path;
        }
    }
    return $changed;
}

function tables(PDO $db): array
{
    return $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-taxonomy-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$body = static fn (string $title): string => "<Section>\n  <Heading level=\"1\">{$title}</Heading>\n  <Text>合成の本文</Text>\n</Section>\n";

/** A blog alone ($siteDir) or a site with its blog, with its own clock; [api, db, post(), get()]. */
$make = static function (string $dir, bool $inSite = false, array $more = []) use ($format, $renderer, $schema, $json): array {
    mkdir($dir, 0775, true);
    $db = TestDb::open('sqlite::memory:');
    $clock = 1_764_000_000_000;
    $now = static function () use (&$clock): int {
        return $clock += 1000;
    };
    $url = $inSite ? 'https://fest.example/' : 'https://blog.example/';
    $api = new Api(...['db' => $db, 'siteDir' => $dir, 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'siteUrl' => $url, 'blog' => new Blog('合成のブログ', $format, $renderer, $inSite ? 'https://fest.example/blog/' : $url)]
        + ($inSite ? ['site' => new Site('合成の祭', $schema, null, Site::parseShare('/img/icon.png', '', ''))] : []) + $more);
    $post = static fn (string $path, array $b = []): array => $api->handle('POST', $path, json_encode($b, JSON_UNESCAPED_UNICODE), $json);
    $get = static fn (string $path): array => $api->handle('GET', $path, '', []);
    return [$api, $db, $post, $get, &$clock];
};

// ------------------------------------------------- part 1: names and slugs

check(Taxonomy::slugFor('', 'News & Events') === 'news-events', 'a name in ASCII: lower case, joined by hyphens');
check(Taxonomy::slugFor('', 'ＮＥＷＳ　２０２６') === 'news-2026', 'full-width letters, digits and spaces are read as half-width');
check(Taxonomy::slugFor('', 'お知らせ') === substr(hash('sha256', 'お知らせ'), 0, 8), 'a name with Japanese: the first 8 hex digits of its SHA-256: ' . Taxonomy::slugFor('', 'お知らせ'));
check(Taxonomy::slugFor('', '夏祭り2026') === substr(hash('sha256', '夏祭り2026'), 0, 8), 'Japanese with digits is never cut down to its digits');
check(Taxonomy::slugFor('%e3%81%8a%e7%9f%a5%e3%82%89%e3%81%9b', 'x') === Taxonomy::slugFor('', 'お知らせ'), 'a WordPress slug written with % is read back first: the same as its name gives');
check(Taxonomy::slugFor('Summer_Fest', 'x') === 'summer-fest' && Taxonomy::slugFor('news', 'お知らせ') === 'news', 'a slug given (an import\'s) is used before the name');
check(Taxonomy::slugFor('', '!!!') === substr(hash('sha256', '!!!'), 0, 8) && strlen(Taxonomy::slugFor('', str_repeat('ab ', 40))) <= 64, 'no letters: the hash; never longer than 64');
check(Taxonomy::slugFor('%ff%fe', 'x') === substr(hash('sha256', "\xff\xfe"), 0, 8), 'a slug that is not UTF-8 once read back: its hash');
foreach (['news', 'news-2026', 'a', str_repeat('a', 64)] as $s) {
    check(Taxonomy::validSlug($s), "a slug: {$s}");
}
foreach (['', 'News', '-a', 'a-', 'a--b', 'a_b', str_repeat('a', 65), 'お知らせ'] as $s) {
    check(!Taxonomy::validSlug($s), 'not a slug: ' . json_encode($s));
}
check(Taxonomy::cleanName('  お知らせ　') === 'お知らせ' && Taxonomy::cleanName(str_repeat('あ', 80)) === str_repeat('あ', 80), 'a name: its spaces at either end (full-width too) taken off; 80 characters');
foreach (['', '   ', str_repeat('あ', 81), "a\nb", "a\tb", "\xff", 3, null] as $bad) {
    check(Taxonomy::cleanName($bad) === null, 'not a name: ' . json_encode($bad, JSON_INVALID_UTF8_SUBSTITUTE));
}
check(Taxonomy::cleanDescription('') === '' && Taxonomy::cleanDescription(str_repeat('説', 300)) !== null && Taxonomy::cleanDescription(str_repeat('説', 301)) === null && Taxonomy::cleanDescription("a\nb") === null, 'a description: one line of 300 characters at most, or none');

// ------------------------------------------------- part 2: where there are none

[$noneApi, $noneDb, $nonePost, $noneGet] = $make($tmp . '/none');
$before = tables($noneDb);
[$status, $reply] = $noneGet('/api/terms');
check($status === 200 && $reply['categories'] === [] && $reply['tags'] === [], 'a blog with none lists none: ' . json_encode($reply));
$nonePost('/api/pages/20261201-aaaa/load', ['initialSource' => $body('合成の記事'), 'meta' => ['title' => '合成の記事', 'date' => '2026-12-01']]);
[$status, $reply] = $nonePost('/api/pages/20261201-aaaa/terms', ['categories' => [], 'tags' => []]);
check($status === 200 && $reply['terms'] === ['categories' => [], 'tags' => []], 'giving a post nothing is fine');
[$status, $reply] = $nonePost('/api/pages/20261201-aaaa/terms', ['categories' => [1], 'tags' => []]);
check($status === 422 && $reply['reason'] === 'invalid-terms', 'giving one that is not there is refused');
[$status, $reply] = $nonePost('/api/terms', ['kind' => 'category', 'name' => '']);
check($status === 422 && $reply['reason'] === 'invalid-name', 'a category without a name is refused');
[$status, $reply] = $nonePost('/api/terms', ['kind' => 'section', 'name' => 'x']);
check($status === 400 && $reply['reason'] === 'bad-request', 'a kind that is neither is refused');
check(tables($noneDb) === $before && !in_array('terms', $before, true), 'reading, giving nothing and refused changes make no table: ' . json_encode(tables($noneDb)));
[, $listed] = $noneGet('/api/pages');
[, $loaded] = $nonePost('/api/pages/20261201-aaaa/load', ['initialSource' => '']);
check(!array_key_exists('terms', $listed['pages'][0]) && !array_key_exists('terms', $loaded['meta']), 'the list and the meta say nothing of them, as before');
[$status, $reply] = $noneGet('/api/terms/1');
check($status === 405 && $reply['reason'] === 'method', 'one is not read by itself (the list has them all)');
// A site with no blog, and an edition's: no such ways (as before: not found), and no table.
$siteOnly = new Api(TestDb::open('sqlite::memory:'), $tmp . '/site-only', $format, $renderer, site: new Site('合成の祭', $schema));
$edition = new Api($edDb = TestDb::open('sqlite::memory:'), $tmp . '/edition', $format, $renderer, blog: new Blog('合成のブログ', $format, $renderer), site: new Site('合成の祭', $schema), edition: ['id' => 'y2026', 'label' => '2026', 'state' => 'live']);
foreach ([$siteOnly, $edition] as $i => $other) {
    [$status, $reply] = $other->handle('GET', '/api/terms', '', []);
    [$status2, $reply2] = $other->handle('POST', '/api/terms', json_encode(['kind' => 'tag', 'name' => 'x']), $json);
    check($status === 404 && $reply['reason'] === 'not-found' && $status2 === 404, ['a site without a blog', 'an edition\'s site'][$i] . ' has no categories nor tags (not found, as before)');
    check($other->taxonomy() === null, 'and none for an import there');
}
$edition->handle('POST', '/api/pages/20261201-bbbb/load', json_encode(['initialSource' => $body('x'), 'meta' => ['title' => 'x', 'date' => '2026-12-01']]), $json);
[$status, $reply] = $edition->handle('POST', '/api/pages/20261201-bbbb/terms', json_encode(['categories' => [], 'tags' => []]), $json);
check($status === 404 && $reply['reason'] === 'not-found' && !in_array('terms', tables($edDb), true), 'nor a post\'s there (not found, as before)');

// Categories on a draft only: the site is written as one with none, to the byte (a blog alone and a site's).
foreach ([false, true] as $inSite) {
    [, , $withPost] = $make($tmp . '/twin-with-' . (int) $inSite, $inSite);
    [, , $plainPost] = $make($tmp . '/twin-plain-' . (int) $inSite, $inSite);
    [, $made] = $withPost('/api/terms', ['kind' => 'category', 'name' => '下書きだけ']);
    foreach ([$withPost, $plainPost] as $p) {
        $p('/api/pages/20261201-aaaa/load', ['initialSource' => $body('公開'), 'meta' => ['title' => '合成の公開', 'date' => '2026-12-01']]);
        $p('/api/pages/20261202-bbbb/load', ['initialSource' => $body('下書き'), 'meta' => ['title' => '合成の下書き', 'date' => '2026-12-02']]);
    }
    $withPost('/api/pages/20261202-bbbb/terms', ['categories' => [$made['term']['id']], 'tags' => []]);
    foreach ([$withPost, $plainPost] as $p) {
        $p('/api/pages/20261201-aaaa/publish', ['revision' => 0]);
    }
    check(snapshot($tmp . '/twin-with-' . (int) $inSite) === snapshot($tmp . '/twin-plain-' . (int) $inSite), ($inSite ? 'a site\'s blog' : 'a blog alone') . ' with a category on a draft only writes what one with none writes');
}

// ------------------------------------------------- part 3: making, changing, deleting (a blog alone)

$blogDir = $tmp . '/blog';
[$api, $db, $post, $get] = $make($blogDir);
[$status, $reply] = $post('/api/terms', ['kind' => 'category', 'name' => '  お知らせ ', 'description' => '祭のお知らせ']);
$news = $reply['term'] ?? [];
check($status === 200 && $news['name'] === 'お知らせ' && $news['slug'] === Taxonomy::slugFor('', 'お知らせ') && $news['address'] === 'category/' . $news['slug'] . '/' && $news['parent'] === null && $news['description'] === '祭のお知らせ', 'a category is made, its slug from its name: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
check(in_array('terms', tables($db), true) && in_array('post_terms', tables($db), true), 'the tables are made with the first one');
[$status, $reply] = $post('/api/terms', ['kind' => 'category', 'name' => 'イベント', 'parent' => $news['id']]);
$event = $reply['term'] ?? [];
check($status === 200 && $event['parent'] === $news['id'], 'a category under another');
[, $reply] = $post('/api/terms', ['kind' => 'tag', 'name' => 'Summer Fest']);
$summer = $reply['term'] ?? [];
check(($summer['slug'] ?? null) === 'summer-fest' && !array_key_exists('parent', $summer) && $summer['address'] === 'tag/summer-fest/', 'a tag, with no parent: ' . json_encode($summer));
[$status, $reply] = $post('/api/terms', ['kind' => 'tag', 'name' => 'summer fest']);
check($status === 409 && $reply['reason'] === 'name-taken' && $reply['id'] === $summer['id'], 'a name is one tag\'s, in any case');
[$status, $reply] = $post('/api/terms', ['kind' => 'tag', 'name' => 'Summer-Fest']);
check($status === 200 && $reply['term']['slug'] === 'summer-fest-2', 'another name with the same slug gets -2');
$post('/api/terms/' . $reply['term']['id'] . '/delete');
[$status, $reply] = $post('/api/terms', ['kind' => 'category', 'name' => 'お知らせ']);
check($status === 409 && $reply['reason'] === 'name-taken', 'a name is one category\'s among the same parent\'s');
[$status, $reply] = $post('/api/terms', ['kind' => 'category', 'name' => 'お知らせ', 'parent' => $event['id']]);
check($status === 200, 'the same name under another parent is fine');
$deep = $reply['term'];
[$status, $reply] = $post('/api/terms', ['kind' => 'tag', 'name' => 'x', 'parent' => $news['id']]);
check($status === 422 && $reply['reason'] === 'invalid-parent', 'a tag has no parent');
[$status, $reply] = $post('/api/terms', ['kind' => 'category', 'name' => 'y', 'parent' => $summer['id']]);
check($status === 422 && $reply['reason'] === 'invalid-parent', 'a category\'s parent is a category');
[$status, $reply] = $post('/api/terms', ['kind' => 'category', 'name' => 'y', 'parent' => 9999]);
check($status === 422 && $reply['reason'] === 'invalid-parent', 'one that is there');
[$status] = $post('/api/terms', ['kind' => 'category', 'name' => 'y', 'parent' => (string) $news['id']]);
check($status === 400, 'an id is a number');
foreach ([["a\nb", 'invalid-name'], [str_repeat('名', 81), 'invalid-name']] as [$name, $why]) {
    [$status, $reply] = $post('/api/terms', ['kind' => 'tag', 'name' => $name]);
    check($status === 422 && $reply['reason'] === $why, "refused: {$why}");
}
[$status, $reply] = $post('/api/terms', ['kind' => 'tag', 'name' => 'z', 'description' => str_repeat('説', 301)]);
check($status === 422 && $reply['reason'] === 'invalid-description', 'a description of 301 characters is refused');
[$status, $reply] = $post('/api/terms/' . $news['id'], ['name' => 'お知らせ', 'parent' => $deep['id']]);
check($status === 422 && $reply['reason'] === 'invalid-parent', 'a category never goes under its own descendant');
[$status, $reply] = $post('/api/terms/' . $news['id'], ['name' => 'お知らせ', 'parent' => $news['id']]);
check($status === 422 && $reply['reason'] === 'invalid-parent', 'nor under itself');
[$status, $reply] = $post('/api/terms/9999', ['name' => 'x']);
[$status2, $reply2] = $post('/api/terms/9999/delete');
check($status === 404 && $status2 === 404 && $reply['reason'] === 'not-found', 'changing or deleting one that is not there: not found');
[$status, $reply] = $post('/api/terms/' . $deep['id'], ['name' => 'お知らせ']);
check($status === 200 && $reply['term']['parent'] === $event['id'], 'a change that leaves out the parent keeps it');
[, $reply] = $get('/api/terms');
check(array_column($reply['categories'], 'name') === ['お知らせ', 'イベント', 'お知らせ'] && array_column($reply['categories'], 'depth') === [0, 1, 2], 'categories are listed as a tree, with their depth: ' . json_encode(array_column($reply['categories'], 'name'), JSON_UNESCAPED_UNICODE));
$post('/api/terms/' . $deep['id'] . '/delete');

// ------------------------------------------------- part 4: posts with them, published (a blog alone)

$page = static function (callable $post, string $id, string $title, string $date): void {
    global $body;
    $post("/api/pages/{$id}/load", ['initialSource' => $body($title), 'meta' => ['title' => $title, 'date' => $date]]);
};
$page($post, '20261201-a001', '合成の一つ目', '2026-12-01');
$page($post, '20261202-a002', '合成の二つ目', '2026-12-02');
$page($post, '20261203-a003', '合成の下書き', '2026-12-03');
$page($post, '20261204-a004', '合成の分類なし', '2026-12-04');
[$status, $reply] = $post('/api/pages/20261201-a001/terms', ['categories' => [$event['id']], 'tags' => [$summer['id']]]);
check($status === 200 && $reply['terms'] === ['categories' => [$event['id']], 'tags' => [$summer['id']]], 'a post is given a category and a tag');
$post('/api/pages/20261202-a002/terms', ['categories' => [$news['id']], 'tags' => []]);
$post('/api/pages/20261203-a003/terms', ['categories' => [$news['id']], 'tags' => [$summer['id']]]);
check(!is_dir($blogDir . '/category') && !is_dir($blogDir . '/tag'), 'nothing is written while no published post has one');
foreach ([[['categories' => [9999], 'tags' => []], 422, 'invalid-terms'], [['categories' => [$summer['id']], 'tags' => []], 422, 'invalid-terms'], [['categories' => [], 'tags' => [$news['id']]], 422, 'invalid-terms'], [['categories' => [], 'tags' => ['1']], 400, 'bad-request'], [['categories' => []], 400, 'bad-request'], [['categories' => range(1, 21), 'tags' => []], 422, 'invalid-terms']] as [$b, $want, $why]) {
    [$status, $reply] = $post('/api/pages/20261204-a004/terms', $b);
    check($status === $want && $reply['reason'] === $why, "refused ({$why}): " . json_encode($b));
}
[$status, $reply] = $post('/api/pages/nopage/terms', ['categories' => [], 'tags' => []]);
check($status === 404 && $reply['reason'] === 'not-loaded', 'a page that is not there: not loaded');
$post('/api/pages/part-header/load', ['initialSource' => "<Section>\n  <Text>合成のヘッダー</Text>\n  <Image src=\"../media/0123456789abcdef.png\" alt=\"合成のロゴ\" />\n</Section>\n"]);
[$status, $reply] = $post('/api/pages/part-header/terms', ['categories' => [], 'tags' => []]);
check($status === 409 && $reply['reason'] === 'not-post', 'the header is no post');
foreach (['20261201-a001', '20261202-a002', '20261204-a004'] as $id) {
    $post("/api/pages/{$id}/publish", ['revision' => 0]);
}
$one = (string) file_get_contents($blogDir . '/20261201-a001/index.html');
$two = (string) file_get_contents($blogDir . '/20261202-a002/index.html');
$four = (string) file_get_contents($blogDir . '/20261204-a004/index.html');
check(str_contains($one, "<ul class=\"wge-post-categories\" aria-label=\"カテゴリー\">\n      <li><a href=\"../" . $event['address'] . "\">イベント</a></li>\n    </ul>") && strpos($one, 'wge-post-categories') > strpos($one, 'wge-post-date'), 'a post lists its category under its date');
check(str_contains($one, "<ul class=\"wge-post-tags\" aria-label=\"タグ\">\n      <li><a href=\"../tag/summer-fest/\">Summer Fest</a></li>\n    </ul>") && strpos($one, 'wge-post-tags') < strpos($one, 'wge-post-pager'), 'and its tag after its text, before the posts on either side');
check(!str_contains($four, 'wge-post-categories') && !str_contains($four, 'wge-post-tags'), 'a post with none has neither');
$frame = static fn (Blog $b, ?array $terms): string => $b->framePost("<main class=\"wge-page\">\n  <p>x</p>\n</main>\n", '2026-12-01', null, null, $terms);
$plain = new Blog('合成のブログ', $format, $renderer);
check($frame($plain, null) === $plain->framePost("<main class=\"wge-page\">\n  <p>x</p>\n</main>\n", '2026-12-01') && $frame($plain, ['categories' => [], 'tags' => []]) === $frame($plain, null), 'a post with none is framed as before, to the byte');
$newsPage = (string) @file_get_contents($blogDir . '/' . $news['address'] . 'index.html');
$eventPage = (string) @file_get_contents($blogDir . '/' . $event['address'] . 'index.html');
$tagPage = (string) @file_get_contents($blogDir . '/tag/summer-fest/index.html');
check($newsPage !== '' && $eventPage !== '' && $tagPage !== '', 'each category and tag with a published post has its page');
check(str_contains($newsPage, 'href="../../20261202-a002/"') && str_contains($newsPage, 'href="../../20261201-a001/"') && strpos($newsPage, '20261202-a002') < strpos($newsPage, '20261201-a001'), 'a category\'s page lists its posts and its children\'s, newest first');
check(!str_contains($newsPage, '20261203-a003') && !str_contains($newsPage, '20261204-a004'), 'never a draft, nor a post without it');
check(str_contains($eventPage, '20261201-a001') && !str_contains($eventPage, 'href="../../20261202-a002/"'), 'a child\'s page lists its own');
check(str_contains($tagPage, '20261201-a001') && str_contains($tagPage, '<title>タグ：Summer Fest – 合成のブログ</title>'), 'a tag\'s page');
check(str_contains($newsPage, '<meta property="og:title" content="カテゴリー：お知らせ">') && str_contains($tagPage, '<meta property="og:title" content="タグ：Summer Fest">'), 'og:title is the list\'s own title, without the blog\'s name (rendering.md §5.2)');
check(str_contains($newsPage, '<title>カテゴリー：お知らせ – 合成のブログ</title>') && str_contains($newsPage, '<h1 class="wge-heading">お知らせ</h1>') && str_contains($newsPage, '<p class="wge-text">祭のお知らせ</p>') && str_contains($newsPage, '<p class="wge-text wge-size-sm wge-tone-muted">カテゴリー</p>'), 'its band says what it is, its name and description');
check(str_contains($newsPage, 'href="../../style.css"') && str_contains($newsPage, "<p class=\"wge-post-crumb\"><a href=\"../../\"><span aria-hidden=\"true\">‹&nbsp;</span>合成のブログ</a></p>") && str_contains($newsPage, '<a class="wge-post-back" href="../../"><span aria-hidden="true">‹&nbsp;</span>記事の一覧へ</a>') && !str_contains($newsPage, '<a href="../../feed.xml"'), 'the way back to the contents, before and after; no feed link');
check(str_contains($newsPage, '<link rel="alternate" type="application/rss+xml" title="合成のブログ" href="../../feed.xml">'), 'its head says where the blog\'s feed is (blog.md §17)');
check(str_contains($newsPage, '<link rel="canonical" href="https://blog.example/' . $news['address'] . '">') && str_contains($newsPage, '<meta name="description" content="祭のお知らせ">'), 'its address and description in its head');
check(str_contains($newsPage, '<a href="../../' . $news['address'] . '" aria-current="page">お知らせ</a>') && str_contains($newsPage, '<a href="../../' . $event['address'] . '">イベント</a>'), 'the blog\'s categories under the list, its own marked');
$contents = (string) file_get_contents($blogDir . '/index.html');
check(str_contains($contents, "<nav class=\"wge-posts-categories\" aria-label=\"カテゴリー\">") && str_contains($contents, '<a href="' . $news['address'] . '">お知らせ</a>') && strpos($contents, 'wge-posts-categories') < strpos($contents, 'wge-posts-feed'), 'the contents page lists the categories with published posts, before the feed');
[, $listed] = $get('/api/terms');
$byName = array_column($listed['categories'], null, 'name');
check($byName['お知らせ']['posts'] === 2 && $byName['お知らせ']['published'] === 1 && $byName['イベント']['posts'] === 1 && $listed['tags'][0]['posts'] === 2 && $listed['tags'][0]['published'] === 1, 'the list counts each one\'s posts and those published: ' . json_encode($listed, JSON_UNESCAPED_UNICODE));
[, $pages] = $get('/api/pages');
$rows = array_column($pages['pages'], null, 'id');
check($rows['20261201-a001']['terms'] === ['categories' => [$event['id']], 'tags' => [$summer['id']]] && !array_key_exists('terms', $rows['20261204-a004']), 'a post\'s row has its terms when it has any');
[, $loaded] = $post('/api/pages/20261201-a001/load', ['initialSource' => '']);
check(($loaded['meta']['terms'] ?? null) === ['categories' => [$event['id']], 'tags' => [$summer['id']]], 'and its meta');

// The header goes into each page, its picture two folders up; the pages are in the ledger.
$post('/api/pages/part-header/publish', ['revision' => 0]);
$newsPage = (string) file_get_contents($blogDir . '/' . $news['address'] . 'index.html');
check(str_contains($newsPage, '<header class="wge-site-header">') && str_contains($newsPage, 'src="../../media/0123456789abcdef.png"'), 'the published header is in each page, its picture as seen from it');
$ledger = $db->query("SELECT path FROM site_files WHERE page = '' ORDER BY path")->fetchAll(PDO::FETCH_COLUMN);
check($ledger === [$event['address'] . 'index.html', $news['address'] . 'index.html', 'tag/summer-fest/index.html'] || $ledger === [$news['address'] . 'index.html', $event['address'] . 'index.html', 'tag/summer-fest/index.html'], 'they are in the ledger: ' . json_encode($ledger));

// Rebuilding writes the same bytes; a file as it would be written is left alone.
$snap = snapshot($blogDir);
$mtime = filemtime($blogDir . '/' . $news['address'] . 'index.html');
$api->rebuildSite();
check(snapshot($blogDir) === $snap, '--rebuild writes the same files, to the byte');
// A row in the ledger whose file is not there (a server that stopped a request between the two): written next time.
unlink($blogDir . '/tag/summer-fest/index.html');
$api->rebuildSite();
check(snapshot($blogDir) === $snap, 'a page whose file went missing is written again from its row');
// Pages written before the blog's name was in a post's title (rendering.md §5.2): each written again.
$retitled = asBefore($blogDir);
$api->rebuildSite();
check(in_array('20261201-a001/index.html', $retitled, true) && in_array('tag/summer-fest/index.html', $retitled, true) && snapshot($blogDir) === $snap, 'a blog alone: --rebuild writes the title of every page written before: ' . implode(' ', $retitled));

// A name changed: its page and the posts' links say it, at the same address.
[$status] = $post('/api/terms/' . $event['id'], ['name' => '催し <b>&"', 'description' => '']);
$one = (string) file_get_contents($blogDir . '/20261201-a001/index.html');
$eventPage = (string) file_get_contents($blogDir . '/' . $event['address'] . 'index.html');
check($status === 200 && str_contains($one, '>催し &lt;b&gt;&amp;&quot;</a>') && str_contains($eventPage, '<title>カテゴリー：催し &lt;b&gt;&amp;') && !str_contains($eventPage . $one, '<b>&'), 'a new name is in the post and its page, as text');
check(!str_contains($eventPage, '<meta name="description" content="">'), 'an emptied description is not written');
// Moved to the top: the parent's page no longer lists the child's post.
$post('/api/terms/' . $event['id'], ['name' => 'イベント', 'parent' => null]);
$newsPage = (string) file_get_contents($blogDir . '/' . $news['address'] . 'index.html');
check(!str_contains($newsPage, '20261201-a001') && str_contains($newsPage, '20261202-a002'), 'moved to the top, a child\'s posts leave its old parent\'s page');
// The last published post of a category taken back: its page goes, its folder too.
$versions = $get('/api/pages/20261202-a002/versions')[1]['versions'];
$post('/api/pages/20261202-a002/undo-publish', ['versionId' => $versions[0]['id'], 'unpublish' => true]);
check(!is_file($blogDir . '/' . $news['address'] . 'index.html') && !is_dir($blogDir . '/' . $news['address']) && is_file($blogDir . '/' . $event['address'] . 'index.html'), 'a category with no published post has no page, nor folder');
check(!str_contains((string) file_get_contents($blogDir . '/index.html'), '>お知らせ</a>'), 'nor is it in the contents page\'s list');
// A title changed: the pages list it so.
$post('/api/pages/20261201-a001/meta', ['title' => '合成の一つ目（改）', 'date' => '2026-12-01']);
check(str_contains((string) file_get_contents($blogDir . '/tag/summer-fest/index.html'), '合成の一つ目（改）'), 'a published post\'s new title is in its pages');
// Its terms changed while published: the post and the pages follow.
$post('/api/pages/20261201-a001/terms', ['categories' => [$news['id']], 'tags' => []]);
$one = (string) file_get_contents($blogDir . '/20261201-a001/index.html');
check(!str_contains($one, 'wge-post-tags') && str_contains($one, '>お知らせ</a>') && !is_file($blogDir . '/tag/summer-fest/index.html') && !is_file($blogDir . '/' . $event['address'] . 'index.html') && is_file($blogDir . '/' . $news['address'] . 'index.html'), 'a published post given other terms is written again, and so are the pages');
// Deleted: its posts lose it, its page goes, a category's children go to its parent.
$post('/api/pages/20261201-a001/terms', ['categories' => [$news['id']], 'tags' => [$summer['id']]]);
[, $child] = $post('/api/terms', ['kind' => 'category', 'name' => '子', 'parent' => $news['id']]);
[$status, $reply] = $post('/api/terms/' . $summer['id'] . '/delete');
$one = (string) file_get_contents($blogDir . '/20261201-a001/index.html');
check($status === 200 && $reply['posts'] === 2 && !str_contains($one, 'wge-post-tags') && !is_dir($blogDir . '/tag'), 'a tag deleted: off its posts (it said how many), its page and folder gone');
[$status, $reply] = $post('/api/terms/' . $news['id'] . '/delete');
$left = array_column($get('/api/terms')[1]['categories'], null, 'name');
check($status === 200 && $reply['posts'] === 3 && array_key_exists('parent', $left['子'] ?? []) && $left['子']['parent'] === null && !is_dir($blogDir . '/category/' . $news['slug']), 'a category deleted: off its three posts, its child goes to the top: ' . json_encode($reply));
check((int) $db->query('SELECT COUNT(*) FROM post_terms')->fetchColumn() === 0, 'and nothing has the deleted ones');
$post('/api/terms/' . $child['term']['id'] . '/delete');

// A file WGE did not write is never written over; the others are.
[, $foreignCat] = $post('/api/terms', ['kind' => 'category', 'name' => 'Old']);
[, $mine] = $post('/api/terms', ['kind' => 'tag', 'name' => 'Mine']);
mkdir($blogDir . '/category/old', 0775, true);
file_put_contents($blogDir . '/category/old/index.html', 'a page left from before');
$post('/api/pages/20261201-a001/terms', ['categories' => [$foreignCat['term']['id']], 'tags' => [$mine['term']['id']]]);
check(file_get_contents($blogDir . '/category/old/index.html') === 'a page left from before' && is_file($blogDir . '/tag/mine/index.html'), 'a page left from before is not written over; the others are');
$post('/api/pages/20261201-a001/terms', ['categories' => [], 'tags' => []]);
check(file_get_contents($blogDir . '/category/old/index.html') === 'a page left from before' && !is_file($blogDir . '/tag/mine/index.html'), 'nor taken away');

// No new post is at a kind's folder once there are any. One made before (an id any client may give)
// stays, its file beside the folders of the pages: neither takes the other's.
[$status, $reply] = $post('/api/pages/category/load', ['initialSource' => $body('x'), 'meta' => ['title' => 'x', 'date' => '2026-12-05']]);
check($status === 409 && $reply['reason'] === 'reserved-id', 'no new post is at category/');
[, , $tagPost] = $make($tmp . '/reserved');
$tagPost('/api/pages/tag/load', ['initialSource' => $body('x'), 'meta' => ['title' => 'x', 'date' => '2026-12-05']]);
[$status, $reply] = $tagPost('/api/terms', ['kind' => 'tag', 'name' => 'y']);
$tagPost('/api/pages/tag/terms', ['categories' => [], 'tags' => [$reply['term']['id'] ?? 0]]);
$tagPost('/api/pages/tag/publish', ['revision' => 0]);
check($status === 200 && is_file($tmp . '/reserved/tag/index.html') && str_contains((string) @file_get_contents($tmp . '/reserved/tag/y/index.html'), 'href="../../tag/"'), 'with a post at tag/, a tag is made, and both pages are there');
$v = $tagPost('/api/pages/tag/undo-publish', ['versionId' => 1, 'unpublish' => true]);
check(!is_file($tmp . '/reserved/tag/index.html') && !is_dir($tmp . '/reserved/tag'), 'the post taken back, both go, and the folder');

// A deleted post keeps its terms, but is in no count nor page.
$post('/api/pages/20261203-a003/terms', ['categories' => [$foreignCat['term']['id']], 'tags' => []]);
$post('/api/pages/20261203-a003/delete');
[$status, $reply] = $post('/api/pages/20261203-a003/terms', ['categories' => [], 'tags' => []]);
check($status === 404 && $reply['reason'] === 'deleted', 'a deleted post\'s are not changed');
check(($get('/api/terms')[1]['categories'][0]['posts'] ?? null) === 0, 'and it is not counted');
$post('/api/pages/20261203-a003/restore');
check(($post('/api/pages/20261203-a003/load', ['initialSource' => ''])[1]['meta']['terms'] ?? null) === ['categories' => [$foreignCat['term']['id']], 'tags' => []], 'restored, it has them again');

// ------------------------------------------------- part 5: a site's blog

$siteDir = $tmp . '/site';
[$sApi, $sDb, $sPost, $sGet] = $make($siteDir, true);
$sPost('/api/pages/part-header/load', ['initialSource' => "<Section>\n  <Nav aria-label=\"合成のメニュー\" current=\"auto\">\n    <NavLink href=\"/\">トップ</NavLink>\n    <NavLink href=\"/blog/\">ブログ</NavLink>\n  </Nav>\n</Section>\n"]);
$sPost('/api/pages/part-header/publish', ['revision' => 0]);
$sPost('/api/pages/top/load', ['initialSource' => "<Text>合成のトップ</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
$sPost('/api/pages/top/publish', ['revision' => 0]);
[, $c] = $sPost('/api/terms', ['kind' => 'category', 'name' => 'News']);
[, $t] = $sPost('/api/terms', ['kind' => 'tag', 'name' => '屋台']);
$page($sPost, '20261201-b001', '合成の祭の記事', '2026-12-01');
$sPost('/api/pages/20261201-b001/terms', ['categories' => [$c['term']['id']], 'tags' => [$t['term']['id']]]);
$sPost('/api/pages/20261201-b001/publish', ['revision' => 0]);
$sNews = (string) @file_get_contents($siteDir . '/blog/category/news/index.html');
$sTag = (string) @file_get_contents($siteDir . '/blog/tag/' . $t['term']['slug'] . '/index.html');
$sPostPage = (string) file_get_contents($siteDir . '/blog/20261201-b001/index.html');
check($sNews !== '' && $sTag !== '' && !is_dir($siteDir . '/category'), 'a site\'s blog writes them in blog/');
check(str_contains($sPostPage, 'href="../category/news/"') && str_contains($sPostPage, 'href="../tag/' . $t['term']['slug'] . '/"'), 'its post links to them');
check(str_contains($sNews, 'href="../../20261201-b001/"') && str_contains($sNews, 'href="../../style.css"') && str_contains($sNews, '<link rel="canonical" href="https://fest.example/blog/category/news/">'), 'its page: the post, the blog\'s style.css, its address under blog/');
check(str_contains($sNews, '<a class="wge-nav-link" href="../../../">トップ</a>') && str_contains($sNews, 'href="../../../blog/" aria-current="page"') && str_contains($sNews, 'href="../../../img/icon.png"'), 'the site\'s header from three folders down, the blog marked in its menu, the site\'s icon');
$sitemap = (string) file_get_contents($siteDir . '/sitemap.xml');
$locs = preg_match_all('#<loc>([^<]+)</loc>#', $sitemap, $m) ? $m[1] : [];
check($locs === ['https://fest.example/', 'https://fest.example/blog/', 'https://fest.example/blog/20261201-b001/', 'https://fest.example/blog/category/news/', 'https://fest.example/blog/tag/' . $t['term']['slug'] . '/'], 'the sitemap: the pages, the blog, its posts, then the categories and tags: ' . json_encode($locs));
// Each page and post says when it was published (its live version's time, site.md §4.1); the blog's lists, nothing.
$lastmods = preg_match_all('#<url><loc>([^<]+)</loc>(?:<lastmod>([^<]+)</lastmod>)?</url>#', $sitemap, $m) ? array_combine($m[1], $m[2]) : [];
$sPostAt = gmdate('Y-m-d\TH:i:s+00:00', intdiv((int) $sDb->query("SELECT v.at FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published WHERE p.id = '20261201-b001'")->fetchColumn(), 1000));
// (This site's clock starts at 1_764_000_000_000 ms: 2025-11-24T16:00:00 UTC, a second more at each reading.)
check(($lastmods['https://fest.example/blog/20261201-b001/'] ?? null) === $sPostAt && str_starts_with($sPostAt, '2025-11-24T16:') && preg_match('/^2025-11-24T16:\d\d:\d\d\+00:00$/D', $lastmods['https://fest.example/'] ?? '') === 1
    && ($lastmods['https://fest.example/blog/'] ?? null) === '' && ($lastmods['https://fest.example/blog/category/news/'] ?? null) === '', 'each page and post says when it was published, the blog\'s lists nothing: ' . $sitemap);
$sSnap = snapshot($siteDir);
$sApi->rebuildSite();
check(snapshot($siteDir) === $sSnap, '--rebuild writes the same files, to the byte');
$v = $sGet('/api/pages/20261201-b001/versions')[1]['versions'];
$sPost('/api/pages/20261201-b001/undo-publish', ['versionId' => $v[0]['id'], 'unpublish' => true]);
check(!is_dir($siteDir . '/blog/category') && !is_dir($siteDir . '/blog/tag') && !str_contains((string) file_get_contents($siteDir . '/sitemap.xml'), 'category'), 'taken back: the pages go, and leave the sitemap');
check($sDb->query("SELECT COUNT(*) FROM site_files WHERE path LIKE 'blog/%'")->fetchColumn() === 0, 'and the ledger');

// ------------------------------------------------- part 6: published at a set time

$schedDir = $tmp . '/scheduled';
$sdb = TestDb::open('sqlite::memory:');
$sclock = 1_764_633_600_000; // 2025-12-02T00:00:00Z
$snow = static function () use (&$sclock): int {
    return $sclock;
};
mkdir($schedDir);
$schedApi = new Api($sdb, $schedDir, $format, $renderer, $snow, siteUrl: 'https://blog.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://blog.example/'), schedules: new Schedules($sdb));
$sp = static fn (string $path, array $b = []): array => $schedApi->handle('POST', $path, json_encode($b, JSON_UNESCAPED_UNICODE), $json);
[, $sc] = $sp('/api/terms', ['kind' => 'category', 'name' => 'Later']);
$sp('/api/pages/20251202-c001/load', ['initialSource' => $body('予約'), 'meta' => ['title' => '合成の予約', 'date' => '2025-12-02']]);
$sp('/api/pages/20251202-c001/terms', ['categories' => [$sc['term']['id']], 'tags' => []]);
[$status] = $sp('/api/pages/20251202-c001/schedule', ['revision' => 0, 'at' => '2025-12-02T10:00']);
check($status === 200 && !is_dir($schedDir . '/category'), 'scheduled: nothing yet');
$sclock += 3 * 3_600_000;
$done = $schedApi->publishDue(5);
$later = (string) @file_get_contents($schedDir . '/category/later/index.html');
check(($done[0]['ok'] ?? false) === true && str_contains($later, '20251202-c001') && str_contains((string) file_get_contents($schedDir . '/20251202-c001/index.html'), 'href="../category/later/"'), 'published at its time (cron): its post links to its category, whose page lists it');
$snap = snapshot($schedDir);
$schedApi->rebuildSite();
check(snapshot($schedDir) === $snap, 'as a publish or --rebuild writes it');

// ------------------------------------------------- part 7: a backup put back

// A backup is a copy of SQLite's file, or on MySQL its tables' rows (mysql.md §4.2).
{
    $data = $tmp . '/backup-data';
    $bsite = $tmp . '/backup-site';
    mkdir($data);
    mkdir($bsite);
    $bdb = TestDb::open('sqlite:' . $data . '/wge.sqlite');
    $bclock = 1_764_633_600_000;
    $bnow = static function () use (&$bclock): int {
        return $bclock += 1000;
    };
    $backups = new Backups($bdb, $data, $bsite, now: $bnow, deny: Htaccess::denyAll());
    $bApi = new Api($bdb, $bsite, $format, $renderer, $bnow, siteUrl: 'https://blog.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://blog.example/'), backups: $backups);
    $bp = static fn (string $path, array $b = []): array => $bApi->handle('POST', $path, json_encode($b, JSON_UNESCAPED_UNICODE), $json);
    $bp('/api/pages/20261201-d001/load', ['initialSource' => $body('復元'), 'meta' => ['title' => '合成の復元', 'date' => '2026-12-01']]);
    $bp('/api/pages/20261201-d001/publish', ['revision' => 0]);
    [, $taken] = $bp('/api/backups');
    $plainFiles = snapshot($bsite);
    [, $bc] = $bp('/api/terms', ['kind' => 'category', 'name' => 'Back']);
    $bp('/api/pages/20261201-d001/terms', ['categories' => [$bc['term']['id']], 'tags' => []]);
    check(is_file($bsite . '/category/back/index.html'), 'before the restore, its page is there');
    $withTerms = snapshot($bsite);
    [, $second] = $bp('/api/backups');
    $bclock += 86_400_000;
    [$status, $reply] = $bp('/api/backups/' . $taken['backup']['id'] . '/restore');
    check($status === 200 && !is_dir($bsite . '/category') && snapshot($bsite) === $plainFiles, 'put back to before there were any: the page goes, and the site is as it was then: ' . json_encode($reply));
    check((int) $bdb->query('SELECT COUNT(*) FROM terms')->fetchColumn() === 0 && $bdb->query("SELECT COUNT(*) FROM site_files WHERE path LIKE 'category/%'")->fetchColumn() === 0, 'its rows are gone (the tables are put back), and so is its line in the ledger');
    [$status] = $bp('/api/backups/' . $second['backup']['id'] . '/restore');
    check($status === 200 && snapshot($bsite) === $withTerms, 'put back to after: the category, its post\'s link and its page are back');
    $bApi = $bdb = $backups = null;
}

// ------------------------------------------------- part 8: on its own, who may do what (Standalone)

$rows = [['GET', '/api/terms', 'edit', null], ['POST', '/api/terms', 'publish', null], ['POST', '/api/terms/12', 'publish', null], ['POST', '/api/terms/12/delete', 'publish', null], ['POST', '/api/pages/20261201-a001/terms', 'edit', 'publish']];
foreach ($rows as [$method, $path, $need, $live]) {
    $route = Standalone::routeOf($method, $path);
    check($route !== null && $route[2] === $need && ($route[3] ?? null) === $live, "{$method} {$path} needs {$need}" . ($live ? ", {$live} when published" : ''));
}
check(Standalone::routeOf('GET', '/api/terms/12') === null && Standalone::routeOf('POST', '/api/terms/12/rename') === null, 'other ways are not in the table');
$adb = TestDb::open('sqlite::memory:');
$aclock = 1_000_000_000_000;
$anow = static function () use (&$aclock): int {
    return $aclock += 1000;
};
$accounts = new Accounts($adb, $anow, hashOptions: ['cost' => 4]);
$accounts->addUser('editor', 'editor', 'editor-password-1');
$accounts->addUser('writer', 'writer', 'writer-password-1');
$alone = $tmp . '/alone';
mkdir($alone);
$aApi = new Api($adb, $alone, $format, $renderer, $anow, hosts: ['127.0.0.1:8901'], siteUrl: 'https://blog.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://blog.example/'));
$sa = new Standalone($accounts, $aApi, $adb, $packages, $alone, ['http://127.0.0.1:8901'], null, $anow, copySamples: false);
$jar = [];
$req = static function (string $method, string $target, ?array $b, string $as) use ($sa, &$jar, $json): array {
    $h = ['host' => '127.0.0.1:8901'] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8901', 'sec-fetch-site' => 'same-origin'] : []) + (isset($jar[$as]) ? ['cookie' => 'wge-session=' . $jar[$as]] : []);
    [$status, $headers, $out] = $sa->handle($method, $target, $b === null ? '' : json_encode($b, JSON_UNESCAPED_UNICODE), $h);
    if (preg_match('/^wge-session=([^;]+)/', $headers['Set-Cookie'] ?? '', $m) === 1) {
        $jar[$as] = $m[1];
    }
    return [$status, json_decode($out, true)];
};
$req('POST', '/api/login', ['name' => 'editor', 'password' => 'editor-password-1'], 'editor');
$req('POST', '/api/login', ['name' => 'writer', 'password' => 'writer-password-1'], 'writer');
[$status, $reply] = $req('POST', '/api/terms', ['kind' => 'tag', 'name' => '書き手のタグ'], 'writer');
check($status === 403 && $reply['need'] === 'publish' && str_contains($reply['message'], '編集者か管理者'), 'a writer makes none (403, and says who may)');
[$status, $reply] = $req('POST', '/api/terms', ['kind' => 'tag', 'name' => '編集者のタグ'], 'editor');
$aTag = $reply['term']['id'] ?? 0;
check($status === 200, 'an editor makes one');
[$status, $reply] = $req('GET', '/api/terms', null, 'writer');
check($status === 200 && count($reply['tags']) === 1, 'a writer sees them');
[$status] = $req('POST', '/api/pages/20261201-e001/load', ['initialSource' => $body('書き手'), 'meta' => ['title' => '合成の書き手', 'date' => '2026-12-01']], 'writer');
[$status, $reply] = $req('POST', '/api/pages/20261201-e001/terms', ['categories' => [], 'tags' => [$aTag]], 'writer');
check($status === 200, 'a writer gives a draft post one');
$req('POST', '/api/pages/20261201-e001/publish', ['revision' => 0], 'editor');
[$status, $reply] = $req('POST', '/api/pages/20261201-e001/terms', ['categories' => [], 'tags' => []], 'writer');
check($status === 403 && $reply['need'] === 'publish', 'but not a published post\'s (it would change the site)');
[$status] = $req('POST', '/api/pages/20261201-e001/terms', ['categories' => [], 'tags' => []], 'editor');
[$status2] = $req('POST', '/api/terms/' . $aTag . '/delete', [], 'writer');
check($status === 200 && $status2 === 403, 'an editor may; a writer deletes none');
check(Standalone::routeOf('GET', '/api/terms') !== null && str_contains((string) file_get_contents(__DIR__ . '/Standalone.php'), "#^/api/terms\$#D"), 'the table names the way Api reads by its pattern');

// ------------------------------------------------- part 9: many at once, for a WordPress import

[$iApi, $idb] = $make($tmp . '/import');
$tax = $iApi->taxonomy();
check($tax instanceof Taxonomy && !$tax->exists(), 'an import is given the functions, the tables not made yet');
$wxrCats = [
    ['name' => 'イベント', 'slug' => '%e3%82%a4%e3%83%99%e3%83%b3%e3%83%88', 'parent' => 'news'],
    ['name' => 'News', 'slug' => 'news', 'description' => "お知らせの\r\n一覧\t" . str_repeat('説', 400)],
    ['name' => '', 'slug' => 'empty'],
    ['name' => 'Loop A', 'slug' => 'loop-a', 'parent' => 'loop-b'],
    ['name' => 'Loop B', 'slug' => 'loop-b', 'parent' => 'loop-a'],
    ['name' => 'Orphan', 'slug' => 'orphan', 'parent' => 'gone'],
];
$wxrTags = [['name' => '夏', 'slug' => '%e5%a4%8f'], ['name' => 'Food', 'slug' => 'food'], ['name' => 'food', 'slug' => 'food']];
$map = $tax->import($wxrCats, $wxrTags);
$cats = array_column($tax->all('category'), null, 'slug');
check($map['categories']['news']['slug'] === 'news' && $map['categories']['news']['created'] === true && isset($cats['news']) && $cats['news']['description'] === 'お知らせの 一覧 ' . str_repeat('説', 291), 'a category is made with its slug, and its description of many lines made one line of 300 characters: ' . json_encode(mb_substr($cats['news']['description'] ?? '', 0, 12), JSON_UNESCAPED_UNICODE));
$eventSlug = Taxonomy::slugFor('', 'イベント');
check(($map['categories']['%e3%82%a4%e3%83%99%e3%83%b3%e3%83%88']['slug'] ?? null) === $eventSlug && $cats[$eventSlug]['parent'] === $cats['news']['id'], 'a child given before its parent is made under it; its Japanese slug is the hash of its name, keyed by the slug given');
check($map['skipped'] === [['kind' => 'category', 'key' => 'empty', 'reason' => 'invalid-name']], 'one without a name is left out and said: ' . json_encode($map['skipped']));
check($cats['orphan']['parent'] === null && ($cats['loop-a']['parent'] === null) !== ($cats['loop-b']['parent'] === null), 'a parent not given puts it at the top; a loop is broken once');
check(count($map['tags']) === 2 && $map['tags']['food']['id'] === $map['tags']['%e5%a4%8f']['id'] + 1 && $map['tags']['%e5%a4%8f']['slug'] === Taxonomy::slugFor('', '夏'), 'tags: the same slug twice is one tag');
$again = $tax->import($wxrCats, $wxrTags);
check(count($tax->all('category')) === 5 && count($tax->all('tag')) === 2 && array_column($again['categories'], 'id') === array_column($map['categories'], 'id') && array_column($again['categories'], 'created') === array_fill(0, 5, false), 'run again, it finds the same ones and makes none');
$page(static fn (string $p, array $b = []): array => $iApi->handle('POST', $p, json_encode($b, JSON_UNESCAPED_UNICODE), $json), '20251001-f001', '取り込んだ記事', '2025-10-01');
$iApi->handle('POST', '/api/pages/20251001-f001/publish', json_encode(['revision' => 0]), $json);
$assigned = $tax->assign('20251001-f001', [$map['categories']['%e3%82%a4%e3%83%99%e3%83%b3%e3%83%88']['id']], [$map['tags']['food']['id']]);
check($assigned['ok'] && !is_dir($tmp . '/import/category'), 'assign() gives a post its terms and writes nothing');
$iApi->rebuildSite();
check(is_file($tmp . '/import/category/news/index.html') && is_file($tmp . '/import/category/' . $eventSlug . '/index.html') && is_file($tmp . '/import/tag/food/index.html') && str_contains((string) file_get_contents($tmp . '/import/20251001-f001/index.html'), 'href="../tag/food/"'), 'then rebuildSite() writes the post and the pages once');
$bad = $tax->assign('20251001-f001', [$map['tags']['food']['id']], []);
check(!$bad['ok'] && $bad['reason'] === 'invalid-terms', 'assign() checks as the way in does');
// Inside the import's own transaction: a part of it (a refusal undoes its own part only), and gone
// with it when the import rolls back.
$idb->exec('BEGIN');
$inside = $tax->import([], [['name' => '中', 'slug' => 'inside']]);
$taken = $tax->create('tag', 'Food');
$assignedInside = $tax->assign('20251001-f001', [], [$inside['tags']['inside']['id']]);
$idb->exec('COMMIT');
check($inside['tags']['inside']['created'] && $taken['reason'] === 'name-taken' && $assignedInside['ok'] && $tax->termsOf('20251001-f001')['tags'] === [$inside['tags']['inside']['id']], 'inside a transaction of the caller\'s, they are a part of it');
$idb->exec('BEGIN');
$tax->import([], [['name' => '消える', 'slug' => 'gone']]);
$idb->exec('ROLLBACK');
check(!in_array('gone', array_column($tax->all('tag'), 'slug'), true), 'and go with it when it is rolled back');

// ------------------------------------------------- part 10: the tables carry no foreign keys (a switch of editions deletes posts' rows)

$sql = implode("\n", $idb->query("SELECT sql FROM sqlite_master WHERE name IN ('terms', 'post_terms')")->fetchAll(PDO::FETCH_COLUMN));
check(!str_contains(strtoupper($sql), 'REFERENCES') && str_contains($sql, 'UNIQUE (kind, slug)'), 'no foreign keys; one slug for each kind');
$idb->exec('PRAGMA foreign_keys = ON');
// In the order EditionSwitch::deleteRows takes them (its own tables first, pages last).
foreach (['page_meta' => 'id', 'versions' => 'page', 'pages' => 'id'] as $table => $key) {
    $idb->exec("DELETE FROM {$table} WHERE {$key} = '20251001-f001'");
}
check((int) $idb->query("SELECT COUNT(*) FROM pages WHERE id = '20251001-f001'")->fetchColumn() === 0, 'a post\'s row is deleted with its terms on it (as a switch deletes it)');
check(in_array('terms', Backups::RESTORED, true) && in_array('post_terms', Backups::RESTORED, true), 'a restore puts both back');

// ------------------------------------------------- part 11: the lists in pages (blog.md §14)

$items = static fn (string $html): int => substr_count($html, '<li class="wge-posts-item">');
// A blog alone: 21 posts, newest first 21 … 1; 11 of them (1 … 11) in a category, 3 (1 … 3) with a tag; the 5th with a picture.
$pgDir = $tmp . '/paged';
[$pgApi, $pgDb, $pgPost, $pgGet] = $make($pgDir);
[, $pgCat] = $pgPost('/api/terms', ['kind' => 'category', 'name' => 'Many']);
[, $pgTag] = $pgPost('/api/terms', ['kind' => 'tag', 'name' => 'Few']);
$pgId = static fn (int $i): string => sprintf('202611%02d-p%03d', $i, $i);
for ($i = 1; $i <= 21; $i++) {
    $source = $i === 5 ? "<Section>\n  <Heading level=\"1\">絵のある記事</Heading>\n  <Image src=\"../media/0123456789abcdef.png\" alt=\"\" />\n</Section>\n" : $body("合成の記事 {$i}");
    $pgPost('/api/pages/' . $pgId($i) . '/load', ['initialSource' => $source, 'meta' => ['title' => "合成の記事 {$i}", 'date' => sprintf('2026-11-%02d', $i)]]);
    $pgPost('/api/pages/' . $pgId($i) . '/terms', ['categories' => $i <= 11 ? [$pgCat['term']['id']] : [], 'tags' => $i <= 3 ? [$pgTag['term']['id']] : []]);
    $pgPost('/api/pages/' . $pgId($i) . '/publish', ['revision' => 0]);
}
$pgRead = static fn (string $path): string => (string) @file_get_contents($pgDir . '/' . $path);
[$p1, $p2, $p3] = [$pgRead('index.html'), $pgRead('page/2/index.html'), $pgRead('page/3/index.html')];
check($items($p1) === 10 && $items($p2) === 10 && $items($p3) === 1 && !is_dir($pgDir . '/page/4') && !is_dir($pgDir . '/page/1'), '21 posts: 10, 10 and 1, on three pages');
check(str_contains($p1, 'href="' . $pgId(21) . '/"') && str_contains($p1, 'href="' . $pgId(12) . '/"') && !str_contains($p1, $pgId(11)) && str_contains($p2, 'href="../../' . $pgId(11) . '/"') && str_contains($p2, 'href="../../' . $pgId(2) . '/"') && str_contains($p3, 'href="../../' . $pgId(1) . '/"'), 'newest first, each on its page, linked from there');
check(str_contains($p1, "  </ol>\n  <nav class=\"wge-post-pager wge-posts-pager\" aria-label=\"記事の一覧のページ\">\n    <a class=\"wge-post-pager-link wge-post-older\" href=\"page/2/\" rel=\"next\"><span class=\"wge-post-pager-label\"><span aria-hidden=\"true\">‹&nbsp;</span>古い記事</span><span class=\"wge-post-pager-title\">2 / 3 ページ</span></a>\n  </nav>\n") && !str_contains($p1, 'wge-post-newer'), 'the first: under its posts, the way to the second (older), none to newer ones');
check(str_contains($p2, 'href="../../page/3/" rel="next"') && str_contains($p2, '<a class="wge-post-pager-link wge-post-newer" href="../../" rel="prev"><span class="wge-post-pager-label">新しい記事<span aria-hidden="true">&nbsp;›</span></span><span class="wge-post-pager-title">1 / 3 ページ</span></a>'), 'the second: older to the third, newer to the first');
check(str_contains($p3, 'href="../../page/2/" rel="prev"') && !str_contains($p3, 'wge-post-older'), 'the last: to the newer only');
check(str_contains($p2, '<title>合成のブログ（2 ページ目）</title>') && str_contains($p2, 'href="../../style.css"') && str_contains($p2, '<link rel="canonical" href="https://blog.example/page/2/">') && str_contains($p2, '<a href="../../feed.xml">') && str_contains($p2, '<a href="../../"><span aria-hidden="true">‹&nbsp;</span>合成のブログ</a>') && str_contains($p2, '<h1 class="wge-heading">合成のブログ</h1>'),
    'the second: its title says which page, the blog\'s style.css, its own address, the feed and the way back, the blog\'s heading: ' . $p2);
check(str_contains($p2, '<link rel="alternate" type="application/rss+xml" title="合成のブログ" href="../../feed.xml">'), 'the second page\'s head says where the feed is (blog.md §17)');
check(str_contains($p2, 'src="../../media/0123456789abcdef.png"') && str_contains($p1, '<a href="feed.xml">'), 'a post\'s picture from two folders down; the first page as before');
[$c1, $c2, $few] = [$pgRead('category/many/index.html'), $pgRead('category/many/page/2/index.html'), $pgRead('tag/few/index.html')];
check($items($c1) === 10 && $items($c2) === 1 && str_contains($c1, 'href="page/2/" rel="next"') && str_contains($c2, 'href="../../" rel="prev"') && str_contains($c1, '<title>カテゴリー：Many – 合成のブログ</title>'), 'a category of 11: two pages, the way between them, the first titled as before');
check(str_contains($c2, 'href="../../../../' . $pgId(1) . '/"') && str_contains($c2, 'href="../../../../style.css"') && str_contains($c2, '<title>カテゴリー：Many（2 ページ目） – 合成のブログ</title>') && str_contains($c2, '<link rel="canonical" href="https://blog.example/category/many/page/2/">')
    && str_contains($c2, '<a href="../../../../"><span aria-hidden="true">‹&nbsp;</span>合成のブログ</a>') && str_contains($c2, 'href="../../../../category/many/" aria-current="page"') && str_contains($c2, '<span aria-hidden="true">‹&nbsp;</span>記事の一覧へ'), 'its second: from four folders down, its title and address, the way back, the category marked: ' . $c2);
check($items($few) === 3 && !str_contains($few, 'wge-posts-pager') && !is_dir($pgDir . '/tag/few/page'), 'a tag of 3: one page, as before');
$pgLedger = static fn (): array => array_values(array_filter($pgDb->query("SELECT path FROM site_files WHERE page = '' ORDER BY path")->fetchAll(PDO::FETCH_COLUMN), static fn (string $p): bool => preg_match('#^(category|tag|page)/#', $p) === 1));
check($pgLedger() === ['category/many/index.html', 'category/many/page/2/index.html', 'page/2/index.html', 'page/3/index.html', 'tag/few/index.html'], 'each in the ledger, as no page\'s: ' . json_encode($pgLedger()));
// Written again as they are; the @blog unit writes one that went (Rewrites, --rebuild).
$pgSnap = snapshot($pgDir);
$pgApi->rebuildSite();
check(snapshot($pgDir) === $pgSnap, '--rebuild writes the same files, to the byte');
unlink($pgDir . '/page/2/index.html');
$pgApi->rebuildUnit('@blog');
check($pgRead('page/2/index.html') === $p2, 'the blog\'s unit writes the second page again');
// Fewer posts: the pages no longer needed go, from the disk and the ledger, with their folders.
$pgTakeBack = static function (int $i) use ($pgPost, $pgGet, $pgId): void {
    $v = $pgGet('/api/pages/' . $pgId($i) . '/versions')[1]['versions'];
    $pgPost('/api/pages/' . $pgId($i) . '/undo-publish', ['versionId' => $v[0]['id'], 'unpublish' => true]);
};
for ($i = 21; $i >= 12; $i--) {
    $pgTakeBack($i);
}
check($items($pgRead('index.html')) === 10 && $items($pgRead('page/2/index.html')) === 1 && !is_dir($pgDir . '/page/3') && !in_array('page/3/index.html', $pgLedger(), true), '11 posts: two pages, the third gone from the disk and the ledger');
$pgTakeBack(11);
check($items($pgRead('index.html')) === 10 && !str_contains($pgRead('index.html'), 'wge-posts-pager') && !is_dir($pgDir . '/page') && !is_dir($pgDir . '/category/many/page')
    && $pgLedger() === ['category/many/index.html', 'tag/few/index.html'], '10 posts: one page, as before; the category\'s second gone too: ' . json_encode($pgLedger()));
// Ten and eleven: one page, two.
$pgPost('/api/pages/' . $pgId(11) . '/publish', ['revision' => 0]);
check(is_file($pgDir . '/page/2/index.html') && $items($pgRead('page/2/index.html')) === 1 && is_file($pgDir . '/category/many/page/2/index.html'), 'published again, 11: the second pages are back');
// A post whose id is the folder's: its own page beside the list's pages, neither taking the other's.
$pgPost('/api/pages/page/load', ['initialSource' => $body('ページという記事'), 'meta' => ['title' => 'ページという記事', 'date' => '2026-10-01']]);
$pgPost('/api/pages/page/publish', ['revision' => 0]);
check(is_file($pgDir . '/page/index.html') && is_file($pgDir . '/page/2/index.html') && str_contains($pgRead('page/2/index.html'), 'href="../../page/"'), 'a post at page/ and the list\'s second page at page/2/');
// An edition's blog has no categories nor tags: its list stays on one page, as before.
$edPaged = new Api($edPagedDb = TestDb::open('sqlite::memory:'), $tmp . '/edition-paged', $format, $renderer, blog: new Blog('合成のブログ', $format, $renderer), site: new Site('合成の祭', $schema), edition: ['id' => 'y2026', 'label' => '2026', 'state' => 'live']);
for ($i = 1; $i <= 11; $i++) {
    $edPaged->handle('POST', '/api/pages/' . $pgId($i) . '/load', json_encode(['initialSource' => $body("合成の記事 {$i}"), 'meta' => ['title' => "合成の記事 {$i}", 'date' => sprintf('2026-11-%02d', $i)]]), $json);
    $edPaged->handle('POST', '/api/pages/' . $pgId($i) . '/publish', json_encode(['revision' => 0]), $json);
}
check($items((string) @file_get_contents($tmp . '/edition-paged/blog/index.html')) === 11 && !is_dir($tmp . '/edition-paged/blog/page'), 'an edition\'s blog of 11: one page, as before');

// A site's blog in its list's layout (PostList): the same pages, its header from where each is.
$psDir = $tmp . '/paged-site';
[$psApi, $psDb, $psPost] = $make($psDir, true);
$psPost('/api/pages/part-header/load', ['initialSource' => "<Section>\n  <Nav aria-label=\"合成のメニュー\" current=\"auto\">\n    <NavLink href=\"/\">トップ</NavLink>\n    <NavLink href=\"/blog/\">ブログ</NavLink>\n  </Nav>\n</Section>\n"]);
$psPost('/api/pages/part-header/publish', ['revision' => 0]);
$psPost('/api/pages/top/load', ['initialSource' => "<Text>合成のトップ</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
$psPost('/api/pages/top/publish', ['revision' => 0]);
[, $psCat] = $psPost('/api/terms', ['kind' => 'category', 'name' => 'Many']);
for ($i = 1; $i <= 11; $i++) {
    $page($psPost, $pgId($i), "合成の記事 {$i}", sprintf('2026-11-%02d', $i));
    $psPost('/api/pages/' . $pgId($i) . '/terms', ['categories' => [$psCat['term']['id']], 'tags' => []]);
    $psPost('/api/pages/' . $pgId($i) . '/publish', ['revision' => 0]);
}
$psRead = static fn (string $path): string => (string) @file_get_contents($psDir . '/' . $path);
$s2 = $psRead('blog/page/2/index.html');
check($items($psRead('blog/index.html')) === 10 && $items($s2) === 1 && str_contains($s2, 'href="../../' . $pgId(1) . '/"') && str_contains($s2, '<link rel="canonical" href="https://fest.example/blog/page/2/">')
    && str_contains($s2, '<a class="wge-nav-link" href="../../../">トップ</a>') && str_contains($s2, 'href="../../../blog/" aria-current="page"') && str_contains($s2, 'href="../../../img/icon.png"'), 'a site\'s blog: its second page in blog/page/2/, the site\'s header from three folders down: ' . $s2);
$sc2 = $psRead('blog/category/many/page/2/index.html');
check($items($sc2) === 1 && str_contains($sc2, '<a class="wge-nav-link" href="../../../../../">トップ</a>') && str_contains($sc2, 'href="../../../../../blog/" aria-current="page"') && str_contains($sc2, 'href="../../../../' . $pgId(1) . '/"'), 'its category\'s second from five folders down: ' . $sc2);
$psMap = $psRead('sitemap.xml');
check(str_contains($psMap, '<loc>https://fest.example/blog/category/many/</loc>') && !str_contains($psMap, 'page/2'), 'the sitemap has the lists\' first pages only: ' . $psMap);
// The site's name after each list's own title (rendering.md §5.2), og:title the list's own title.
$psTitles = static fn (string $path): array => [preg_match('#<title>([^<]*)</title>#', $psRead($path), $m) === 1 ? $m[1] : null, preg_match('#<meta property="og:title" content="([^"]*)">#', $psRead($path), $m) === 1 ? $m[1] : null];
$psLists = ['index.html', 'blog/index.html', 'blog/page/2/index.html', 'blog/category/many/index.html', 'blog/category/many/page/2/index.html'];
$psFramed = array_map($psTitles, $psLists);
check($psFramed === [['合成の祭', 'トップ'], ['合成のブログ – 合成の祭', '合成のブログ'], ['合成のブログ（2 ページ目） – 合成の祭', '合成のブログ（2 ページ目）'], ['カテゴリー：Many – 合成の祭', 'カテゴリー：Many'], ['カテゴリー：Many（2 ページ目） – 合成の祭', 'カテゴリー：Many（2 ページ目）']],
    'a site\'s blog: its top page the site\'s name alone, each list its own title and the site\'s name: ' . json_encode($psFramed, JSON_UNESCAPED_UNICODE));
$psPost('/api/pages/part-posts/load', ['initialSource' => "<Stack>\n  <ListTitle />\n  <PostList />\n</Stack>\n"]);
$psPost('/api/pages/part-posts/publish', ['revision' => 0]);
[$l1, $l2, $lc2] = [$psRead('blog/index.html'), $psRead('blog/page/2/index.html'), $psRead('blog/category/many/page/2/index.html')];
check(array_map($psTitles, $psLists) === $psFramed, 'in the list\'s layout: the same titles and og:title');
check(str_contains($l1, '<ol class="wge-posts-list">') && $items($l1) === 10 && str_contains($l1, 'href="page/2/" rel="next"') && $items($l2) === 1 && str_contains($l2, 'href="../../" rel="prev"') && str_contains($l2, 'href="../../' . $pgId(1) . '/"') && str_contains($l2, '<title>合成のブログ（2 ページ目） – 合成の祭</title>'),
    'in the list\'s layout (PostList): the same pages and the way between them: ' . $l2);
check($items($lc2) === 1 && str_contains($lc2, '<title>カテゴリー：Many（2 ページ目） – 合成の祭</title>') && str_contains($lc2, 'href="../../" rel="prev"') && str_contains($lc2, '<a class="wge-nav-link" href="../../../../../">トップ</a>'), 'and a category\'s second: ' . $lc2);
$psSnap = snapshot($psDir);
$psApi->rebuildSite();
check(snapshot($psDir) === $psSnap, 'a site\'s: --rebuild writes the same files, to the byte');
$psRetitled = asBefore($psDir);
$psApi->rebuildSite();
check(in_array('index.html', $psRetitled, true) && in_array('blog/category/many/page/2/index.html', $psRetitled, true) && snapshot($psDir) === $psSnap, 'a site\'s blog in its layout: --rebuild writes the title of every page written before: ' . implode(' ', $psRetitled));

removeTree($tmp);
if ($failures !== []) {
    fwrite(STDERR, "FAILED:\n  - " . implode("\n  - ", $failures) . "\n");
}
echo 'php ' . PHP_VERSION . " (taxonomy): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
