<?php
// Tests for a block theme's header and footer made the site's drafts (WpThemeParts.php and
// WpContent::part, docs/design/theme-import.md §11): a pattern's PHP read and never run, the parts
// converted (the site's name, a menu of its pages, a group's row, the section's background, the
// theme's other parts and patterns put in) with what was not said, nothing written by the check, the
// drafts written all or none (never published, a draft someone wrote in replaced only when the admin
// said so and kept in its history), the limits, the kinds of site, and the way in of the site on its
// own. The theme's files are synthetic, written by hand (fixtures/wp-theme-parts/); none is a real one.
// Usage: php packages/server/test-theme-parts.php

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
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
require __DIR__ . '/Wxr.php';
// Its data in SQLite, or in MySQL where WGE_TEST_MYSQL names a server (CI's mysql jobs).
require __DIR__ . '/test-db-open.php';
require __DIR__ . '/WpContent.php';
require __DIR__ . '/PhpSerialized.php';
require __DIR__ . '/WpData.php';
require __DIR__ . '/WpImport.php';
require __DIR__ . '/WpThemeParts.php';
require __DIR__ . '/Media.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Media;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\Words;
use WebGenEngine\Server\WpContent;
use WebGenEngine\Server\WpThemeParts;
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
            is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

/** The kinds of a part's notes, in order, each once. @return list<string> */
function kindsOf(array $part): array
{
    return array_values(array_unique(array_column($part['notes'] ?? [], 'kind')));
}

/** A part of a report by its area. */
function partOf(array $report, string $area): array
{
    foreach ($report['parts'] ?? [] as $p) {
        if ($p['area'] === $area) {
            return $p;
        }
    }
    return [];
}

// A fatal error stops the run: what failed until then is still said.
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error !== null && $error['type'] === E_ERROR) {
        foreach ($GLOBALS['failures'] as $f) {
            echo "FAIL {$f}\n";
        }
        echo 'php ' . PHP_VERSION . " (theme parts): stopped by a fatal error after {$GLOBALS['passed']} passed, " . count($GLOBALS['failures']) . " failed\n";
    }
});

$packages = dirname(__DIR__);
$fixtures = __DIR__ . '/fixtures/wp-theme-parts';
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-theme-parts-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
// Noon of 2026-12-11, Tokyo.
$clock = 1_796_958_000_000;
$now = static function () use (&$clock): int {
    return $clock;
};

$file = static fn (string $name): array => ['name' => $name, 'text' => (string) file_get_contents($fixtures . '/' . $name)];
$text = static fn (string $name, string $text): array => ['name' => $name, 'text' => $text];
$send = static fn (array $files, bool $dryRun, array $more = []): string => json_encode(['files' => $files, 'dryRun' => $dryRun] + $more, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

/**
 * A café's site of pages with a blog (site.md §9): its top page, about/index.html, menu.html and
 * contact.html, and the converter of its theme's parts. [db, api, site folder, the converter].
 */
$cafe = static function (string $name, array $o = []) use ($tmp, $format, $renderer, $schema, $now, $json): array {
    $db = TestDb::open('sqlite::memory:');
    $dir = $tmp . '/' . $name;
    $api = new Api($db, $dir, $format, $renderer, $now, siteUrl: 'https://new.example.com/', blog: ($o['blog'] ?? true) ? new Blog('合成のブログ', $format, $renderer, 'https://new.example.com/blog/') : null, site: ($o['site'] ?? true) ? new Site($o['siteName'] ?? '合成の喫茶店', $schema, $o['langs'] ?? null) : null, edition: $o['edition'] ?? null, hosts: $o['hosts'] ?? null);
    foreach ($o['pages'] ?? [['top', 'index.html', 'トップ'], ['about-index', 'about/index.html', '店について'], ['menu', 'menu.html', 'メニュー表'], ['contact', 'contact.html', 'お問い合わせ']] as [$id, $path, $title]) {
        $api->handle('POST', "/api/pages/{$id}/load", json_encode(['initialSource' => "<Text>本文</Text>\n", 'meta' => ['title' => $title, 'path' => $path]], JSON_UNESCAPED_UNICODE), ['host' => '127.0.0.1:8770'] + $json);
    }
    return [$db, $api, $dir, new WpThemeParts($db, $api, $format, $now)];
};
/** A POST to the converter: [status, answer]. */
$post = static fn (WpThemeParts $tp, string $body): array => $tp->handle('POST', $body, []);
/** A part's row as it is kept. */
$row = static function (PDO $db, string $id): ?array {
    $q = $db->prepare('SELECT draft_source, draft_revision, draft_saved_at, published FROM pages WHERE id = ?');
    $q->execute([$id]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
};
/** The files in a folder, by their paths under it. @return list<string> */
$filesIn = static function (string $dir): array {
    if (!is_dir($dir)) {
        return [];
    }
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $out[] = substr((string) $f, strlen($dir) + 1);
    }
    sort($out);
    return $out;
};

$headerSource = <<<'WGE'
<SkipLink>本文へ移動</SkipLink>
<Section padding="sm">
  <Stack direction="horizontal" align="center" justify="between">
    <Text size="lg"><Link href="/">合成の喫茶店</Link></Text>
    <Nav aria-label="メインメニュー" narrow="menu" current="auto">
      <NavLink href="/">トップ</NavLink>
      <NavLink href="/about/">店について</NavLink>
      <NavLink href="/contact.html">お問い合わせ</NavLink>
      <NavLink href="/menu.html">メニュー表</NavLink>
      <NavLink href="/blog/">ブログ</NavLink>
    </Nav>
  </Stack>
</Section>

WGE;
$footerSource = <<<'WGE'
<Section padding="md" background="inverse">
  <Grid columns="3">
    <Stack gap="md">
      <Text size="lg"><Link href="/">合成の喫茶店</Link></Text>
      <Text>合成の町 1-2-3　営業 10:00〜18:00</Text>
    </Stack>
    <Stack gap="md">
      <Heading level="2">ご案内</Heading>
      <Nav aria-label="ご案内" narrow="list" current="auto">
        <NavLink href="/about/">店について</NavLink>
        <NavLink href="/menu.html">メニュー表</NavLink>
        <NavLink href="https://other.example/">ほかのお店</NavLink>
        <NavLink href="https://sister.example/">姉妹店</NavLink>
        <NavLink href="/contact.html">お問い合わせ</NavLink>
      </Nav>
    </Stack>
    <Stack gap="md">
      <Stack direction="horizontal" gap="sm">
        <Text size="sm"><Link href="https://x.example/synthetic-cafe">X</Link></Text>
        <Text size="sm"><Link href="https://instagram.example/synthetic-cafe">インスタグラム</Link></Text>
      </Stack>
    </Stack>
  </Grid>
  <Divider />
  <Stack direction="horizontal" align="center" justify="between">
    <Text>© 合成の喫茶店</Text>
    <Text>テーマ: <Link href="https://themes.example/synthetic-cafe">合成のテーマ</Link>・個人情報の扱い・試し</Text>
  </Stack>
  <Text>この見本は手で書いた合成のテーマです。</Text>
  <!-- WordPress の画像: /wp-content/themes/synthetic-cafe/assets/badge.png -->
  <Image src="sample/photo.svg" alt="合成のバッジ" />
</Section>

WGE;
$patternHeaderSource = <<<'WGE'
<SkipLink>本文へ移動</SkipLink>
<Section padding="sm" background="primary">
  <Stack direction="horizontal" align="start" justify="between">
    <Text size="lg">合成の喫茶店</Text>
    <Text>本日も営業中</Text>
    <Stack direction="horizontal" gap="sm">
      <Text>ご予約</Text>
    </Stack>
    <!-- WordPress の画像: /assets/images/cup.webp -->
    <Image src="sample/photo.svg" alt="コーヒーカップ" />
  </Stack>
</Section>

WGE;

// ------------------------------------------------- part 1: a pattern's PHP, read and never run

$pattern = WpThemeParts::readPattern((string) file_get_contents($fixtures . '/pattern-header.php'));
check($pattern !== null && $pattern['slug'] === 'synthetic-cafe/header' && $pattern['title'] === '合成のヘッダー', 'a pattern: its slug and title from its header: ' . json_encode($pattern === null ? null : [$pattern['slug'], $pattern['title']], JSON_UNESCAPED_UNICODE));
check($pattern !== null && str_contains($pattern['markup'], '<p>本日も営業中</p>') && str_contains($pattern['markup'], '>ご予約</a>') && str_contains($pattern['markup'], 'alt="コーヒーカップ"') && !str_contains($pattern['markup'], '<?') && !str_contains($pattern['markup'], 'Title:'), 'the translation calls that print one quoted string are their words; no PHP is left, nor the header');
check(($pattern['php'] ?? null) === ['echo esc_url( get_template_directory_uri() );', "printf( esc_html__( 'Brewed with %s', 'synthetic-cafe' ), '<a href=\"https://example.org/\">a synthetic theme</a>' );"], 'what else was PHP is taken out and kept to be said, one line each: ' . json_encode($pattern['php'] ?? null));
$read = static fn (string $body): ?array => WpThemeParts::readPattern("<?php\n/**\n * Title: t\n * Slug: x/y\n */\n?>\n" . $body);
check(($read('<p><?= esc_html__( \'短い\', \'d\' ) ?></p>')['markup'] ?? null) === "\n<p>短い</p>", 'the short echo of a translation');
check(($read("<p><?php _e( 'It\\'s <b>', 'd' ); ?></p>")['markup'] ?? null) === "\n<p>It&apos;s &lt;b&gt;</p>", 'escaped quotes read, and the words escaped as HTML (never markup)');
check(($read('<p><?php echo esc_attr_x( "二重", "context", "d" ); ?></p>')['markup'] ?? null) === "\n<p>二重</p>", 'a double-quoted string without "$" or "\\", with its context and domain');
foreach (['<?php echo "a$b"; ?>', '<?php echo "a\\x41"; ?>', '<?php esc_html__( \'returned\', \'d\' ); ?>', '<?php echo esc_html_e( \'twice\' ); ?>', '<?php system( \'id\' ); ?>', '<?php echo $title; ?>', '<?php esc_html_e( \'a\' ) . system( \'id\' ); ?>', '<?php foo(' ] as $code) {
    $r = $read('<p>' . $code . '</p>');
    check($r !== null && !str_contains($r['markup'], '<?') && count($r['php']) === 1, 'not only words, taken out and said: ' . $code . ' → ' . json_encode($r));
}
check($read('<p>' . str_repeat('<?php system(1); ?>', 3) . '</p>')['php'] === ['system(1);'], 'the same PHP said once');
check(WpThemeParts::readPattern("<!-- wp:paragraph -->\n<p>x</p>\n<!-- /wp:paragraph -->\n") === null && WpThemeParts::readPattern("<?php\n/**\n * Title: no slug\n */\n?>\n<p>x</p>") === null && WpThemeParts::readPattern("<?php\necho 'x';\n") === null, 'no pattern\'s header (no comment, no Slug, plain PHP): not a pattern');
$codeAfter = WpThemeParts::readPattern("<?php\n/**\n * Slug: x/z\n */\nrequire 'evil.php';\n?>\n<p>a</p>");
check($codeAfter !== null && $codeAfter['php'] === ["require 'evil.php';"] && $codeAfter['markup'] === "\n<p>a</p>", 'code between the header and its "?>" is taken out and said too');

// ------------------------------------------------- part 2: the check writes nothing

[$db, $api, $dir, $tp] = $cafe('check');
$pagesBefore = (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn();
[$status, $report] = $post($tp, $send([$file('header.html'), $file('footer.html'), $file('footer-notice.html')], true));
$header = partOf($report, 'header');
$footer = partOf($report, 'footer');
check($status === 200 && $report['dryRun'] === true && $report['assign'] === ['header' => 'header.html', 'footer' => 'footer.html'], "the check: the parts told by their names ({$status}) " . json_encode($report['assign'] ?? $report, JSON_UNESCAPED_UNICODE));
check(($header['source'] ?? '') === $headerSource, "the header: the skip link, the site's name to the top page and a menu of the site's pages (the blog last), in the row the theme's groups make; the logo's group and the menu's, of one block each, are not boxes; the base colour is the page's:\n" . ($header['source'] ?? json_encode($header, JSON_UNESCAPED_UNICODE)));
check(kindsOf($header) === ['theme-logo', 'theme-nav'], 'the header says the logo left out and the menu made of the pages: ' . json_encode(kindsOf($header)));
check(($footer['source'] ?? '') === $footerSource, "the footer: the contrast colour as the inverse section, its columns, the menu's own links that go somewhere here (by address, by words, another site's; a submenu's flat), the social links as words, the row, the theme's other part put in, the picture as the placeholder:\n" . ($footer['source'] ?? json_encode($footer, JSON_UNESCAPED_UNICODE)));
check(kindsOf($footer) === ['theme-tagline', 'theme-submenu', 'dynamic', 'theme-nav-link', 'theme-link', 'theme-social', 'theme-color', 'unsafe-link', 'theme-part-missing'], 'the footer says every thing not made as it was: ' . json_encode(kindsOf($footer)));
$details = array_map(static fn (array $n): string => $n['kind'] . ':' . $n['detail'], $footer['notes'] ?? []);
foreach (['dynamic:core/search', 'theme-nav-link:アクセス', 'theme-link:Facebook（#）', 'theme-color:accent-4', 'theme-link:/privacy/', 'unsafe-link:javascript:alert(1)', 'theme-part-missing:footer-missing'] as $said) {
    check(in_array($said, $details, true), 'said with what it is: ' . $said . ' in ' . json_encode($details, JSON_UNESCAPED_UNICODE));
}
check(($footer['images'] ?? null) === [['url' => '/wp-content/themes/synthetic-cafe/assets/badge.png', 'alt' => '合成のバッジ', 'where' => 'body', 'near' => 'ご案内']] && $footer['imageCount'] === 1, 'the picture, its address as the theme wrote it (never fetched): ' . json_encode($footer['images'] ?? null, JSON_UNESCAPED_UNICODE));
check($header['action'] === 'create' && $footer['action'] === 'create' && $header['confirm'] === false && $header['now'] === ['state' => 'none', 'revision' => null] && $report['counts'] === ['write' => 2, 'notes' => 12, 'images' => 1], 'both would be made, nothing asked first: ' . json_encode([$header['now'] ?? null, $report['counts']]));
check(array_column($report['files'], 'kind') === ['part', 'part', 'part'] && $report['site'] === ['pages' => true, 'blog' => true, 'name' => '合成の喫茶店', 'menu' => 5, 'more' => 0] && $report['langs'] === [], 'the files read and the site said: ' . json_encode([$report['files'], $report['site']], JSON_UNESCAPED_UNICODE));
check((int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn() === $pagesBefore && $row($db, Site::HEADER) === null && $row($db, Site::FOOTER) === null && $filesIn($dir) === [], 'the check wrote nothing: no part, no file of the site');
foreach ([$headerSource, $footerSource] as $source) {
    check($format->serializeCanonical($format->parse($source)) === $source, 'what would be written reads back as it is (the form Api keeps)');
}
$state = $tp->state();
check($state['available'] === true && !isset($state['refused']) && array_column($state['parts'], 'state') === ['none', 'none'] && !isset($state['parts'][0]['draft']) && $state['limits'] === ['files' => 300, 'bytes' => 1_000_000, 'total' => WpThemeParts::limit((string) ini_get('post_max_size'), (string) ini_get('memory_limit'))], 'the state: available, both parts not made, the limits (and never a draft\'s source)');
$core = (string) file_get_contents($packages . '/editor/import-core.mjs');
preg_match('/export const KIND_LABELS = \{(.*?)\n\};/s', $core, $m);
preg_match_all("/^\s*'?([a-z0-9-]+)'?:/m", $m[1] ?? '', $labelled);
$themeKinds = array_filter(array_keys(WpContent::MESSAGES), static fn (string $k): bool => str_starts_with($k, 'theme-'));
check(count($themeKinds) === 26 && array_diff($themeKinds, $labelled[1]) === [], 'every kind of a theme\'s note has a label on the screen: missing ' . json_encode(array_values(array_diff($themeKinds, $labelled[1]))));

// A pattern's header (a theme of WordPress 6.5 on: the part is only the pattern).
[$status, $report] = $post($tp, $send([$file('header-pattern.html'), $file('pattern-header.php')], true));
$header = partOf($report, 'header');
check($status === 200 && $report['assign'] === ['header' => 'header-pattern.html', 'footer' => null] && partOf($report, 'footer')['action'] === 'none', 'a header told by "header" in its name; no footer');
check(($header['source'] ?? '') === $patternHeaderSource, "the pattern put in: its outermost group's accent as the primary section, the row at the top, the site's name without a link (isLink false), the translated words, the button that goes nowhere as words:\n" . ($header['source'] ?? json_encode($header, JSON_UNESCAPED_UNICODE)));
check(kindsOf($header) === ['theme-php', 'theme-link'] && count($header['notes']) === 3 && str_starts_with($header['notes'][0]['detail'], 'synthetic-cafe/header: echo esc_url('), 'the PHP taken out said where the pattern is put, and the "#" link: ' . json_encode($header['notes'], JSON_UNESCAPED_UNICODE));
check($report['files'][1] === ['name' => 'pattern-header.php', 'kind' => 'pattern', 'slug' => 'synthetic-cafe/header', 'title' => '合成のヘッダー'], 'the pattern listed with its slug and title');
// A translated word in a block's attributes (JSON), with a quote, "&", '"' and "\": the attributes still read, the words kept.
$inJson = WpThemeParts::readPattern("<?php\n/**\n * Slug: x/nav\n */\n?>\n<!-- wp:navigation -->\n<!-- wp:navigation-link {\"label\":\"<?php esc_html_e( 'It\\'s & \"Q\" \\\\ x', 'd' ); ?>\",\"url\":\"/about/\"} /-->\n<!-- /wp:navigation -->");
check($inJson !== null && json_decode((string) (preg_match('/wp:navigation-link (\{.*\}) \/-->/', $inJson['markup'], $mj) === 1 ? $mj[1] : ''), true) !== null, 'the words in a block\'s attributes leave them JSON: ' . json_encode($inJson['markup'] ?? null, JSON_UNESCAPED_UNICODE));
[$status, $report] = $post($tp, $send([$text('header.html', '<!-- wp:pattern {"slug":"x/nav"} /-->'), $text('nav.php', "<?php\n/**\n * Slug: x/nav\n */\n?>\n<!-- wp:navigation -->\n<!-- wp:navigation-link {\"label\":\"<?php esc_html_e( 'It\\'s & \"Q\" \\\\ x', 'd' ); ?>\",\"url\":\"/about/\"} /-->\n<!-- /wp:navigation -->")], true));
$navSource = partOf($report, 'header')['source'] ?? '';
check($status === 200 && preg_match('#<NavLink href="/about/">(.*?)</NavLink>#', $navSource, $mn) === 1 && html_entity_decode($mn[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') === 'It\'s & "Q" \\ x' && kindsOf(partOf($report, 'header')) === [], 'the menu\'s item has the translated words as they are: ' . $navSource);
[$status, $report] = $post($tp, $send([$file('header-pattern.html')], true));
check($status === 200 && kindsOf(partOf($report, 'header')) === ['theme-pattern-missing'] && partOf($report, 'header')['action'] === 'refused' && partOf($report, 'header')['reason'] === 'empty', 'the pattern not chosen: said, and an empty part is not made');

// ------------------------------------------------- part 3: the drafts written

$clock += 60_000;
$chosen = [$file('header.html'), $file('footer.html'), $file('footer-notice.html')];
[$status, $done] = $post($tp, $send($chosen, false, ['expected' => [Site::HEADER => null, Site::FOOTER => null]]));
$h = $row($db, Site::HEADER);
$f = $row($db, Site::FOOTER);
check($status === 200 && array_column($done['written'] ?? [], 'id') === [Site::HEADER, Site::FOOTER] && ($done['written'][0]['replaced'] ?? null) === false, "both written ({$status}): " . json_encode($done['written'] ?? $done, JSON_UNESCAPED_UNICODE));
check($h !== null && $h['draft_source'] === $headerSource && (int) $h['draft_revision'] === 0 && (int) $h['draft_saved_at'] === $clock && $h['published'] === null && $f !== null && $f['draft_source'] === $footerSource && $f['published'] === null, 'each a draft, as written (saved now), never published');
check((int) $db->query("SELECT COUNT(*) FROM versions WHERE page IN ('part-header', 'part-footer')")->fetchColumn() === 0 && $filesIn($dir) === [], 'no version, no file of the site written');
[, $listed] = $api->handle('GET', '/api/pages', '', []);
$parts = array_column($listed['parts'], null, 'id');
check($parts[Site::HEADER]['loaded'] === true && $parts[Site::HEADER]['published'] === false && $parts[Site::HEADER]['savedAt'] === $clock && $parts[Site::HEADER]['source'] === null, 'the list: the header there, not published, written (the starting sets leave it be)');
[$status, $opened] = $api->handle('POST', '/api/pages/part-header/load', json_encode(['initialSource' => "<Text>x</Text>\n"]), $json);
check($status === 200 && $opened['draft']['source'] === $headerSource && $opened['unpublishedChanges'] === true, 'the editor opens it as the draft');
[$status, $again] = $post($tp, $send($chosen, true));
check($status === 200 && array_column($again['parts'], 'action') === ['same', 'same'] && $again['counts']['write'] === 0 && array_column(array_column($again['parts'], 'now'), 'state') === ['draft', 'draft'], 'the same files again: nothing to write');
$clock += 60_000;
[$status, $again] = $post($tp, $send($chosen, false, ['expected' => [Site::HEADER => 0, Site::FOOTER => 0]]));
check($status === 200 && ($again['written'] ?? null) === [] && (int) $row($db, Site::HEADER)['draft_saved_at'] === $clock - 60_000, 'and nothing written');

// ------------------------------------------------- part 4: a draft someone wrote in, a published part

$edited = "<Section padding=\"sm\">\n  <Text>手で直したヘッダー</Text>\n</Section>\n";
[$status] = $api->handle('POST', '/api/pages/part-header/draft', json_encode(['source' => $edited, 'baseRevision' => 0], JSON_UNESCAPED_UNICODE), $json);
[$status2] = $api->handle('POST', '/api/pages/part-footer/publish', json_encode(['revision' => 0]), $json);
check($status === 200 && $status2 === 200, 'someone edits the header, the footer is published');
$withNotice = [$file('header.html'), $file('footer-notice.html'), $file('footer.html')];
$assign = ['header' => 'header.html', 'footer' => 'footer-notice.html'];
[$status, $check] = $post($tp, $send($withNotice, true, ['assign' => $assign]));
$header = partOf($check, 'header');
$footer = partOf($check, 'footer');
check($status === 200 && $header['action'] === 'replace' && $header['confirm'] === true && $header['now'] === ['state' => 'draft', 'revision' => 1] && $footer['action'] === 'replace' && $footer['confirm'] === true && $footer['now'] === ['state' => 'published', 'revision' => 0], 'a written draft and a published part are replaced only when the admin says so: ' . json_encode([$header['now'] ?? null, $footer['now'] ?? null]));
check($footer['file'] === 'footer-notice.html' && str_contains($footer['source'], '<Text>この見本は手で書いた合成のテーマです。</Text>') && $check['assign'] === $assign, 'the footer the admin chose');
$expected = [Site::HEADER => 1, Site::FOOTER => 0];
[$status, $refused] = $post($tp, $send($withNotice, false, ['assign' => $assign, 'expected' => $expected, 'confirm' => [Site::HEADER]]));
check($status === 409 && $refused['reason'] === 'import-confirm' && str_contains($refused['message'], 'フッター') && $row($db, Site::HEADER)['draft_source'] === $edited, 'not confirmed for the footer: 409, nothing written (the header neither): ' . json_encode($refused, JSON_UNESCAPED_UNICODE));
$clock += 60_000;
[$status, $done] = $post($tp, $send($withNotice, false, ['assign' => $assign, 'expected' => $expected, 'confirm' => [Site::HEADER, Site::FOOTER]]));
$h = $row($db, Site::HEADER);
$f = $row($db, Site::FOOTER);
check($status === 200 && array_column($done['written'], 'replaced') === [true, true] && array_column($done['written'], 'revision') === [2, 1], 'confirmed: both replaced: ' . json_encode($done['written'] ?? $done));
check($h['draft_source'] === $headerSource && (int) $h['draft_revision'] === 2 && (int) $h['draft_saved_at'] === $clock && $f['draft_source'] === $footer['source'] && $f['published'] !== null, 'the drafts are the theme\'s; the footer still published');
[$status, $versions] = $api->handle('GET', '/api/pages/part-header/versions', '', []);
$imported = array_values(array_filter($versions['versions'], static fn (array $v): bool => $v['kind'] === 'import'));
[, $kept] = $api->handle('GET', '/api/pages/part-header/versions/' . ($imported[0]['id'] ?? 0), '', []);
check(count($imported) === 1 && $imported[0]['at'] === $clock && ($kept['source'] ?? null) === $edited, 'the header\'s draft before it is kept in its history ("import"), to be put back: ' . json_encode($versions['versions']));
[, $fv] = $api->handle('GET', '/api/pages/part-footer/versions', '', []);
check(array_column($fv['versions'], 'kind') === ['publish'], 'the footer\'s draft was its published version already: not kept twice: ' . json_encode($fv['versions']));
[, $listed] = $api->handle('GET', '/api/pages', '', []);
$parts = array_column($listed['parts'], null, 'id');
check($parts[Site::FOOTER]['published'] === true && $parts[Site::FOOTER]['source'] === $footerSource, 'what is published stays as it was (each page still carries the footer published before)');
check(!is_file($dir . '/index.html') || !str_contains((string) file_get_contents($dir . '/index.html'), 'この見本は手で書いた'), 'the site\'s pages are not written with the new footer');
// One made and opened, nobody wrote in it: replaced without asking (as a starting set does), kept too.
[$db5, $api5, , $tp5] = $cafe('untouched');
$api5->handle('POST', '/api/pages/part-header/load', json_encode(['initialSource' => "<Section padding=\"sm\">\n  <Text>合成の喫茶店</Text>\n</Section>\n"], JSON_UNESCAPED_UNICODE), $json);
[$status, $check] = $post($tp5, $send([$file('header.html')], true));
check($status === 200 && partOf($check, 'header')['now'] === ['state' => 'untouched', 'revision' => 0] && partOf($check, 'header')['action'] === 'replace' && partOf($check, 'header')['confirm'] === false, 'a header opened and left as it was: replaced without asking');
[$status, $done] = $post($tp5, $send([$file('header.html')], false, ['expected' => [Site::HEADER => 0]]));
check($status === 200 && $row($db5, Site::HEADER)['draft_source'] === $headerSource && (int) $db5->query("SELECT COUNT(*) FROM versions WHERE page = 'part-header' AND kind = 'import'")->fetchColumn() === 1, 'replaced, its first draft kept');

// ------------------------------------------------- part 5: all or nothing, as the check saw it

[$db6, $api6, , $tp6] = $cafe('busy');
[$status, $check] = $post($tp6, $send($chosen, true));
// Another screen opens the footer after the check.
$api6->handle('POST', '/api/pages/part-footer/load', json_encode(['initialSource' => "<Text>x</Text>\n"]), $json);
[$status, $busy] = $post($tp6, $send($chosen, false, ['expected' => [Site::HEADER => null, Site::FOOTER => null]]));
check($status === 409 && $busy['reason'] === 'import-busy' && $row($db6, Site::HEADER) === null && $row($db6, Site::FOOTER)['draft_source'] === "<Text>x</Text>\n", 'the footer opened since the check: 409, and the header is not written either: ' . json_encode($busy, JSON_UNESCAPED_UNICODE));
[$status, $busy] = $post($tp6, $send($chosen, false, ['expected' => [Site::HEADER => null, Site::FOOTER => 5]]));
check($status === 409 && $busy['reason'] === 'import-busy' && $row($db6, Site::HEADER) === null, 'a revision that is not the draft\'s: 409');
[$status, $busy] = $post($tp6, $send($chosen, false, ['expected' => [Site::HEADER => null]]));
check($status === 409 && $busy['reason'] === 'import-busy' && $row($db6, Site::HEADER) === null, 'a part to write that the check did not say (it was the same, or not asked): 409 import-busy, nothing written');
// The footer the same as its draft at the check, then saved by another screen: it is to write now, and the check did not say it.
[$db13, $api13, , $tp13] = $cafe('same-then-changed');
$post($tp13, $send($chosen, false, ['expected' => [Site::HEADER => null, Site::FOOTER => null]]));
[$status, $check] = $post($tp13, $send($chosen, true));
$api13->handle('POST', '/api/pages/part-footer/draft', json_encode(['source' => "<Text>x</Text>\n", 'baseRevision' => 0]), $json);
$h13 = $row($db13, Site::HEADER)['draft_source'];
[$status2, $busy] = $post($tp13, $send($chosen, false, ['expected' => []]));
check($status === 200 && array_column($check['parts'], 'action') === ['same', 'same'] && $status2 === 409 && $busy['reason'] === 'import-busy' && $row($db13, Site::FOOTER)['draft_source'] === "<Text>x</Text>\n" && $row($db13, Site::HEADER)['draft_source'] === $h13, 'the same at the check, changed since: 409 import-busy, not 400: ' . json_encode($busy, JSON_UNESCAPED_UNICODE));
[$status] = $post($tp6, $send($chosen, false));
check($status === 400, 'no expected state at all: 400');
[$status] = $post($tp6, $send($chosen, false, ['expected' => [Site::HEADER => '0', Site::FOOTER => 0]]));
check($status === 400, 'a revision that is not a number: 400');

// ------------------------------------------------- part 6: what is refused, and the limits

[$db7, $api7, , $tp7] = $cafe('limits');
[$status, $a] = $post($tp7, '');
check($status === 413 && $a['reason'] === 'import-too-large', 'an empty body (past the server\'s post_max_size): 413');
foreach (['not json', json_encode(['files' => []]), json_encode(['files' => 'x', 'dryRun' => true]), json_encode(['dryRun' => 'yes', 'files' => []])] as $body) {
    [$status] = $post($tp7, $body);
    check($status === 400, 'not the form: 400 (' . $body . ')');
}
[$status, $a] = $post($tp7, $send([], true));
check($status === 422 && $a['reason'] === 'import-invalid', 'no file: 422');
// (300 since a theme's whole folder is chosen, theme-import.md §12.2: 40 before.)
[$status, $a] = $post($tp7, $send(array_fill(0, 301, $text('a.html', '<p>a</p>')), true));
check($status === 422 && str_contains($a['message'], '300 個'), 'more than 300 files: 422 ' . json_encode($a, JSON_UNESCAPED_UNICODE));
[$status, $a] = $post($tp7, $send(array_fill(0, 300, $text('a.html', '<p>a</p>')), true));
check($status === 200 && count($a['files']) === 300, '300 files: read (each said)');
[$status, $a] = $post($tp7, $send([$text('header.html', str_repeat('a', 1_000_001))], true));
check($status === 413 && $a['reason'] === 'import-too-large' && str_contains($a['message'], 'header.html'), 'a file over 1,000,000 bytes: 413 naming it');
[$status, $a] = $post($tp7, $send(array_map(static fn (int $i): array => ['name' => "p{$i}.html", 'text' => str_repeat('a', 900_000)], range(1, 5)), true));
check($status === 413 && $a['reason'] === 'import-too-large', 'over 4,000,000 bytes together: 413');
// A body within the limit in bytes may decode to some 60 times them (a list of [0], an array each;
// the review of D3, low): what decoding would take is counted first (Api::jsonFits). 150,000 of them
// (0.6 MB, some 35 MB decoded) where 64 MB is left: 413, before it is decoded.
$memory = (string) ini_get('memory_limit');
ini_set('memory_limit', (string) (memory_get_usage(true) + 64 * 1048576));
[$status, $a] = $post($tp7, '{"dryRun":true,"files":[' . rtrim(str_repeat('[0],', 150_000), ',') . ']}');
ini_set('memory_limit', $memory);
check($status === 413 && ($a['reason'] ?? null) === 'import-too-large' && str_ends_with($a['message'] ?? '', '。'), 'a body that decodes to far more than its bytes, past half the memory left: 413, said, before it is decoded: ' . json_encode([$status, $a['reason'] ?? null]));
[$status, $a] = $post($tp7, json_encode(['files' => [['name' => 'header.html', 'text' => "<p>\u{FFFD}</p>"]], 'dryRun' => true]));
check($status === 200, 'UTF-8 (the replacement character too) is read');
[$status, $a] = $post($tp7, '{"files":[{"name":"header.html","text":"\udc00"}],"dryRun":true}');
check($status === 400 || $status === 422, 'a lone surrogate is not UTF-8: refused (' . $status . ')');
[$status, $a] = $post($tp7, $send([$text('header.html', '<p>a</p>'), $text('notes.txt', 'x'), $text('Header.html', '<p>b</p>'), $text('functions.php', "<?php\nrequire 'x.php';\n"), $text('日本語.html', '<p>c</p>')], true));
check($status === 200 && array_column($a['files'], 'kind') === ['part', 'ignored', 'ignored', 'ignored', 'ignored'] && !str_contains(json_encode($a), 'x.php'), 'other files, the same part twice, a PHP file that is no pattern (never read further), a name that is no slug: listed, not read: ' . json_encode($a['files'], JSON_UNESCAPED_UNICODE));
[$status, $a] = $post($tp7, $send([$text('header.html', '<p>a</p>')], true, ['assign' => ['header' => 'nothing.html', 'footer' => null]]));
check($status === 422 && $a['reason'] === 'import-invalid' && str_contains($a['message'], 'ヘッダー'), 'a header that is no part chosen: 422');
[$status, $a] = $post($tp7, $send([$text('header.html', '<p>a</p>'), $text('top.html', '<p>b</p>')], true, ['assign' => ['footer' => 'top.html']]));
check($status === 200 && $a['assign'] === ['header' => null, 'footer' => 'top.html'], 'the screen\'s choice is kept as it is (no header said: none)');
[$status, $a] = $post($tp7, $send([$text('header.html', "<!-- wp:spacer -->\n<div style=\"height:20px\" aria-hidden=\"true\" class=\"wp-block-spacer\"></div>\n<!-- /wp:spacer -->")], true));
check($status === 200 && partOf($a, 'header')['action'] === 'refused' && partOf($a, 'header')['reason'] === 'empty' && $a['counts']['write'] === 0, 'a part with nothing to show is not made');
// Elements past what this memory_limit reads for one part (WpContent::elementsFor): that part not made, said.
$many = WpContent::elementsFor((string) ini_get('memory_limit')) + 10;
[$status, $a] = $post($tp7, $send([$text('header.html', str_repeat('<p>a</p>', $many)), $file('footer-notice.html')], true, ['assign' => ['header' => 'header.html', 'footer' => 'footer-notice.html']]));
check($status === 200 && partOf($a, 'header')['action'] === 'refused' && partOf($a, 'header')['reason'] === 'too-many' && partOf($a, 'footer')['action'] === 'create', "{$many} elements: that part not made, the other one is: " . json_encode(partOf($a, 'header')['message'] ?? null, JSON_UNESCAPED_UNICODE));
// A part inside itself, two patterns inside each other: not put in again, said.
$loop = $text('header.html', "<!-- wp:paragraph --><p>上</p><!-- /wp:paragraph -->\n<!-- wp:template-part {\"slug\":\"header\"} /-->\n<!-- wp:pattern {\"slug\":\"x/a\"} /-->");
$pa = $text('a.php', "<?php\n/**\n * Slug: x/a\n */\n?>\n<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --><!-- wp:pattern {\"slug\":\"x/b\"} /-->");
$pb = $text('b.php', "<?php\n/**\n * Slug: x/b\n */\n?>\n<!-- wp:paragraph --><p>B</p><!-- /wp:paragraph --><!-- wp:pattern {\"slug\":\"x/a\"} /-->");
[$status, $a] = $post($tp7, $send([$loop, $pa, $pb], true));
$hp = partOf($a, 'header');
check($status === 200 && $hp['action'] === 'create' && str_contains($hp['source'], '<Text>上</Text>') && str_contains($hp['source'], '<Text>A</Text>') && str_contains($hp['source'], '<Text>B</Text>') && substr_count($hp['source'], '<Text>A</Text>') === 1 && kindsOf($hp) === ['theme-part-missing', 'theme-pattern-missing'], 'itself and each other: put in once, said: ' . json_encode([$hp['source'] ?? null, $hp['notes'] ?? null], JSON_UNESCAPED_UNICODE));
// One pattern put in more than 200 times: that part not made (as reusable blocks, wp-import.md §2.6).
$small = $text('s.php', "<?php\n/**\n * Slug: x/s\n */\n?>\n<p>s</p>");
[$status, $a] = $post($tp7, $send([$text('header.html', str_repeat("<!-- wp:pattern {\"slug\":\"x/s\"} /-->\n", 201)), $small], true));
check($status === 200 && partOf($a, 'header')['reason'] === 'too-big', 'a pattern put in 201 times: not made, said: ' . json_encode(partOf($a, 'header')['reason'] ?? null));
[$status, $a] = $post($tp7, $send([$text('header.html', str_repeat("<!-- wp:pattern {\"slug\":\"x/s\"} /-->\n", 200)), $small], true));
check($status === 200 && partOf($a, 'header')['action'] === 'create' && substr_count(partOf($a, 'header')['source'], '<Text>s</Text>') === 200, '200 times: made');
// Rows 70 deep (past the HTML depth read, 40): made, the deepest as their words, said.
$deep = str_repeat('<!-- wp:group {"layout":{"type":"flex"}} --><div class="wp-block-group"><!-- wp:paragraph --><p>段</p><!-- /wp:paragraph -->', 70) . str_repeat('</div><!-- /wp:group -->', 70);
[$status, $a] = $post($tp7, $send([$text('header.html', $deep)], true));
$hp = partOf($a, 'header');
check($status === 200 && $hp['action'] === 'create' && mb_substr_count($hp['source'], '段') === 70 && $format->serializeCanonical($format->parse($hp['source'])) === $hp['source'] && in_array('deep', kindsOf($hp), true), '70 rows deep: every word kept, the source reads back, said: ' . json_encode(kindsOf($hp)));
// A theme's links: "#", its own addresses that are no page here, scripts' schemes, another site's.
[$status, $a] = $post($tp7, $send([$text('header.html', '<!-- wp:paragraph --><p><a href="#">a</a> <a href="/about">b</a> <a href="/nowhere/">c</a> <a href="vbscript:x">d</a> <a href="https://elsewhere.example/x">e</a> <a href="#top">f</a> <a href="/menu.html#hours">g</a></p><!-- /wp:paragraph -->')], true));
$hp = partOf($a, 'header');
check($status === 200 && str_contains($hp['source'], '<Text>a <Link href="/about/">b</Link> c d <Link href="https://elsewhere.example/x">e</Link> <Link href="#top">f</Link> <Link href="/menu.html#hours">g</Link></Text>') && array_column($hp['notes'], 'detail') === ['#', '/nowhere/', 'vbscript:x'], 'links: to the pages here, another site\'s and a place in the page kept; the rest words, said: ' . json_encode([$hp['source'] ?? null, $hp['notes'] ?? null], JSON_UNESCAPED_UNICODE));
// A menu of only links that go nowhere here, and a second one: the site's pages once, the second left out.
$navs = $text('header.html', '<!-- wp:navigation --><!-- wp:navigation-link {"label":"ない","url":"/none/"} /--><!-- /wp:navigation --><!-- wp:navigation {"ref":9} /--><!-- wp:navigation --><!-- wp:home-link {"label":"ホーム"} /--><!-- wp:navigation-link {"label":"お問い合わせ"} /--><!-- /wp:navigation -->');
[$status, $a] = $post($tp7, $send([$navs], true));
$hp = partOf($a, 'header');
check($status === 200 && substr_count($hp['source'], '<Nav ') === 2 && str_contains($hp['source'], '<Nav aria-label="メインメニュー 2" narrow="list" current="auto">') && str_contains($hp['source'], '<NavLink href="/">ホーム</NavLink>') && kindsOf($hp) === ['theme-nav-link', 'theme-nav', 'theme-nav-empty'], 'menus: the first of the pages, the second (no link of its own) left out, the third its home and a page by its words: ' . json_encode([$hp['source'] ?? null, kindsOf($hp)], JSON_UNESCAPED_UNICODE));
// A background no section colour names (a colour written out, a slug WGE does not know): said, not taken.
[$status, $a] = $post($tp7, $send([$text('footer.html', '<!-- wp:group {"style":{"color":{"background":"#123456"}}} --><div class="wp-block-group has-background" style="background-color:#123456"><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --></div><!-- /wp:group -->')], true));
$fp = partOf($a, 'footer');
check($status === 200 && str_starts_with($fp['source'], "<Section padding=\"md\">\n") && kindsOf($fp) === ['theme-color'] && $fp['notes'][0]['detail'] === '#123456', 'a colour written out: no section colour, said');
// WordPress writes "--" in a block's attributes as -- (wp-import.md §4.1).
[$status, $a] = $post($tp7, $send([$text('footer.html', "<!-- wp:group --><div class=\"wp-block-group\">\n<!-- wp:group {\"style\":{\"color\":{\"background\":\"var(\\u002d\\u002dwp\\u002d\\u002dpreset\\u002d\\u002dcolor\\u002d\\u002dbase-2)\"}}} --><div class=\"wp-block-group\"><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --></div><!-- /wp:group -->\n</div><!-- /wp:group -->")], true));
$fp = partOf($a, 'footer');
check($status === 200 && str_starts_with($fp['source'], "<Section padding=\"md\" background=\"subtle\">\n") && $fp['notes'] === [], 'the group inside the outermost one, with base-2 written as a reference: the subtle section, nothing said: ' . json_encode([$fp['source'] ?? null, $fp['notes'] ?? null], JSON_UNESCAPED_UNICODE));
[$status, $a] = $post($tp7, $send([$text('footer.html', '<!-- wp:group {"backgroundColor":"accent-9"} --><div class="wp-block-group"><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --></div><!-- /wp:group --><!-- wp:group {"backgroundColor":"var:preset|color|x"} --><div class="wp-block-group"><!-- wp:paragraph --><p>y</p><!-- /wp:paragraph --></div><!-- /wp:group -->')], true));
$fp = partOf($a, 'footer');
check($status === 200 && str_starts_with($fp['source'], "<Section padding=\"md\">\n") && array_column($fp['notes'], 'detail') === ['accent-9', 'var:preset|color|x'], 'a slug WGE has no name for, and one that is no slug: said: ' . json_encode($fp['notes'] ?? null, JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- part 7: the kinds of site

[$db8, $api8, , $tp8] = $cafe('blog-only', ['site' => false, 'pages' => []]);
[$status, $a] = $post($tp8, $send([$file('header.html')], true));
$hp = partOf($a, 'header');
check($status === 200 && str_contains($hp['source'], '<Text size="lg"><Link href="https://new.example.com/">合成のブログ</Link></Text>') && !str_contains($hp['source'], '<Nav') && kindsOf($hp) === ['theme-logo', 'theme-nav-none'], 'a blog alone: its title links to its address, no menu (no pages), said: ' . json_encode([$hp['source'] ?? null, kindsOf($hp)], JSON_UNESCAPED_UNICODE));
[$db9, $api9, , $tp9] = $cafe('site-only', ['blog' => false, 'pages' => array_map(static fn (int $i): array => ["p{$i}", "p{$i}.html", "ページ {$i}"], range(1, 10))]);
[$status, $a] = $post($tp9, $send([$file('header.html')], true));
$hp = partOf($a, 'header');
check($status === 200 && substr_count($hp['source'], '<NavLink ') === 8 && !str_contains($hp['source'], '/blog/') && in_array('theme-nav-many', kindsOf($hp), true) && $a['site']['more'] === 2, 'a site of ten pages without a blog: the first eight, the rest said: ' . json_encode(kindsOf($hp)));
[$db10, $api10, , $tp10] = $cafe('langs', ['langs' => ['ja', 'en'], 'siteName' => '合成の喫茶店']);
$api10->handle('POST', '/api/pages/en-about/load', json_encode(['initialSource' => "<Text>About</Text>\n", 'meta' => ['title' => 'About', 'path' => 'en/about/index.html', 'lang' => 'en', 'of' => 'about-index']]), $json);
[$status, $a] = $post($tp10, $send([$file('header.html')], true));
$hp = partOf($a, 'header');
check($status === 200 && $a['langs'] === ['en'] && !str_contains($hp['source'], 'About') && str_contains($hp['source'], '<NavLink href="/about/">店について</NavLink>'), 'a site in two languages: the main language\'s menu (no translation in it); the other language said: ' . json_encode($a['langs']));
[$db11, $api11, , $tp11] = $cafe('edition', ['edition' => ['id' => '2026', 'label' => '2026', 'state' => 'live'], 'pages' => []]);
[$status, $a] = $post($tp11, $send([$file('header.html')], true));
check($status === 409 && $a['reason'] === 'import-site' && str_contains($tp11->state()['refused'] ?? '', 'エディション'), 'an edition: refused (409), the state says so');
[$db12, $api12, , $tp12] = $cafe('nothing', ['site' => false, 'blog' => false, 'pages' => []]);
[$status, $a] = $post($tp12, $send([$file('header.html')], true));
check($status === 409 && $a['reason'] === 'import-site', 'neither a site nor a blog: 409');

// ------------------------------------------------- part 8: the converter still makes a post as before

$c = new WpContent($format, WpContent::sanitizerFor($format), [], [], static fn (string $u): ?string => null, ['old.example.com'], 'https://old.example.com');
$post1 = $c->page('題', "<!-- wp:group {\"layout\":{\"type\":\"flex\"},\"backgroundColor\":\"contrast\"} --><div class=\"wp-block-group\"><!-- wp:site-title /--><!-- wp:paragraph --><p><a href=\"#\">a</a> <a href=\"/x/\">b</a></p><!-- /wp:paragraph --></div><!-- /wp:group -->", 'narrow', null, 'https://old.example.com/p/', 1);
$theme = ['siteName' => 'n', 'home' => '/', 'pages' => [], 'menu' => [], 'more' => 0, 'parts' => [], 'patterns' => [], 'self' => 'part:h'];
$c->part('<!-- wp:site-title /-->', 'header', $theme);
$post2 = $c->page('題', "<!-- wp:group {\"layout\":{\"type\":\"flex\"},\"backgroundColor\":\"contrast\"} --><div class=\"wp-block-group\"><!-- wp:site-title /--><!-- wp:paragraph --><p><a href=\"#\">a</a> <a href=\"/x/\">b</a></p><!-- /wp:paragraph --></div><!-- /wp:group -->", 'narrow', null, 'https://old.example.com/p/', 1);
check($post1['source'] === $post2['source'] && $post1['notes'] === $post2['notes'] && str_contains($post1['source'], '<Link href="#">a</Link> <Link href="https://old.example.com/x/">b</Link>') && !str_contains($post1['source'], 'Stack direction') && array_column($post1['notes'], 'kind') === ['dynamic', 'old-link'], 'a post\'s group, theme block and links as before (a part made in between changes nothing): ' . json_encode([$post1['source'], $post1['notes']], JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- part 9: on its own (Standalone): admins only

$cheap = ['cost' => 4];
$host = '127.0.0.1:8770';
// Its Api takes this Host only (as standalone-entry.php makes it): the pages are listed with the request's.
[$sdb, $sapi, $sSite, $stp] = $cafe('standalone', ['hosts' => ['127.0.0.1:8770']]);
[$status, $a] = $stp->handle('POST', $send($chosen, true), []);
check($status === 500 && $a['reason'] === 'import-failed', 'without the request\'s Host the site\'s pages are not listed: nothing made (500)');
$accounts = new Accounts($sdb, null, hashOptions: $cheap);
$accounts->addUser('chief', 'admin', 'chief-password-1');
$accounts->addUser('ed', 'editor', 'editor-password-1');
$audit = $tmp . '/audit.jsonl';
$sa = new Standalone($accounts, $sapi, $sdb, $packages, $sSite, ['http://127.0.0.1:8770'], $audit, $now, copySamples: false, themeParts: new WpThemeParts($sdb, $sapi, $format, $now));
$signIn = static function (string $name, string $password) use ($sa, $host, $json): array {
    [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => $name, 'password' => $password]), ['host' => $host] + $json);
    preg_match('/^wge-session=([^;]+)/', $h['Set-Cookie'] ?? '', $m);
    return ['host' => $host, 'cookie' => 'wge-session=' . ($m[1] ?? '')] + $json;
};
$as = $signIn('chief', 'chief-password-1');
$asEditor = $signIn('ed', 'editor-password-1');
[$status, , $out] = $sa->handle('GET', '/api/import/theme-parts', '', $as);
check($status === 200 && json_decode($out, true)['available'] === true && count(json_decode($out, true)['parts']) === 2, 'an admin is told the state');
[$status, , $out] = $sa->handle('GET', '/api/import/theme-parts', '', $asEditor);
check($status === 403 && json_decode($out, true)['need'] === 'admin', 'an editor is refused (403)');
[$status] = $sa->handle('POST', '/api/import/theme-parts', $send($chosen, false, ['expected' => [Site::HEADER => null, Site::FOOTER => null]]), $asEditor);
check($status === 403 && $row($sdb, Site::HEADER) === null, 'an editor cannot write them');
[$status] = $sa->handle('GET', '/api/import/theme-parts', '', ['host' => $host]);
check($status === 401, 'nor anyone signed out (401)');
[$status] = $sa->handle('POST', '/api/import/theme-parts', $send($chosen, true), ['host' => $host, 'cookie' => $as['cookie']]);
check($status === 403, 'a POST without the editor\'s own headers (CSRF): 403');
[$status, , $out] = $sa->handle('POST', '/api/import/theme-parts', $send($chosen, true), $as);
check($status === 200 && json_decode($out, true)['counts']['write'] === 2 && $row($sdb, Site::HEADER) === null, 'an admin\'s check (with the Host Api is given)');
[$status, , $out] = $sa->handle('POST', '/api/import/theme-parts', $send($chosen, false, ['expected' => [Site::HEADER => null, Site::FOOTER => null]]), $as);
$lines = array_map(static fn (string $l): array => json_decode($l, true), array_filter(explode("\n", (string) @file_get_contents($audit))));
check($status === 200 && $row($sdb, Site::HEADER)['draft_source'] === $headerSource && array_slice(array_map(static fn (array $l): string => $l['actor'] . ' ' . $l['path'] . ' ' . $l['status'], $lines), -2) === ['chief /api/import/theme-parts 200', 'chief /api/import/theme-parts 200'], 'an admin\'s import, in the record of changes: ' . json_encode($lines));
[$status, , $out] = $sa->handle('GET', '/api/import', '', $as);
check($status === 404, 'the export\'s way is its own (no importer given here: 404)');
$plainSa = new Standalone($accounts, $sapi, $sdb, $packages, $sSite, ['http://127.0.0.1:8770'], null, $now, copySamples: false);
[$status] = $plainSa->handle('GET', '/api/import/theme-parts', '', $as);
check($status === 404, 'without the converter, the way answers 404');
$rows = array_values(array_filter(Standalone::ROUTES, static fn (array $r): bool => str_contains($r[1], 'theme-parts')));
check(array_map(static fn (array $r): string => $r[0] . ' ' . $r[2], $rows) === ['GET admin', 'POST admin'] && Standalone::routeOf('POST', '/api/import/theme-parts') === $rows[1] && Standalone::routeOf('GET', '/api/import/theme-parts/x') === null, 'the ways in are in the table, for admins');
$sa = $plainSa = $accounts = null;

// ------------------------------------------------- part 10: a classic theme's sources (classic-theme-import.md §3.6, E3a)

// Converted in the browser from the migration plugin's zip: sent as sources, checked as a draft saved
// from the editor is, written as the block theme's parts are (all or none, never published, a draft
// someone wrote in replaced only when the admin said so and kept in its history).
$trial = "<!-- WordPress のテーマ（従来型）から変換（試験提供）・2026-12-11 -->\n";
$cHeader = $trial . "<Section padding=\"sm\">\n  <Text>合成の商店のヘッダー</Text>\n</Section>\n";
$cFooter = $trial . "<Section padding=\"md\" background=\"inverse\">\n  <Text>© 合成の商店</Text>\n</Section>\n";
$cTop = $trial . "<Section>\n  <Heading level=\"1\">合成の商店へようこそ</Heading>\n</Section>\n";
$sendSources = static fn (array $sources, bool $dryRun, array $more = []): string => json_encode(['sources' => $sources, 'dryRun' => $dryRun] + $more, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
[$dbC, $apiC, $dirC, $tpC] = $cafe('classic');
[$status, $a] = $post($tpC, $sendSources(['header' => $cHeader, 'footer' => $cFooter, 'top' => $cTop], true));
check($status === 200 && array_column($a['parts'], 'area') === ['header', 'footer', 'top'] && array_column($a['parts'], 'action') === ['create', 'create', 'replace'] && partOf($a, 'top')['confirm'] === false && partOf($a, 'top')['now'] === ['state' => 'untouched', 'revision' => 0] && $a['counts']['write'] === 3 && $a['site'] === ['pages' => true, 'blog' => true], 'the check: the parts made, the top page opened and left as it was replaced without asking: ' . json_encode($a, JSON_UNESCAPED_UNICODE));
check($row($dbC, Site::HEADER) === null && $row($dbC, 'top')['draft_source'] === "<Text>本文</Text>\n" && !str_contains(json_encode($a), '合成の商店'), 'the check writes nothing, and sends no source back');
$clock += 60_000;
[$status, $done] = $post($tpC, $sendSources(['header' => $cHeader, 'footer' => $cFooter, 'top' => $cTop], false, ['expected' => [Site::HEADER => null, Site::FOOTER => null, 'top' => 0]]));
check($status === 200 && array_column($done['written'] ?? [], 'id') === [Site::HEADER, Site::FOOTER, 'top'] && array_column($done['written'], 'replaced') === [false, false, true], 'all three written: ' . json_encode($done['written'] ?? $done, JSON_UNESCAPED_UNICODE));
$t = $row($dbC, 'top');
check($row($dbC, Site::HEADER)['draft_source'] === $cHeader && $row($dbC, Site::FOOTER)['draft_source'] === $cFooter && $t['draft_source'] === $cTop && $t['published'] === null && (int) $t['draft_saved_at'] === $clock && $filesIn($dirC) === [], 'each a draft as sent, the comment of the trial at its head; nothing published, no file of the site written');
[, $topVersions] = $apiC->handle('GET', '/api/pages/top/versions', '', []);
$keptTop = array_values(array_filter($topVersions['versions'], static fn (array $v): bool => $v['kind'] === 'import'));
[, $keptSource] = $apiC->handle('GET', '/api/pages/top/versions/' . ($keptTop[0]['id'] ?? 0), '', []);
check(count($keptTop) === 1 && ($keptSource['source'] ?? null) === "<Text>本文</Text>\n", 'the top page\'s draft before is kept in its history ("import")');
[$status, $opened] = $apiC->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>x</Text>\n"]), $json);
check($status === 200 && $opened['draft']['source'] === $cTop && ($opened['meta']['title'] ?? null) === 'トップ', 'the editor opens the top page as the draft, its title kept');
[$status, $again] = $post($tpC, $sendSources(['header' => $cHeader, 'footer' => null, 'top' => $cTop], true));
check($status === 200 && array_column($again['parts'], 'action') === ['same', 'none', 'same'] && $again['counts']['write'] === 0, 'the same again: nothing to write; null is "not this one"');
// Someone writes in the top page: replaced only when the admin says so.
[$status] = $apiC->handle('POST', '/api/pages/top/draft', json_encode(['source' => "<Text>手で直したトップ</Text>\n", 'baseRevision' => 1], JSON_UNESCAPED_UNICODE), $json);
[$status, $check] = $post($tpC, $sendSources(['top' => $cTop], true));
check($status === 200 && partOf($check, 'top')['action'] === 'replace' && partOf($check, 'top')['confirm'] === true && partOf($check, 'top')['now'] === ['state' => 'draft', 'revision' => 2], 'a top page someone wrote in: to replace when the admin says so: ' . json_encode($check['parts'] ?? $check));
[$status, $refused] = $post($tpC, $sendSources(['top' => $cTop], false, ['expected' => ['top' => 2]]));
check($status === 409 && $refused['reason'] === 'import-confirm' && str_contains($refused['message'], 'トップページ') && $row($dbC, 'top')['draft_source'] === "<Text>手で直したトップ</Text>\n", 'not confirmed: 409, nothing written: ' . json_encode($refused, JSON_UNESCAPED_UNICODE));
[$status, $busy] = $post($tpC, $sendSources(['top' => $cTop], false, ['expected' => ['top' => 1], 'confirm' => ['top']]));
check($status === 409 && $busy['reason'] === 'import-busy' && str_contains($busy['message'], 'トップページ'), 'a revision the check did not see: 409 import-busy');
[$status, $done] = $post($tpC, $sendSources(['top' => $cTop], false, ['expected' => ['top' => 2], 'confirm' => ['top']]));
check($status === 200 && $row($dbC, 'top')['draft_source'] === $cTop && (int) $dbC->query("SELECT COUNT(*) FROM versions WHERE page = 'top' AND kind = 'import'")->fetchColumn() === 2, 'confirmed: replaced, the written draft kept too');
// What a draft may not be saved with is not written; the rest is.
[$status, $a] = $post($tpC, $sendSources(['header' => "<Section>\n  <Text>閉じていない\n</Section>\n", 'footer' => $trial . "<Section>\n  <PostTitle />\n</Section>\n", 'top' => $cTop . "<Text>足した</Text>\n"], true));
check($status === 200 && array_column($a['parts'], 'action') === ['refused', 'refused', 'replace'] && partOf($a, 'header')['reason'] === 'invalid' && str_contains(partOf($a, 'header')['message'], 'ヘッダー') && str_contains(partOf($a, 'footer')['message'], 'template-only') && $a['counts']['write'] === 1, 'a source that does not parse, a part of a layout only: not written, said; the top page is: ' . json_encode(array_column($a['parts'], 'message'), JSON_UNESCAPED_UNICODE));
// Parts the conversion never makes (the review of E3a, I2): not written, said. Published they would be
// made harmless, but a classic theme's drafts are only what the conversion writes.
[$status, $a] = $post($tpC, $sendSources([
    'header' => $trial . "<Section>\n  <Html><b>x</b></Html>\n</Section>\n",
    'footer' => $trial . "<Section>\n  <Embed src=\"/m.html\" title=\"地図\" />\n</Section>\n",
    'top' => $trial . "<Section>\n  <Form name=\"contact\">\n    <Field type=\"text\" name=\"name\" label=\"お名前\" />\n    <Submit>送信</Submit>\n  </Form>\n</Section>\n",
], true));
check($status === 200 && array_column($a['parts'], 'action') === ['refused', 'refused', 'refused'] && array_column($a['parts'], 'reason') === ['unexpected', 'unexpected', 'unexpected'] && str_contains(partOf($a, 'header')['message'], 'Html') && str_ends_with(partOf($a, 'top')['message'], '。') && $a['counts']['write'] === 0, 'Html, Embed and Form in a classic theme\'s drafts: refused, said: ' . json_encode(array_column($a['parts'], 'message') ?: $a, JSON_UNESCAPED_UNICODE));
$allowedC = (new ReflectionClassConstant(WpThemeParts::class, 'SOURCE_COMPONENTS'))->getValue();
check(array_intersect(['Html', 'Embed', 'Form', 'Field', 'Submit', 'Part', 'Content'], $allowedC) === [] && in_array('Nav', $allowedC, true) && in_array('RecentPosts', $allowedC, true), 'the parts taken: those the conversion makes (classic-import-core.test.mjs holds every sample\'s to them)');
// The shape asked for.
foreach ([
    'no sources' => ['sources' => [], 'dryRun' => true],
    'a list' => ['sources' => [$cHeader], 'dryRun' => true],
    'an unknown area' => ['sources' => ['sidebar' => $cHeader], 'dryRun' => true],
    'a number' => ['sources' => ['header' => 1], 'dryRun' => true],
    'files too' => ['sources' => ['header' => $cHeader], 'files' => [], 'dryRun' => true],
    'no dryRun' => ['sources' => ['header' => $cHeader]],
] as $what => $bad) {
    [$status, $a] = $post($tpC, json_encode($bad, JSON_UNESCAPED_UNICODE));
    check($status === 400 && $a['reason'] === 'bad-request', "{$what}: 400 ({$status})");
}
[$status, $a] = $post($tpC, $sendSources(['header' => $cHeader . "<Text>2</Text>\n"], false, ['expected' => [], 'confirm' => [Site::HEADER]]));
check($status === 409 && $a['reason'] === 'import-busy' && $row($dbC, Site::HEADER)['draft_source'] === $cHeader, 'a part to write that the check did not say: 409, nothing written');
// The kinds of site: a blog alone has no top page; a site without its top page yet gets it made.
[$dbB, , , $tpB] = $cafe('classic-blog', ['site' => false, 'pages' => []]);
[$status, $a] = $post($tpB, $sendSources(['header' => $cHeader, 'top' => $cTop], true));
check($status === 200 && array_column($a['parts'], 'action') === ['create', 'refused'] && partOf($a, 'top')['reason'] === 'no-top' && str_ends_with(partOf($a, 'top')['message'], '。') && $a['counts']['write'] === 1, 'a blog alone: no top page: ' . json_encode(partOf($a, 'top'), JSON_UNESCAPED_UNICODE));
[$dbD, $apiD, , $tpD] = $cafe('classic-no-top', ['pages' => [['about-index', 'about/index.html', '店について']]]);
[$status, $a] = $post($tpD, $sendSources(['top' => $cTop], true));
[$status2] = $post($tpD, $sendSources(['top' => $cTop], false, ['expected' => ['top' => null]]));
[$status3, $opened] = $apiD->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>x</Text>\n"]), $json);
check($status === 200 && partOf($a, 'top')['action'] === 'create' && $status2 === 200 && $status3 === 200 && $opened['draft']['source'] === $cTop && ($opened['meta']['title'] ?? null) === 'トップページ' && ($opened['meta']['path'] ?? null) === 'index.html', 'no top page yet: made, and the editor opens it with the title and path of the top page: ' . json_encode($opened['meta'] ?? $opened, JSON_UNESCAPED_UNICODE));
[$dbE, , , $tpE] = $cafe('classic-edition', ['edition' => ['id' => '2026', 'label' => '2026', 'state' => 'live'], 'pages' => []]);
[$status, $a] = $post($tpE, $sendSources(['header' => $cHeader], true));
check($status === 409 && $a['reason'] === 'import-site', 'an edition: refused (409)');

// ------------------------------------------------- part 11: a classic theme's layouts and sidebars (classic-theme-import.md §3.7, E3b)

// The layouts (part-post…) and the sidebars (parts people make, with their names to show) as the
// header is: checked as a draft saved from the editor (a layout to its kind's rules), written all or
// none, never published; a sidebar named as loadPart names it.
$lPost = $trial . "<Section width=\"narrow\">\n  <PostDate />\n  <PostTitle />\n</Section>\n<Content />\n";
$lPosts = $trial . "<Section width=\"narrow\">\n  <ListTitle />\n  <PostList view=\"rows\" thumb=\"none\" />\n</Section>\n";
$lPage = $trial . "<Grid columns=\"2\" sizes=\"3-1\">\n  <Stack>\n    <Content />\n  </Stack>\n  <Aside>\n    <Part name=\"sidebar\" />\n  </Aside>\n</Grid>\n";
$lFront = $trial . "<Section>\n  <Text>合成の商店へようこそ</Text>\n</Section>\n<Content />\n";
$sSide = $trial . "<Section padding=\"sm\">\n  <Text><Strong>最近の投稿</Strong></Text>\n  <RecentPosts view=\"titles\" count=\"5\" />\n</Section>\n";
$allL = ['post' => $lPost, 'posts' => $lPosts, 'page' => $lPage, 'front' => $lFront, 'parts' => [['name' => 'sidebar', 'label' => 'サイドバー', 'source' => $sSide]]];
$reasons = static fn (array $a): array => array_map(static fn (array $p): ?string => $p['reason'] ?? null, $a['parts'] ?? []);
[$dbL, $apiL, $dirL, $tpL] = $cafe('classic-layouts');
[$status, $a] = $post($tpL, $sendSources($allL, true));
check($status === 200 && array_column($a['parts'], 'id') === ['part-post', 'part-posts', 'part-page', 'part-front', 'part-sidebar'] && array_column($a['parts'], 'action') === ['create', 'create', 'create', 'create', 'create'] && partOf($a, 'part')['label'] === 'サイドバー' && $a['counts']['write'] === 5 && $row($dbL, 'part-post') === null, 'the check: four layouts and a sidebar to make, nothing written: ' . json_encode($a['parts'] ?? $a, JSON_UNESCAPED_UNICODE));
$expectedL = ['part-post' => null, 'part-posts' => null, 'part-page' => null, 'part-front' => null, 'part-sidebar' => null];
// All or none: one revision the check did not see, and nothing is written.
[$status, $busy] = $post($tpL, $sendSources($allL, false, ['expected' => ['part-sidebar' => 3] + $expectedL]));
check($status === 409 && $busy['reason'] === 'import-busy' && str_contains($busy['message'], '共通パーツ「サイドバー」') && $row($dbL, 'part-post') === null && $row($dbL, 'part-sidebar') === null, 'one part changed since the check: 409, no layout written either: ' . json_encode($busy, JSON_UNESCAPED_UNICODE));
$clock += 60_000;
[$status, $done] = $post($tpL, $sendSources($allL, false, ['expected' => $expectedL]));
check($status === 200 && count($done['written'] ?? []) === 5 && $row($dbL, 'part-page')['draft_source'] === $lPage && $row($dbL, 'part-sidebar')['draft_source'] === $sSide && $row($dbL, 'part-post')['published'] === null && $filesIn($dirL) === [], 'written as drafts, never published, no file of the site: ' . json_encode($done['written'] ?? $done, JSON_UNESCAPED_UNICODE));
[, $listed] = $apiL->handle('GET', '/api/pages', '', []);
$up = array_column($listed['userParts'] ?? [], null, 'name');
check(($up['sidebar']['label'] ?? null) === 'サイドバー' && ($up['sidebar']['published'] ?? null) === false && array_column($listed['layouts'] ?? [], 'id') === ['part-front', 'part-page', 'part-post', 'part-posts'], 'the sidebar listed with its name to show, the layouts listed: ' . json_encode([$listed['userParts'] ?? null, array_column($listed['layouts'] ?? [], 'id')], JSON_UNESCAPED_UNICODE));
// Published as the editor publishes them, the part first: the page in its layout, the sidebar in it.
[$s0] = $apiL->handle('POST', '/api/pages/about-index/publish', json_encode(['revision' => 0]), $json);
$before = (string) @file_get_contents($dirL . '/about/index.html');
[$s1] = $apiL->handle('POST', '/api/pages/part-sidebar/publish', json_encode(['revision' => 0]), $json);
[$s2] = $apiL->handle('POST', '/api/pages/part-page/publish', json_encode(['revision' => 0]), $json);
$pageFile = (string) @file_get_contents($dirL . '/about/index.html');
check($s0 === 200 && $s1 === 200 && $s2 === 200 && !str_contains($before, '最近の投稿') && str_contains($pageFile, '最近の投稿') && str_contains($pageFile, '本文'), "published, the part first: the page now in its layout, with the sidebar ({$s0} {$s1} {$s2})");
// The same again: nothing to write. Someone writes in the sidebar: replaced only when the admin says so.
[$status, $again] = $post($tpL, $sendSources($allL, true));
check($status === 200 && array_unique(array_column($again['parts'], 'action')) === ['same'] && $again['counts']['write'] === 0, 'the same again: nothing to write');
[$status] = $apiL->handle('POST', '/api/pages/part-sidebar/draft', json_encode(['source' => "<Text>手で直したサイドバー</Text>\n", 'baseRevision' => 0], JSON_UNESCAPED_UNICODE), $json);
[$status, $check] = $post($tpL, $sendSources(['parts' => $allL['parts']], true));
check($status === 200 && partOf($check, 'part')['action'] === 'replace' && partOf($check, 'part')['confirm'] === true, 'a sidebar someone wrote in: replaced only when the admin says so');
[$status, $refused] = $post($tpL, $sendSources(['parts' => $allL['parts']], false, ['expected' => ['part-sidebar' => partOf($check, 'part')['now']['revision']]]));
check($status === 409 && $refused['reason'] === 'import-confirm' && str_contains($refused['message'], '共通パーツ「サイドバー」'), 'not confirmed: 409: ' . json_encode($refused, JSON_UNESCAPED_UNICODE));
// What a layout or a sidebar may not be: not written, said; the rest is.
[$status, $a] = $post($tpL, $sendSources([
    'post' => $trial . "<Section>\n  <PostDate />\n</Section>\n",
    'posts' => $trial . "<Section>\n  <Html><b>x</b></Html>\n</Section>\n<PostList view=\"rows\" thumb=\"none\" />\n",
    'parts' => [
        ['name' => 'header', 'label' => 'ヘッダー', 'source' => $sSide],
        ['name' => 'side2', 'label' => str_repeat('長', 41), 'source' => $sSide],
        ['name' => 'side3', 'label' => '横', 'source' => $trial . "<Content />\n"],
        ['name' => 'side4', 'label' => '横 4', 'source' => $sSide],
    ],
], true));
check($status === 200 && array_column($a['parts'], 'action') === ['refused', 'refused', 'refused', 'refused', 'refused', 'create'] && $reasons($a) === ['invalid', 'unexpected', 'part-name', 'invalid-label', 'invalid', null] && str_contains($a['parts'][0]['message'], 'template-missing'), 'a layout without its Content, Html in a layout, a name of the site\'s own, a name to show too long, a layout\'s part in a sidebar: refused, said; the next sidebar is made: ' . json_encode(array_column($a['parts'], 'message'), JSON_UNESCAPED_UNICODE));
foreach ([
    'parts not a list' => ['parts' => ['sidebar' => $sSide]],
    'a part without its name to show' => ['parts' => [['name' => 'x', 'source' => $sSide]]],
    'a part twice' => ['parts' => [['name' => 'x', 'label' => 'x', 'source' => $sSide], ['name' => 'x', 'label' => 'y', 'source' => $sSide]]],
    'eleven parts' => ['parts' => array_map(static fn (int $i): array => ['name' => "s{$i}", 'label' => 's', 'source' => $sSide], range(1, 11))],
] as $what => $bad) {
    [$status, $a] = $post($tpL, $sendSources($bad, true));
    check($status === 400 && $a['reason'] === 'bad-request', "{$what}: 400 ({$status})");
}
// The kinds of site: without a blog, no post's or list's layout; a blog alone takes no layout nor part.
[$dbN, , , $tpN] = $cafe('classic-layouts-no-blog', ['blog' => false]);
[$status, $a] = $post($tpN, $sendSources(['post' => $lPost, 'posts' => $lPosts, 'page' => $lPage, 'parts' => $allL['parts']], true));
check($status === 200 && array_column($a['parts'], 'action') === ['refused', 'refused', 'create', 'create'] && $reasons($a) === ['no-layout', 'no-layout', null, null] && str_contains($a['parts'][0]['message'], 'レイアウト（記事）'), 'a site without a blog: no layout of the posts: ' . json_encode(array_column($a['parts'], 'message'), JSON_UNESCAPED_UNICODE));
[$dbBL, , , $tpBL] = $cafe('classic-layouts-blog-only', ['site' => false, 'pages' => []]);
[$status, $a] = $post($tpBL, $sendSources(['header' => $cHeader, 'post' => $lPost, 'page' => $lPage, 'parts' => $allL['parts']], true));
check($status === 200 && array_column($a['parts'], 'action') === ['create', 'refused', 'refused', 'refused'] && $reasons($a) === [null, 'no-layout', 'no-layout', 'no-parts'] && $a['counts']['write'] === 1, 'a blog alone: the header only; no layout, no part people make: ' . json_encode(array_column($a['parts'], 'message'), JSON_UNESCAPED_UNICODE));
[$status] = $post($tpBL, $sendSources(['parts' => $allL['parts']], false, ['expected' => ['part-sidebar' => null]]));
check($row($dbBL, 'part-sidebar') === null, 'and nothing of it written (' . $status . ')');

// ------------------------------------------------- part 12: the review of E3b (2026-12-12)

[$dbR, $apiR, , $tpR] = $cafe('classic-layouts-review');
$side = static fn (string $name, string $label = 'サイドバー', ?string $source = null): array => ['name' => $name, 'label' => $label, 'source' => $source ?? $sSide];
// L-1: a sidebar's name to show holds to a plugin's words (Plugins::wordsProblem), and the brackets the
// screen puts it in (「…」) are not in it: none of these is written, each said.
$badLabels = ["\u{202E}ーバドイサ", "サ\u{200B}イド", "\u{0085}x", "サイド\u{2028}バー", "\u{2066}x\u{2069}", "\u{FEFF}", "」を置き換えます「", "\u{3000}"];
[$status, $a] = $post($tpR, $sendSources(['parts' => array_map(static fn (int $i): array => $side("s{$i}", $badLabels[$i]), array_keys($badLabels))], true));
check($status === 200 && array_unique(array_column($a['parts'], 'action')) === ['refused'] && array_unique($reasons($a)) === ['invalid-label'] && $a['counts']['write'] === 0, 'L-1: a name to show that turns, hides or brackets words: refused: ' . json_encode([array_column($a['parts'], 'action'), $reasons($a)]));
[$status, $a] = $post($tpR, $sendSources(['parts' => [$side('ok', 'ウィジェット 1（右）')]], true));
check($status === 200 && partOf($a, 'part')['action'] === 'create', 'L-1: a plain name to show is taken');
// L-2: a part people made, never saved since (made with its words, as 「共通パーツとして保存…」 makes
// one): replaced only when the admin says so, as one someone wrote in.
$apiR->handle('POST', '/api/pages/part-cta/load', json_encode(['initialSource' => "<Section>\n  <Text>人が作ったパーツ</Text>\n</Section>\n", 'meta' => ['label' => '人の CTA']], JSON_UNESCAPED_UNICODE), $json);
[$status, $a] = $post($tpR, $sendSources(['parts' => [$side('cta')]], true));
$cta = partOf($a, 'part');
check($status === 200 && $cta['action'] === 'replace' && $cta['now']['state'] === 'untouched' && $cta['confirm'] === true, 'L-2: a part never saved since it was made: replaced only when confirmed: ' . json_encode($cta, JSON_UNESCAPED_UNICODE));
[$status, $a] = $post($tpR, $sendSources(['parts' => [$side('cta')]], false, ['expected' => ['part-cta' => 0]]));
check($status === 409 && $a['reason'] === 'import-confirm' && $row($dbR, 'part-cta')['draft_source'] === "<Section>\n  <Text>人が作ったパーツ</Text>\n</Section>\n", 'L-2: not confirmed: 409, the part as it was');
// Information: a layout naming a sidebar this request's check refuses is not written alone (it could
// not be published), said.
$lSide = $trial . "<Grid columns=\"2\" sizes=\"3-1\">\n  <Stack>\n    <PostList view=\"rows\" thumb=\"none\" />\n  </Stack>\n  <Aside aria-label=\"サイドバー\">\n    <Part name=\"side-x\" />\n  </Aside>\n</Grid>\n";
[$status, $a] = $post($tpR, $sendSources(['posts' => $lSide, 'parts' => [$side('side-x', '')]], true));
check($status === 200 && array_column($a['parts'], 'action') === ['refused', 'refused'] && $reasons($a) === ['part-refused', 'invalid-label'] && str_contains($a['parts'][0]['message'], '共通パーツ「」') === false && str_contains($a['parts'][0]['message'], 'side-x'), 'a layout naming a sidebar refused in the same request: refused too: ' . json_encode(array_column($a['parts'], 'message'), JSON_UNESCAPED_UNICODE));
[$status, $a] = $post($tpR, $sendSources(['posts' => $lSide, 'parts' => [$side('side-x', '')]], false, ['expected' => ['part-posts' => null]]));
check($row($dbR, 'part-posts') === null && $row($dbR, 'part-side-x') === null, 'and neither is written (' . $status . ')');
// Information: what the conversion never writes in a sidebar or a layout: a slot (a page fills none of
// a sidebar's), a picture of another host (the converter writes the placeholder), words that turn or
// hide the words around them in a name read aloud.
foreach ([
    'a slot' => ['parts' => [$side('s-slot', 'x', "<Text slot=\"a\">x</Text>\n")]],
    'a picture of another host' => ['parts' => [$side('s-img', 'x', "<Image src=\"https://127.0.0.1:8799/x.png\" alt=\"\" />\n")]],
    'a picture from the root of another host' => ['parts' => [$side('s-img2', 'x', "<Image src=\"//127.0.0.1:8799/x.png\" alt=\"\" />\n")]],
    'an Aside named with a turn of the words' => ['posts' => str_replace('aria-label="サイドバー"', "aria-label=\"\u{202E}ーバドイサ\"", $lSide), 'parts' => [$side('side-x')]],
] as $what => $sources) {
    [$status, $a] = $post($tpR, $sendSources($sources, true));
    check($status === 200 && $a['parts'][0]['action'] === 'refused' && $a['parts'][0]['reason'] === 'unexpected', "{$what}: refused (unexpected): " . json_encode($a['parts'][0] ?? $a, JSON_UNESCAPED_UNICODE));
}
[$status, $a] = $post($tpR, $sendSources(['parts' => [$side('s-ph', 'x', "<Image src=\"sample/photo.svg\" alt=\"\" />\n")]], true));
check($status === 200 && partOf($a, 'part')['action'] === 'create', 'the placeholder picture (this site\'s) is taken: ' . json_encode(partOf($a, 'part'), JSON_UNESCAPED_UNICODE));

// The third review (L7): every sentence the screen shows from here ends with 「。」, as its own do
// (wording.md §3.6): why a part is not made, the notes of a theme, the refusals.
$saidL7 = [];
foreach ((new ReflectionClassConstant(WpThemeParts::class, 'REFUSED'))->getValue() as $k => $m) {
    $saidL7["refused {$k}"] = Words::in('ja')->t($m);
}
foreach (WpContent::MESSAGES as $k => $m) {
    if (str_starts_with($k, 'theme-')) {
        $saidL7["note {$k}"] = Words::in('ja')->t($m);
    }
}
$tableL7 = array_filter(json_decode((string) file_get_contents(__DIR__ . '/words/ja/import-theme.json'), true), static fn (string $k): bool => str_starts_with($k, 'import-theme.refused.') || str_starts_with($k, 'import-theme.file.'), ARRAY_FILTER_USE_KEY);
foreach ($tableL7 as $k => $m) {
    $saidL7["refusal {$k}"] = $m;
}
$refusedFor = new ReflectionMethod(WpThemeParts::class, 'refusedFor');
$saidL7['an edition'] = (string) $refusedFor->invoke(null, ['edition' => true, 'site' => true, 'blog' => true]);
$saidL7['no kind of site'] = (string) $refusedFor->invoke(null, ['edition' => false, 'site' => false, 'blog' => false]);
$saidL7['too large'] = (string) (new ReflectionMethod(WpThemeParts::class, 'tooLarge'))->invoke(null, 4_000_000);
$openL7 = array_filter($saidL7, static fn (string $m): bool => !str_ends_with($m, '。'));
check(count($tableL7) > 40 && $openL7 === [], 'every sentence the screen shows ends with 「。」 (' . count($saidL7) . ' of them): ' . json_encode(array_slice($openL7, 0, 4), JSON_UNESCAPED_UNICODE));

// ------------------------------------------------------------ a block theme's templates (theme-import.md §12)

// The theme's folder as the screen sends it: each file with its folder (fixtures/wp-block-theme/, written
// by hand after Twenty Twenty-Four's and Twenty Twenty-Five's ways, from memory; none is a real one).
$blockDir = __DIR__ . '/fixtures/wp-block-theme';
$blockFiles = static function (array $only = []) use ($blockDir): array {
    $out = [];
    foreach (['parts', 'templates', 'patterns'] as $folder) {
        foreach (glob("{$blockDir}/{$folder}/*") ?: [] as $path) {
            $name = $folder . '/' . basename($path);
            if ($only === [] || in_array($name, $only, true)) {
                $out[] = ['name' => $name, 'text' => (string) file_get_contents($path)];
            }
        }
    }
    return $out;
};
$expectedOf = static function (array $report): array {
    $out = [];
    foreach ($report['parts'] as $p) {
        if (in_array($p['action'], ['create', 'replace'], true)) {
            $out[$p['id']] = $p['now']['revision'] ?? null;
        }
    }
    return $out;
};
$postLayout = <<<'WGE'
<Grid columns="2" gap="lg" sizes="2-1">
  <Stack gap="md">
    <PostTitle />
    <Stack direction="horizontal" align="center">
      <PostDate />
      <PostTerms kind="categories" />
      <PostTerms kind="tags" />
    </Stack>
    <Content />
    <PostPager />
  </Stack>
  <Aside aria-label="サイドバー">
    <Part name="sidebar" />
  </Aside>
</Grid>

WGE;
$postsLayout = "<Section>\n  <ListTitle />\n  <PostList view=\"cards\" columns=\"3\" thumb=\"top\" />\n</Section>\n";
$frontLayout = <<<'WGE'
<Section width="narrow">
  <Heading level="2">ようこそ、合成の本屋へ</Heading>
  <Text>小さな町の本屋です。</Text>
  <Stack direction="horizontal" gap="sm">
    <Button href="/contact.html">お問い合わせ</Button>
  </Stack>
</Section>
<Content />
<Section width="narrow">
  <Heading level="2">最近の記事</Heading>
  <RecentPosts view="cards" columns="3" thumb="top" count="3" />
</Section>

WGE;
$sidebarPart = "<Stack gap=\"lg\">\n  <Heading level=\"3\">最近の投稿</Heading>\n  <RecentPosts view=\"titles\" count=\"4\" />\n  <Heading level=\"3\">カテゴリー</Heading>\n  <TermList kind=\"categories\" />\n</Stack>\n";

[$dbB, $apiB, , $tpB] = $cafe('block', ['siteName' => '合成の本屋']);
[$status, $b] = $post($tpB, $send($blockFiles(), true));
check($status === 200 && $b['assign'] === ['header' => 'parts/header.html', 'footer' => 'parts/footer.html', 'post' => 'templates/single.html', 'posts' => 'templates/home.html', 'page' => 'templates/page.html', 'front' => 'templates/front-page.html'], 'templates: each layout of the first template there (single, home, page, front-page): ' . json_encode($b['assign'] ?? $b, JSON_UNESCAPED_UNICODE));
check(array_column(array_values(array_filter($b['files'], static fn (array $f): bool => $f['kind'] === 'template')), 'name') === ['templates/404.html', 'templates/front-page.html', 'templates/home.html', 'templates/index.html', 'templates/page.html', 'templates/single.html'], 'templates: read by their folder, each named with it');
check(array_column($b['parts'], 'area') === ['header', 'footer', 'post', 'posts', 'page', 'front', 'part'], 'templates: the parts, then the layouts, then the sidebar: ' . json_encode(array_column($b['parts'], 'area')));
check((partOf($b, 'post')['source'] ?? null) === $postLayout && partOf($b, 'post')['action'] === 'create' && kindsOf(partOf($b, 'post')) === ['dynamic'] && array_column(partOf($b, 'post')['notes'], 'detail') === ['core/post-featured-image', 'core/comments-title'], 'the post\'s layout: two columns (2:1) of its title, date, terms, text and pager, and its sidebar; the picture and comments said: ' . (partOf($b, 'post')['source'] ?? json_encode(partOf($b, 'post'), JSON_UNESCAPED_UNICODE)));
check((partOf($b, 'posts')['source'] ?? null) === $postsLayout && kindsOf(partOf($b, 'posts')) === ['theme-post-template'], 'the list\'s layout: its title and its posts as cards of three, the post template said once: ' . (partOf($b, 'posts')['source'] ?? ''));
check(partOf($b, 'page')['action'] === 'refused' && partOf($b, 'page')['reason'] === 'plain' && str_contains(partOf($b, 'page')['message'], '本文だけ') && kindsOf(partOf($b, 'page')) === ['theme-page-title'] && !isset(partOf($b, 'page')['source']), 'the page\'s template of its title and text alone: not made, said (the title is the page\'s own heading): ' . json_encode(partOf($b, 'page'), JSON_UNESCAPED_UNICODE));
check((partOf($b, 'front')['source'] ?? null) === $frontLayout && kindsOf(partOf($b, 'front')) === ['theme-color', 'heading1', 'theme-post-template', 'dynamic'], 'the top page\'s layout: the pattern\'s words, the page\'s text, the newest posts; the ground, the heading 1, the search said: ' . (partOf($b, 'front')['source'] ?? '') . json_encode(kindsOf(partOf($b, 'front'))));
$sideB = partOf($b, 'part');
check(($sideB['source'] ?? null) === $sidebarPart && $sideB['id'] === 'part-sidebar' && $sideB['name'] === 'sidebar' && $sideB['label'] === 'サイドバー' && $sideB['file'] === 'parts/sidebar.html' && $sideB['action'] === 'create' && $sideB['confirm'] === false, 'the sidebar: a part people make of its own, its newest posts and categories: ' . json_encode($sideB, JSON_UNESCAPED_UNICODE));
check($b['counts']['write'] === 6 && $row($dbB, 'part-post') === null && $row($dbB, 'part-sidebar') === null, 'templates: the check writes nothing');
// Written: all six drafts, none published; each layout holds a page's body as the server puts it in.
[$status, $w] = $post($tpB, $send($blockFiles(), false, ['expected' => $expectedOf($b), 'confirm' => []]));
$writtenIds = array_column($w['written'] ?? [], 'id');
sort($writtenIds);
check($status === 200 && $writtenIds === ['part-footer', 'part-front', 'part-header', 'part-post', 'part-posts', 'part-sidebar'], 'templates written: the header, footer, three layouts and the sidebar: ' . json_encode($w, JSON_UNESCAPED_UNICODE));
check(($row($dbB, 'part-post')['draft_source'] ?? null) === $postLayout && $row($dbB, 'part-post')['published'] === null && ($row($dbB, 'part-sidebar')['draft_source'] ?? null) === $sidebarPart && $row($dbB, 'part-page') === null, 'templates written as drafts, never published; no page layout');
$templatesB = new WebGenEngine\Source\Templates($format);
foreach (['post' => 'part-post', 'posts' => 'part-posts', 'front' => 'part-front'] as $kindB => $idB) {
    $docB = $format->parse((string) ($row($dbB, $idB)['draft_source'] ?? ''));
    $bodyB = $kindB === 'posts' ? null : $format->parse("<Section width=\"narrow\">\n  <Text>ページの本文</Text>\n</Section>\n");
    $wholeB = $format->serializeCanonical($templatesB->expandTemplate($docB, $bodyB));
    check($templatesB->templateProblem($docB, $kindB) === null && ($kindB === 'posts' || substr_count($wholeB, 'ページの本文') === 1), "the {$kindB} layout holds a page's body as the server puts it in: " . $wholeB);
}
// What a header's and footer's files alone are told is as before: no layout, nothing of templates.
[$status, $hf] = $post($tpB, $send($blockFiles(['parts/header.html', 'parts/footer.html']), true));
check($status === 200 && array_keys($hf['assign']) === ['header', 'footer'] && array_column($hf['parts'], 'area') === ['header', 'footer'], 'a header\'s and footer\'s files alone: told of them only, as before');
// A file in no folder is a part, as before; one in another folder is not read.
[$status, $fo] = $post($tpB, $send([['name' => 'single.html', 'text' => (string) file_get_contents($blockDir . '/templates/single.html')], ['name' => 'other/x.html', 'text' => '<p>x</p>'], ['name' => 'Block-Templates/Page.html', 'text' => '<!-- wp:post-content /-->']], true));
check($status === 200 && array_column($fo['files'], 'kind') === ['part', 'ignored', 'template'] && $fo['files'][2]['name'] === 'block-templates/Page.html', 'the folders: none a part, another not read, block-templates/ a template: ' . json_encode($fo['files'] ?? $fo, JSON_UNESCAPED_UNICODE));

// The template blocks are a layout's alone: a header's part and an export's page say them as before.
$layoutBlocks = "<!-- wp:post-title /-->\n<!-- wp:post-content /-->\n<!-- wp:query {\"query\":{\"inherit\":true}} --><div class=\"wp-block-query\"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->\n<!-- wp:paragraph --><p>ここまで</p><!-- /wp:paragraph -->";
[$status, $hd] = $post($tpB, $send([$text('header.html', $layoutBlocks)], true));
$hdPart = partOf($hd, 'header');
// (The query's own HTML stays: its post template's title is said in it.)
check(array_column($hdPart['notes'] ?? [], 'detail') === ['core/post-title', 'core/post-content', 'core/post-title'] && !preg_match('/<(Content|PostTitle|PostList|RecentPosts)\b/', $hdPart['source'] ?? ''), 'a header\'s template blocks: said as WordPress\'s own blocks, as before: ' . json_encode($hdPart, JSON_UNESCAPED_UNICODE));
$exportB = new WpContent($format, WpContent::sanitizerFor($format), [], [], static fn (string $u): ?string => null, ['old.example.com'], 'https://old.example.com', 6553);
$pageB = $exportB->page('記事', $layoutBlocks, 'narrow', null, 'https://old.example.com/p/', 1);
check(array_values(array_column(array_filter($pageB['notes'], static fn (array $n): bool => $n['kind'] === 'dynamic'), 'detail')) === ['core/post-title', 'core/post-content', 'core/post-title'] && !preg_match('/<(Content|PostTitle|PostList)\b/', $pageB['source']), 'an export\'s page: the template blocks said, as before: ' . json_encode(array_column($pageB['notes'], 'kind')));

// The site editor's changes (from the export, edited: true) come before the theme's files of their names.
$editedFooter = ['name' => 'parts/footer.html', 'text' => "<!-- wp:paragraph --><p>サイトエディターで変更したフッター</p><!-- /wp:paragraph -->", 'edited' => true];
$editedPage = ['name' => 'templates/page.html', 'text' => "<!-- wp:post-content /-->\n<!-- wp:paragraph --><p>ページの下の案内</p><!-- /wp:paragraph -->", 'edited' => true];
[$status, $ed] = $post($tpB, $send([...$blockFiles(), $editedFooter, $editedPage], true));
$theirs = array_values(array_filter($ed['files'] ?? [], static fn (array $f): bool => in_array($f['name'], ['parts/footer.html', 'templates/page.html'], true)));
check($status === 200 && str_contains(partOf($ed, 'footer')['source'] ?? '', 'サイトエディターで変更したフッター') && (partOf($ed, 'page')['source'] ?? null) === "<Content />\n<Section width=\"narrow\">\n  <Text>ページの下の案内</Text>\n</Section>\n", 'the site editor\'s footer and page template are used: ' . json_encode([partOf($ed, 'footer')['source'] ?? null, partOf($ed, 'page')], JSON_UNESCAPED_UNICODE));
check(array_map(static fn (array $f): string => $f['kind'] . (($f['edited'] ?? false) ? '+edited' : '') . ':' . ($f['reason'] ?? ''), $theirs) === ['part+edited:', 'template+edited:', 'ignored:サイトエディターで変更した同じ名前のパーツを使います。', 'ignored:サイトエディターで変更した同じ名前のテンプレートを使います。'], 'the theme\'s files of those names are not used, said: ' . json_encode($theirs, JSON_UNESCAPED_UNICODE));
foreach (['no folder' => ['name' => 'footer.html', 'text' => 'x', 'edited' => true], 'a pattern' => ['name' => 'patterns/x.php', 'text' => 'x', 'edited' => true]] as $whatB => $fileB) {
    [$status, $ig] = $post($tpB, $send([...$blockFiles(['parts/header.html']), $fileB], true));
    $igOne = array_values(array_filter($ig['files'] ?? [], static fn (array $f): bool => $f['name'] === $fileB['name']));
    check($status === 200 && array_column($igOne, 'kind') === ['ignored'], "the site editor's file with {$whatB}: not read " . json_encode($ig['files'] ?? $ig, JSON_UNESCAPED_UNICODE));
}
[$status] = $post($tpB, $send([['name' => 'parts/footer.html', 'text' => 'x', 'edited' => 'yes']], true));
check($status === 400, 'edited not true or false: 400');

// Chosen again: the list of the index (rows), no top page's layout; a template that is not one: 422.
[$status, $as] = $post($tpB, $send($blockFiles(), true, ['assign' => ['header' => 'parts/header.html', 'footer' => 'parts/footer.html', 'posts' => 'templates/index.html', 'front' => null]]));
check($status === 200 && (partOf($as, 'posts')['source'] ?? null) === "<Section>\n  <PostList view=\"rows\" thumb=\"none\" />\n</Section>\n" && partOf($as, 'front')['action'] === 'none' && $as['assign']['post'] === 'templates/single.html', 'chosen again: the index\'s rows; the top page\'s none; the post\'s as before: ' . json_encode([partOf($as, 'posts')['source'] ?? null, $as['assign'] ?? $as], JSON_UNESCAPED_UNICODE));
foreach (['templates/nope.html', 'parts/header.html', 3] as $badB) {
    [$status] = $post($tpB, $send($blockFiles(), true, ['assign' => ['header' => null, 'footer' => null, 'post' => $badB]]));
    check($status === 422, 'a post\'s layout of no template chosen: 422 (' . json_encode($badB) . ')');
}

// Kinds of site: a blog alone takes no layout (as a classic theme's); pages alone none of a blog's, and
// no list of posts (said where it stood).
[, , , $tpBlog] = $cafe('block-blog', ['site' => false]);
[$status, $bl] = $post($tpBlog, $send($blockFiles(), true));
check($status === 200 && array_values(array_unique(array_column(array_filter($bl['parts'] ?? [], static fn (array $p): bool => in_array($p['area'], ['post', 'posts', 'page', 'front'], true)), 'reason'))) === ['no-layout'], 'a blog alone: no layout made (no-layout)');
[, , , $tpPages] = $cafe('block-pages', ['blog' => false]);
[$status, $pg] = $post($tpPages, $send($blockFiles(), true));
check($status === 200 && partOf($pg, 'post')['reason'] === 'no-layout' && partOf($pg, 'posts')['reason'] === 'no-layout' && !str_contains(partOf($pg, 'front')['source'] ?? 'RecentPosts', 'RecentPosts') && in_array('core/query', array_column(partOf($pg, 'front')['notes'] ?? [], 'detail'), true), 'pages alone: no post\'s or list\'s layout, the top page\'s newest posts said: ' . (partOf($pg, 'front')['source'] ?? ''));

// Hostile templates: a thousand texts, attributes of the wrong kind or out of range, lists in lists, a
// sidebar of another name, one that puts in itself, too many patterns, custom HTML, a script's link.
$one = static fn (string $name, string $markup, array $more = []): array => [...$blockFiles(['parts/header.html', 'parts/footer.html', 'parts/sidebar.html']), ['name' => $name, 'text' => $markup], ...$more];
[$status, $h1] = $post($tpB, $send($one('templates/single.html', str_repeat("<!-- wp:post-content /-->\n", 1000)), true));
$h1p = partOf($h1, 'post');
check($status === 200 && ($h1p['source'] ?? null) === "<Section width=\"narrow\">\n  <PostTitle />\n</Section>\n<Content />\n" && kindsOf($h1p) === ['theme-template-twice', 'theme-title-added'] && count($h1p['notes']) === 2, 'a thousand texts: one, said once; a title added: ' . json_encode($h1p, JSON_UNESCAPED_UNICODE));
[$status, $h2] = $post($tpB, $send($one('templates/home.html', '<!-- wp:query {"query":"x","layout":5} --><div class="wp-block-query"><!-- wp:post-template {"layout":{"type":["grid"],"columnCount":"3"}} --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->'), true));
check($status === 200 && (partOf($h2, 'posts')['reason'] ?? null) === 'template-missing' && str_contains(partOf($h2, 'posts')['message'] ?? '', '記事の一覧'), 'a query of attributes of the wrong kind: not the page\'s list, no list\'s layout: ' . json_encode(partOf($h2, 'posts'), JSON_UNESCAPED_UNICODE));
[$status, $h3] = $post($tpB, $send($one('templates/front-page.html', '<!-- wp:post-content /--><!-- wp:query {"query":{"perPage":1e300,"inherit":false}} --><div class="wp-block-query"><!-- wp:post-template {"layout":{"type":"grid","columnCount":1e9}} --><!-- wp:post-featured-image /--><!-- /wp:post-template --></div><!-- /wp:query --><!-- wp:query {"query":{"perPage":-5}} --><div class="wp-block-query"></div><!-- /wp:query --><!-- wp:latest-posts {"postsToShow":1e400,"columns":-1,"postLayout":"grid"} /-->'), true));
$h3s = partOf($h3, 'front')['source'] ?? '';
check($status === 200 && str_contains($h3s, '<RecentPosts view="cards" columns="3" thumb="top" count="20" />') && str_contains($h3s, '<RecentPosts view="titles" count="1" />') && str_contains($h3s, '<RecentPosts view="cards" columns="2" thumb="none" count="5" />'), 'numbers out of range made within it, a number past JSON\'s the default: ' . ($h3s !== '' ? $h3s : json_encode($h3, JSON_UNESCAPED_UNICODE)));
[$status, $h4] = $post($tpB, $send($one('templates/home.html', '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:post-template /--></div><!-- /wp:query --><!-- wp:post-template /--></div><!-- /wp:query -->'), true));
check($status === 200 && substr_count(partOf($h4, 'posts')['source'] ?? '', '<PostList') === 1 && in_array('theme-template-twice', kindsOf(partOf($h4, 'posts')), true), 'a list in a list: one PostList, said: ' . (partOf($h4, 'posts')['source'] ?? ''));
[$status, $h5] = $post($tpB, $send($one('templates/single.html', '<!-- wp:post-content /--><!-- wp:template-part {"slug":"my_sidebar-2"} /--><!-- wp:template-part {"slug":"sidebar-loop"} /-->', [['name' => 'parts/my_sidebar-2.html', 'text' => '<!-- wp:categories /-->'], ['name' => 'parts/sidebar-loop.html', 'text' => '<!-- wp:template-part {"slug":"sidebar-loop"} /--><!-- wp:paragraph --><p>ループ</p><!-- /wp:paragraph -->']]), true));
$h5parts = array_values(array_filter($h5['parts'] ?? [], static fn (array $p): bool => $p['area'] === 'part'));
check($status === 200 && array_column($h5parts, 'name') === ['my-sidebar-2', 'sidebar-loop'] && str_contains(partOf($h5, 'post')['source'] ?? '', '<Part name="my-sidebar-2" />') && in_array('theme-part-missing', kindsOf($h5parts[1] ?? []), true), 'sidebars of other names, one that puts in itself (not again, said): ' . json_encode(array_map(static fn (array $p): array => [$p['area'], $p['action'], $p['source'] ?? null, kindsOf($p)], $h5['parts'] ?? []), JSON_UNESCAPED_UNICODE));
[$status, $h6] = $post($tpB, $send($one('templates/single.html', '<!-- wp:post-content /-->' . str_repeat('<!-- wp:pattern {"slug":"wge-sample/post-navigation"} /-->', 201), $blockFiles(['patterns/post-navigation.php'])), true));
check($status === 200 && (partOf($h6, 'post')['action'] ?? null) === 'refused' && (partOf($h6, 'post')['reason'] ?? null) === 'too-big', 'more than 200 patterns put in: not made (too-big): ' . json_encode(partOf($h6, 'post'), JSON_UNESCAPED_UNICODE));
[$status, $h7] = $post($tpB, $send($one('templates/front-page.html', '<!-- wp:post-content /--><!-- wp:html --><p onclick="alert(1)">x</p><script>alert(1)</script><!-- /wp:html --><!-- wp:paragraph --><p><a href="javascript:alert(1)">押す</a></p><!-- /wp:paragraph -->'), true));
$h7s = partOf($h7, 'front')['source'] ?? '';
check($status === 200 && !str_contains($h7s, 'script') && !str_contains($h7s, 'onclick') && !str_contains($h7s, 'javascript:') && str_contains($h7s, '押す') && in_array('unsafe-link', kindsOf(partOf($h7, 'front')), true), 'custom HTML made safe, a script\'s link made words: ' . $h7s . json_encode(kindsOf(partOf($h7, 'front'))));

// Sidebars: three a layout, each once (the same put again said once), ten in all (past them refused, and
// the layouts that use them).
$sidebarFiles = static fn (string $prefix, int $n): array => array_map(static fn (int $i): array => ['name' => "parts/{$prefix}sidebar-{$i}.html", 'text' => "<!-- wp:paragraph --><p>{$prefix}{$i}</p><!-- /wp:paragraph -->"], range(1, $n));
$sidebarsIn = static fn (string $prefix, int $n): string => implode('', array_map(static fn (int $i): string => "<!-- wp:template-part {\"slug\":\"{$prefix}sidebar-{$i}\"} /-->", range(1, $n)));
[$status, $s1] = $post($tpB, $send($one('templates/single.html', '<!-- wp:post-content /-->' . $sidebarsIn('', 50), $sidebarFiles('', 50)), true));
$s1p = partOf($s1, 'post');
check($status === 200 && substr_count($s1p['source'] ?? '', '<Part name=') === 3 && count(array_filter($s1['parts'], static fn (array $p): bool => $p['area'] === 'part')) === 3 && str_contains($s1p['source'] ?? '', '<Text>4</Text>') && count(array_filter($s1p['notes'], static fn (array $n): bool => $n['kind'] === 'theme-sidebar')) === 47, 'fifty sidebars: three parts people make, the rest put in, each said: ' . json_encode(kindsOf($s1p)));
[$status, $s2] = $post($tpB, $send($one('templates/single.html', '<!-- wp:post-content /-->' . str_repeat('<!-- wp:template-part {"slug":"sidebar"} /-->', 1000)), true));
$s2p = partOf($s2, 'post');
check($status === 200 && substr_count($s2p['source'] ?? '', '<Part name="sidebar" />') === 1 && count(array_filter($s2p['notes'], static fn (array $n): bool => $n['kind'] === 'theme-sidebar')) === 1, 'one sidebar put a thousand times: once, said once');
$four = [
    ['name' => 'templates/single.html', 'text' => '<!-- wp:post-content /-->' . $sidebarsIn('a', 3)],
    ['name' => 'templates/home.html', 'text' => '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:post-template /--></div><!-- /wp:query -->' . $sidebarsIn('b', 3)],
    ['name' => 'templates/page.html', 'text' => '<!-- wp:post-content /-->' . $sidebarsIn('c', 3)],
    ['name' => 'templates/front-page.html', 'text' => '<!-- wp:post-content /-->' . $sidebarsIn('d', 3)],
];
[$status, $s3] = $post($tpB, $send([...$blockFiles(['parts/header.html', 'parts/footer.html']), ...$four, ...$sidebarFiles('a', 3), ...$sidebarFiles('b', 3), ...$sidebarFiles('c', 3), ...$sidebarFiles('d', 3)], true));
$s3parts = array_values(array_filter($s3['parts'], static fn (array $p): bool => $p['area'] === 'part'));
check($status === 200 && count($s3parts) === 12 && array_column(array_slice($s3parts, 10), 'reason') === ['too-many-parts', 'too-many-parts'] && $s3parts[9]['label'] === 'サイドバー 10' && partOf($s3, 'front')['reason'] === 'part-refused' && partOf($s3, 'page')['action'] === 'create', 'twelve sidebars: ten made (numbered), two refused, and the top page\'s layout with them: ' . json_encode(array_map(static fn (array $p): array => [$p['area'], $p['action'], $p['reason'] ?? null, $p['label'] ?? null], $s3['parts'] ?? []), JSON_UNESCAPED_UNICODE));
// The header and footer: the chosen ones, or ones named so, are the site's parts (another said); a part
// whose name only holds the word is put in.
[$status, $hfp] = $post($tpB, $send($one('templates/single.html', '<!-- wp:post-content /--><!-- wp:template-part {"slug":"post-footer"} /--><!-- wp:template-part {"slug":"header-large-title"} /--><!-- wp:template-part {"slug":"x","tagName":"footer"} /-->', [['name' => 'parts/post-footer.html', 'text' => '<!-- wp:post-date /-->']]), true));
$hfpPost = partOf($hfp, 'post');
check($status === 200 && str_contains($hfpPost['source'] ?? '', '<PostDate />') && array_column(array_values(array_filter($hfpPost['notes'], static fn (array $n): bool => $n['kind'] === 'theme-header-footer')), 'detail') === ['header-large-title', 'x'], 'a post footer put in; another header and a footer by its tag said: ' . json_encode($hfpPost, JSON_UNESCAPED_UNICODE));
// Sent again: nothing to write; a layout and a sidebar written are replaced only when confirmed.
[$status, $again] = $post($tpB, $send($blockFiles(), true));
check($status === 200 && array_unique(array_column(array_filter($again['parts'], static fn (array $p): bool => in_array($p['area'], ['header', 'footer', 'post', 'posts', 'front', 'part'], true)), 'action')) === ['same'] && $again['counts']['write'] === 0, 'the same theme sent again: nothing to write');
$changed = array_map(static fn (array $f): array => in_array($f['name'], ['templates/single.html', 'parts/sidebar.html'], true) ? ['name' => $f['name'], 'text' => $f['text'] . '<!-- wp:paragraph --><p>追加</p><!-- /wp:paragraph -->'] : $f, $blockFiles());
[$status, $ch] = $post($tpB, $send($changed, true));
check($status === 200 && partOf($ch, 'post')['action'] === 'replace' && partOf($ch, 'post')['confirm'] === true && partOf($ch, 'part')['action'] === 'replace' && partOf($ch, 'part')['confirm'] === true, 'a written layout and sidebar changed: replaced only when confirmed');
[$status, $no] = $post($tpB, $send($changed, false, ['expected' => $expectedOf($ch), 'confirm' => ['part-post']]));
check($status === 409 && $no['reason'] === 'import-confirm' && ($row($dbB, 'part-post')['draft_source'] ?? null) === $postLayout && ($row($dbB, 'part-sidebar')['draft_source'] ?? null) === $sidebarPart, 'the sidebar not confirmed: 409, nothing written (the post\'s layout neither)');

// The review of #200, L-1: a name read aloud with what turns or hides the words around it (Plugins::
// wordsProblem) is not taken from a theme's files either, as it is not from a classic theme's sources: the
// layout, the sidebar (and the layout that uses it), the header or footer that would hold one is refused.
foreach (['a right-to-left override' => "\u{202E}x", 'an isolate' => "x\u{2066}y", 'a right-to-left mark' => "\u{200F}メニュー", 'only what is not seen' => "\u{200B}\u{200B}"] as $whatL1 => $labelL1) {
    $navL1 = '<!-- wp:navigation ' . json_encode(['ariaLabel' => $labelL1]) . ' --><!-- wp:navigation-link {"label":"a","url":"/x/"} /--><!-- /wp:navigation -->';
    [$status, $l1] = $post($tpB, $send($one('templates/single.html', '<!-- wp:post-content /-->' . $navL1), true));
    check($status === 200 && (partOf($l1, 'post')['reason'] ?? null) === 'unexpected' && !array_key_exists('part-post', $expectedOf($l1)), "{$whatL1} in a template's menu: the layout refused: " . json_encode(partOf($l1, 'post')['source'] ?? partOf($l1, 'post'), JSON_UNESCAPED_UNICODE));
    [$status, $l1h] = $post($tpB, $send([['name' => 'parts/header.html', 'text' => $navL1]], true));
    check($status === 200 && (partOf($l1h, 'header')['reason'] ?? null) === 'unexpected', "{$whatL1} in a header's menu: refused: " . json_encode(partOf($l1h, 'header')['source'] ?? partOf($l1h, 'header'), JSON_UNESCAPED_UNICODE));
    [$status, $l1s] = $post($tpB, $send($one('templates/single.html', '<!-- wp:post-content /--><!-- wp:template-part {"slug":"nav-sidebar"} /-->', [['name' => 'parts/nav-sidebar.html', 'text' => $navL1]]), true));
    check($status === 200 && (partOf($l1s, 'part')['reason'] ?? null) === 'unexpected' && (partOf($l1s, 'post')['reason'] ?? null) === 'part-refused', "{$whatL1} in a sidebar's menu: the sidebar refused, its layout with it");
}
// A theme's audio and video (WordPress's [audio] and [video], and the blocks): no link to the theme's own
// address (THEME_BASE), their names alone, said with the address as the theme wrote it (B8).
$mediaT = '<!-- wp:shortcode -->[audio src="/assets/a.mp3"]<!-- /wp:shortcode --><!-- wp:video --><figure class="wp-block-video"><video controls src="/assets/v.mp4"></video></figure><!-- /wp:video -->';
[$status, $mt] = $post($tpB, $send([['name' => 'parts/header.html', 'text' => $mediaT], ['name' => 'templates/single.html', 'text' => '<!-- wp:post-content /-->' . $mediaT]], true));
$mtSources = (partOf($mt, 'header')['source'] ?? '') . (partOf($mt, 'post')['source'] ?? '');
$mtNotes = array_column(array_values(array_filter([...partOf($mt, 'header')['notes'] ?? [], ...partOf($mt, 'post')['notes'] ?? []], static fn (array $n): bool => $n['kind'] === 'theme-media')), 'detail');
check($status === 200 && !str_contains($mtSources, 'theme.invalid') && !str_contains($mtSources, '<Link') && substr_count($mtSources, '音声：a.mp3') === 2 && substr_count($mtSources, '動画：v.mp4') === 2 && $mtNotes === ['/assets/a.mp3', '/assets/v.mp4', '/assets/a.mp3', '/assets/v.mp4'], 'a theme\'s audio and video: their names, no link, said with the theme\'s address: ' . $mtSources . json_encode($mtNotes));
// The review of #203, information 1: a file's name as words keeps no NUL, direction mark or line end.
[$status, $mt2] = $post($tpB, $send([['name' => 'parts/header.html', 'text' => '<!-- wp:shortcode -->[audio src="/assets/x%00y%E2%80%AEz%0A.mp3"]<!-- /wp:shortcode -->']], true));
$mt2Source = partOf($mt2, 'header')['source'] ?? '';
check($status === 200 && str_contains($mt2Source, '音声：xyz.mp3') && preg_match('/[\x{0000}-\x{001F}\x{202E}]/u', str_replace("\n", '', $mt2Source)) === 0, 'a theme\'s file name as words: no NUL, no direction mark: ' . bin2hex(mb_substr($mt2Source, 0, 200)));
// Media takes no audio or video (Media::FILE): the note does not ask to upload them.
check(preg_match('/(?:mp3|mp4|webm|ogg|wav|m4a)/i', Media::FILE) === 0 && !str_contains(Words::in('ja')->t(WpContent::MESSAGES['theme-media']), 'アップロードして') && !str_contains(Words::in('en')->t(WpContent::MESSAGES['theme-media']), 'Upload'), 'a theme\'s audio and video: Media takes none, and the note does not ask to upload them');

// The review of #200, information 4: a text too deep to be read is said so (not "no text in it").
[$status, $d4] = $post($tpB, $send($one('templates/single.html', str_repeat('<!-- wp:group --><div class="wp-block-group">', 60) . '<!-- wp:post-content /-->' . str_repeat('</div><!-- /wp:group -->', 60)), true));
check($status === 200 && (partOf($d4, 'post')['reason'] ?? null) === 'deep' && str_contains(partOf($d4, 'post')['message'] ?? '', '入れ子が深すぎる'), 'a text 60 groups deep: not made, said as too deep: ' . json_encode(partOf($d4, 'post'), JSON_UNESCAPED_UNICODE));

// Fuzz: hostile words in a template's words and attributes; every source made parses, is a layout of its
// kind, and holds no script, no handler, no link of a scheme that runs.
$payloads = ['<script>alert(1)</script>', '"><img src=x onerror=alert(1)>', "'><svg onload=alert(1)>", '</Text><Html><script>alert(1)</script></Html><Text>', '-->', '<!--', 'javascript:alert(1)', "java\tscript:alert(1)", '//127.0.0.1:9/x', "\u{202E}x", '{{x}}', '${x}', str_repeat('あ', 300),
    // (B3: what an export's navigation may hold, its links on the old site among them.)
    'JAVASCRIPT:alert(1)', "java\nscript:alert(1)", 'data:text/html,<script>alert(1)</script>', '\\\\evil.example/x', 'https://old.example.com/wp//evil.example/x', 'https://old.example.com/wp/%0d%0ajavascript:alert(1)', 'https://old.example.com/wp/?page_id=1#"><x>'];
$sites = [
    'words' => static fn (string $p): array => ['templates/single.html', '<!-- wp:post-content /--><!-- wp:paragraph --><p>' . htmlspecialchars($p) . '</p><!-- /wp:paragraph -->'],
    'heading' => static fn (string $p): array => ['templates/home.html', '<!-- wp:heading {"level":1} --><h1>' . $p . '</h1><!-- /wp:heading --><!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:post-template /--></div><!-- /wp:query -->'],
    'query' => static fn (string $p): array => ['templates/home.html', '<!-- wp:query ' . json_encode(['query' => ['inherit' => true, 'perPage' => $p], 'layout' => ['type' => $p]]) . ' --><div class="wp-block-query"><!-- wp:post-template ' . json_encode(['layout' => ['type' => 'grid', 'columnCount' => $p]]) . ' /--></div><!-- /wp:query -->'],
    'terms' => static fn (string $p): array => ['templates/single.html', '<!-- wp:post-content /--><!-- wp:post-terms ' . json_encode(['term' => $p]) . ' /-->'],
    'part' => static fn (string $p): array => ['templates/single.html', '<!-- wp:post-content /--><!-- wp:template-part ' . json_encode(['slug' => 'sidebar' . $p, 'tagName' => $p]) . ' /-->'],
    'link' => static fn (string $p): array => ['templates/front-page.html', '<!-- wp:post-content /--><!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link" href="' . htmlspecialchars($p) . '">' . htmlspecialchars($p) . '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'],
    'latest' => static fn (string $p): array => ['templates/front-page.html', '<!-- wp:post-content /--><!-- wp:latest-posts ' . json_encode(['postsToShow' => $p, 'columns' => $p, 'postLayout' => $p]) . ' /--><!-- wp:tag-cloud ' . json_encode(['taxonomy' => $p]) . ' /-->'],
    'menu' => static fn (string $p): array => ['templates/single.html', '<!-- wp:post-content /--><!-- wp:navigation ' . json_encode(['ariaLabel' => $p]) . ' --><!-- wp:navigation-link ' . json_encode(['label' => $p, 'url' => $p]) . ' /--><!-- /wp:navigation -->'],
    // The export's navigations (theme-import.md §14): the hostile words in a navigation's title, its links' words
    // and addresses (a submenu's too), its date; named by the template, the newest for the parts' empty menus.
    'navigation' => static fn (string $p): array => ['templates/single.html', '<!-- wp:post-content /--><!-- wp:navigation {"ref":5} /--><!-- wp:navigation /-->', [], ['navigations' => ['site' => ['blog' => 'https://old.example.com/wp', 'link' => '', 'site' => ''], 'posts' => [
        ['id' => 5, 'title' => $p, 'date' => '2026-01-01 00:00:00', 'text' => '<!-- wp:navigation-link ' . json_encode(['label' => $p, 'url' => $p]) . ' /--><!-- wp:navigation-submenu ' . json_encode(['label' => $p, 'url' => $p]) . ' --><!-- wp:navigation-link ' . json_encode(['label' => 'x', 'url' => $p]) . ' /--><!-- /wp:navigation-submenu -->'],
        ['id' => 6, 'title' => 'x', 'date' => '2026-02-01 00:00:00', 'text' => '<!-- wp:navigation-link ' . json_encode(['label' => $p, 'url' => $p]) . ' /-->' . $p],
    ]]]],
    'alt' => static fn (string $p): array => ['templates/front-page.html', '<!-- wp:post-content /--><!-- wp:image --><figure class="wp-block-image"><img src="' . htmlspecialchars($p) . '" alt="' . htmlspecialchars($p) . '"/></figure><!-- /wp:image -->'],
    'pattern' => static fn (string $p): array => ['templates/front-page.html', '<!-- wp:post-content /--><!-- wp:pattern {"slug":"wge-sample/fuzz"} /-->', [['name' => 'patterns/fuzz.php', 'text' => "<?php\n/**\n * Title: Fuzz\n * Slug: wge-sample/fuzz\n */\n?>\n<!-- wp:heading --><h2><?php esc_html_e( '" . addcslashes($p, "'\\") . "', 'x' ); ?></h2><!-- /wp:heading -->"]]],
];
$fuzzBad = [];
$fuzzMade = 0;
$fuzzNav = 0;
foreach ($sites as $siteB => $make) {
    foreach ($payloads as $p) {
        $madeF = $make($p);
        [$status, $fz] = $post($tpB, $send($one($madeF[0], $madeF[1], $madeF[2] ?? []), true, $madeF[3] ?? []));
        if ($status !== 200) {
            $fuzzBad[] = "{$siteB} " . json_encode($p) . " status {$status}";
            continue;
        }
        foreach ($fz['parts'] as $part) {
            $src = $part['source'] ?? null;
            if (!is_string($src)) {
                continue;
            }
            $fuzzMade++;
            // (The navigations' menus made, not only refused: counted.)
            $fuzzNav += $siteB === 'navigation' && str_contains($src, '<NavLink ') ? 1 : 0;
            $doc = $format->parse($src);
            $kindF = in_array($part['area'], ['post', 'posts', 'page', 'front'], true) ? $part['area'] : null;
            $problemF = $kindF === null ? null : $templatesB->templateProblem($doc, $kindF);
            // Words are words (escaped where they are written); what could run is an address or an Html box's HTML.
            $runs = [];
            $stackF = [$doc];
            while ($stackF !== []) {
                $n = array_pop($stackF);
                foreach (['href', 'src'] as $at) {
                    $v = $n->props[$at] ?? null;
                    if (is_string($v) && (preg_match('#^(/|https?://|mailto:|tel:|\#|sample/photo\.svg$)#', $v) !== 1 || str_starts_with($v, '//'))) {
                        $runs[] = "{$n->type} {$at}={$v}";
                    }
                }
                if ($n->type === 'Html' && preg_match('/<script|\son[a-z]+\s*=|javascript:/i', (string) ($n->raw ?? '')) === 1) {
                    $runs[] = 'Html ' . $n->raw;
                }
                foreach ($n->children ?? [] as $kid) {
                    $stackF[] = $kid;
                }
            }
            if ($format->serializeCanonical($doc) !== $src || $problemF !== null || $runs !== []) {
                $fuzzBad[] = "{$siteB} " . json_encode($p) . " {$part['area']}: " . json_encode($problemF) . ' ' . mb_substr($src, 0, 200);
            }
        }
    }
}
check($fuzzBad === [] && $fuzzMade > 100 && $fuzzNav > 20, "({$fuzzNav} of the navigations' menus made) fuzz: " . (count($sites) * count($payloads)) . " templates of hostile words, {$fuzzMade} sources made, none parses otherwise, breaks a layout's rules or holds a script, a handler or a link that runs: " . json_encode(array_slice($fuzzBad, 0, 3), JSON_UNESCAPED_UNICODE));

// ------------------------------------------------------------ the export's navigations (theme-import.md §14, B3)

[$dbN, $apiN, , $tpN] = $cafe('navigations');
/** A navigation as the screen sends one (its number, title, date and blocks). */
$navPost = static fn (int $id, string $title, string $date, string $blocks): array => ['id' => $id, 'title' => $title, 'date' => $date, 'text' => $blocks];
$link = static fn (string $label, string $url): string => '<!-- wp:navigation-link ' . json_encode(['label' => $label, 'url' => $url], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . " /-->\n";
// The old site in a folder (wp/), its pages' addresses as WordPress wrote them, absolute.
$old = ['blog' => 'https://old.example.com/wp', 'link' => 'https://old.example.com/wp', 'site' => 'https://old.example.com/wp'];
$main = $navPost(5, '<b>メイン</b>の&amp;メニュー', '2026-11-01 10:00:00',
    '<!-- wp:home-link {"label":"ホーム"} /-->' . "\n"
    . $link('店について', 'https://old.example.com/wp/about/')
    . $link('メニュー表', 'https://www.old.example.com/wp/menu.html')
    . '<!-- wp:navigation-submenu {"label":"ご案内","url":"http://old.example.com/wp/contact/#map"} -->' . "\n"
    . $link('ほかのお店', 'https://other.example/shop')
    . $link('古い記事', 'https://old.example.com/wp/2026/01/hello/')
    . "<!-- /wp:navigation-submenu -->\n"
    . $link('<i>危</i>険', 'javascript:alert(1)')
    . $link('店について', 'https://old.example.com/wp/?page_id=12')
    . $link('ない', 'https://old.example.com/wp/?page_id=99')
    . $link('外', 'https://old.example.com/other/')
    // (Outside the folder, a path that would be a page's here were the folder's length cut off it.)
    . $link('よそ', 'https://old.example.com/xx/menu.html')
    . '<!-- wp:navigation {"ref":5} /-->' . "\n"
    . '<!-- wp:search /-->');
$newest = $navPost(7, '新しいメニュー', '2026-12-01 09:00:00', $link('お問い合わせ', '/contact/') . $link('メニュー表', 'https://old.example.com/wp/menu.html'));
$older = $navPost(3, '古いメニュー', '2025-01-01 00:00:00', $link('店について', '/about/'));
$navSend = static fn (array $posts, array $site = []): array => ['navigations' => ['site' => $site + $old, 'posts' => $posts]];
$header = static fn (string $nav): array => $text('header.html', $nav);
// The navigation the block names: its links, the old site's addresses as this site's pages.
[$status, $a] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":5} /-->')], true, $navSend([$older, $main, $newest])));
$hp = partOf($a, 'header');
$detailsOf = static fn (array $part, string $kind): array => array_values(array_column(array_filter($part['notes'] ?? [], static fn (array $n): bool => $n['kind'] === $kind), 'detail'));
check($status === 200 && str_contains($hp['source'] ?? '', "<Nav aria-label=\"メインの&amp;メニュー\" narrow=\"menu\" current=\"auto\">\n"
    . "    <NavLink href=\"/\">ホーム</NavLink>\n    <NavLink href=\"/about/\">店について</NavLink>\n    <NavLink href=\"/menu.html\">メニュー表</NavLink>\n"
    . "    <NavLink href=\"/contact.html#map\">ご案内</NavLink>\n    <NavLink href=\"https://other.example/shop\">ほかのお店</NavLink>\n  </Nav>"),
    'the navigation named (ref 5): its home, the old site\'s pages (in its folder, www. or not, http or not) as this site\'s, a submenu one level, another site\'s link kept; its title the name (tags and references read): ' . json_encode([$hp['source'] ?? null], JSON_UNESCAPED_UNICODE));
// A navigation's title (the menu's name) with what turns or hides the words: the header refused, as with a
// theme's name (the review of #200, L-1). (A link's words are words of the page, as a theme's link's are.)
foreach (['a right-to-left override' => "\u{202E}x", 'an isolate' => "x\u{2066}y", 'only what is not seen' => "\u{200B}"] as $whatB => $titleB) {
    [$status, $b] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":5} /-->')], true, $navSend([$navPost(5, $titleB, '2026-11-01 10:00:00', $link('a', '/about/'))])));
    check($status === 200 && (partOf($b, 'header')['reason'] ?? null) === 'unexpected', "{$whatB} in a navigation's title: the header refused: " . json_encode(partOf($b, 'header')['reason'] ?? partOf($b, 'header'), JSON_UNESCAPED_UNICODE));
}
// Named by the block (its title not the name): made; the words of its links kept as a page's words are
// (wp-import.md §12.8); the report's lines without what turns the direction (as WpImport::unturned).
[$status, $b] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":5,"ariaLabel":"上"} /-->')], true, $navSend([$navPost(5, "\u{202E}題", '2026-11-01 10:00:00', $link("a\u{202E}b", '/about/') . $link("c\u{2066}d", '/none/'))])));
$hb = partOf($b, 'header');
check($status === 200 && str_contains($hb['source'] ?? '', "<NavLink href=\"/about/\">a\u{202E}b</NavLink>") && $detailsOf($hb, 'theme-nav-post') === ['「題」（番号 5）'] && $detailsOf($hb, 'theme-nav-link') === ['cd（/none/）'],
    'a navigation\'s title not its name: made; its link\'s words as they are; the report\'s lines without direction marks: ' . json_encode([$hb['source'] ?? $hb, $hb['notes'] ?? null], JSON_UNESCAPED_UNICODE));
check($detailsOf($hp, 'theme-nav-post') === ['「メインの&メニュー」（番号 5）'] && $detailsOf($hp, 'theme-nav-link') === ['古い記事（https://old.example.com/wp/2026/01/hello/）', '危険（javascript:alert(1)）', 'ない（https://old.example.com/wp/?page_id=99）', '外（https://old.example.com/other/）', 'よそ（https://old.example.com/xx/menu.html）']
    && in_array('theme-submenu', kindsOf($hp), true) && $detailsOf($hp, 'dynamic') === ['core/navigation', 'core/search'] && !in_array('theme-nav', kindsOf($hp), true),
    'said: the navigation used, the links that go nowhere here as the navigation has them (a post, a script, a number of the old site\'s, outside its folder), the submenu, a navigation in it never read: ' . json_encode($hp['notes'] ?? null, JSON_UNESCAPED_UNICODE));
// (The old site's ?page_id=12 by its words: 店について, once.)
check(substr_count($hp['source'] ?? '', '>店について<') === 1, 'an address with a query found by its words, the same page once');
// The old name of the number (navigationMenuId), and one given as words.
[, $a] = $post($tpN, $send([$header('<!-- wp:navigation {"navigationMenuId":3} /--><!-- wp:navigation {"ref":"3","ariaLabel":"下"} /-->')], true, $navSend([$older, $newest])));
$hp = partOf($a, 'header');
check(substr_count($hp['source'] ?? '', '<NavLink href="/about/">店について</NavLink>') === 2 && str_contains($hp['source'] ?? '', '<Nav aria-label="古いメニュー" narrow="menu"') && str_contains($hp['source'] ?? '', '<Nav aria-label="下" narrow="list"'),
    'navigationMenuId read as ref, a number written as words too; the block\'s own name first: ' . json_encode([$hp['source'] ?? null], JSON_UNESCAPED_UNICODE));
// A number not in the export (a draft, or outside what was exported): the newest, as WordPress, said.
[, $a] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":99} -->' . $link('書いた', '/about/') . '<!-- /wp:navigation -->')], true, $navSend([$older, $newest])));
$hp = partOf($a, 'header');
check(str_contains($hp['source'] ?? '', "<Nav aria-label=\"メインメニュー\" narrow=\"menu\" current=\"auto\">\n    <NavLink href=\"/contact.html\">お問い合わせ</NavLink>\n    <NavLink href=\"/menu.html\">メニュー表</NavLink>\n  </Nav>") && !str_contains($hp['source'] ?? '', '書いた')
    && $detailsOf($hp, 'theme-nav-ref') === ['番号 99'] && $detailsOf($hp, 'theme-nav-post') === ['「新しいメニュー」（番号 7）'],
    'a number not there: the newest navigation (not the links the block has; its title not the name), said: ' . json_encode([$hp['source'] ?? null, $hp['notes'] ?? null], JSON_UNESCAPED_UNICODE));
// Without a number: the links the block has; without them too, the newest once in a part, the next left out.
[, $a] = $post($tpN, $send([$header('<!-- wp:navigation -->' . $link('書いた', '/menu.html') . '<!-- /wp:navigation --><!-- wp:navigation /--><!-- wp:navigation /-->')], true, $navSend([$older, $newest])));
$hp = partOf($a, 'header');
check(substr_count($hp['source'] ?? '', '<Nav ') === 2 && str_contains($hp['source'] ?? '', '<NavLink href="/menu.html">書いた</NavLink>') && str_contains($hp['source'] ?? '', "<Nav aria-label=\"メインメニュー 2\" narrow=\"list\" current=\"auto\">\n    <NavLink href=\"/contact.html\">お問い合わせ</NavLink>")
    && $detailsOf($hp, 'theme-nav-post') === ['「新しいメニュー」（番号 7）'] && in_array('theme-nav-empty', kindsOf($hp), true) && !in_array('theme-nav', kindsOf($hp), true),
    'no number: the links written; an empty one the newest; the next empty one left out (as after the site\'s pages): ' . json_encode([$hp['source'] ?? null, kindsOf($hp)], JSON_UNESCAPED_UNICODE));
// The header and the footer each: the newest in both (each part its own, as WordPress shows it).
[, $a] = $post($tpN, $send([$header('<!-- wp:navigation /-->'), $text('footer.html', '<!-- wp:navigation /-->')], true, $navSend([$newest])));
check(str_contains(partOf($a, 'header')['source'] ?? '', 'お問い合わせ') && str_contains(partOf($a, 'footer')['source'] ?? '', '<Nav aria-label="フッターのメニュー" narrow="list" current="auto">'), 'the header\'s and the footer\'s empty menus: the newest in each');
// The newest of nothing to show (only spaces and HTML): the site's pages, as WordPress's list of pages.
[, $a] = $post($tpN, $send([$header('<!-- wp:navigation /-->')], true, $navSend([$older, $navPost(9, '空', '2026-12-10 00:00:00', "\n\n<p>x</p>\n")])));
$hp = partOf($a, 'header');
check(substr_count($hp['source'] ?? '', '<NavLink ') === 5 && kindsOf($hp) === ['theme-nav'] && $detailsOf($hp, 'theme-nav') === [''], 'the newest empty: the site\'s pages (not the one before it; the export not asked for again): ' . json_encode($hp['notes'] ?? null, JSON_UNESCAPED_UNICODE));
// A navigation of which no link goes anywhere here (the pages not imported yet): the site's pages, said why.
[, $a] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":4} /-->')], true, $navSend([$navPost(4, 'm', '2026-01-01 00:00:00', $link('a', 'https://old.example.com/wp/nowhere/') . $link('b', 'https://old.example.com/wp/?p=3'))])));
$hp = partOf($a, 'header');
check(substr_count($hp['source'] ?? '', '<NavLink ') === 5 && kindsOf($hp) === ['theme-nav-post', 'theme-nav-link', 'theme-nav-unmatched'], 'none of its links here: the site\'s pages, said so (not as a theme without a menu): ' . json_encode(kindsOf($hp)));
// A list of pages in a navigation: the site's pages, without the words of a theme without a menu.
[, $a] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":4} /-->')], true, $navSend([$navPost(4, 'm', '2026-01-01 00:00:00', $link('店について', '/about/') . '<!-- wp:page-list /-->')])));
$hp = partOf($a, 'header');
check(substr_count($hp['source'] ?? '', '<NavLink ') === 5 && kindsOf($hp) === ['theme-nav-post'], 'a list of pages in it: the site\'s pages after its links: ' . json_encode([$hp['source'] ?? null, kindsOf($hp)], JSON_UNESCAPED_UNICODE));
// A site at the domain's root (no folder): its addresses straight.
[, $a] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":4} /-->')], true, $navSend([$navPost(4, 'm', '2026-01-01 00:00:00', $link('x', 'https://old.example.com/menu.html') . $link('y', 'https://old.example.com/'))], ['blog' => '', 'link' => 'https://old.example.com/'])));
$hp = partOf($a, 'header');
check(str_contains($hp['source'] ?? '', '<NavLink href="/menu.html">x</NavLink>') && str_contains($hp['source'] ?? '', '<NavLink href="/">y</NavLink>'), 'a site at the root: the channel\'s link the base (no blog address): ' . json_encode([$hp['source'] ?? null], JSON_UNESCAPED_UNICODE));
// The review of #251, L-1: an address with a query written relative, from the root or on the theme's own host,
// and one out of the old site's folder through "..": found by its words only (none here), never by its path
// (which made the top page of "?page_id=2", the page of "/about/?x=1", and of "/wp/../about/").
$byWordsOnly = [];
foreach (['in /wp' => ['blog' => 'https://old.example.com/wp'], 'at the root' => ['blog' => 'https://old.example.com']] as $whereL => $siteL) {
    foreach (['?page_id=2', '/?page_id=2', '/?p=5', '?p=5', 'about/?page_id=9', '/about/?x=1', 'https://old.example.com/?page_id=2', 'https://old.example.com/about/?x=1', 'https://theme.invalid/?page_id=2', 'https://old.example.com/wp?',
        'https://old.example.com/wp/../about/', 'https://old.example.com/wp/%2e%2e/about/', 'https://old.example.com/wp/./../about/', 'https://old.example.com/wp/about/../../menu.html'] as $u) {
        if ($whereL === 'at the root' && str_contains($u, '/wp/')) {
            continue;
        }
        [, $l1] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":5} /-->')], true, $navSend([$navPost(5, 'メイン', '2026-11-01 10:00:00', $link('ない項目', $u))], $siteL + ['link' => '', 'site' => ''])));
        $hl = partOf($l1, 'header');
        if (!(in_array('theme-nav-unmatched', kindsOf($hl), true) && $detailsOf($hl, 'theme-nav-link') === ["ない項目（{$u}）"])) {
            $byWordsOnly[] = "{$whereL} {$u}: " . json_encode([kindsOf($hl), $detailsOf($hl, 'theme-nav-link')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }
}
check($byWordsOnly === [], 'addresses with a query (relative, from the root, the theme\'s host) and out of the folder through "..": by their words only, dropped and said: ' . json_encode($byWordsOnly, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
// In the folder still after its dots: by the path ("/wp/about/../menu.html" is the old site's /menu.html).
[, $l1] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":5} /-->')], true, $navSend([$navPost(5, 'メイン', '2026-11-01 10:00:00', $link('ない項目', 'https://old.example.com/wp/about/%2e%2e/menu.html') . $link('ない', '/about/./'))])));
check(str_contains(partOf($l1, 'header')['source'] ?? '', '<NavLink href="/menu.html">ない項目</NavLink>') && str_contains(partOf($l1, 'header')['source'] ?? '', '<NavLink href="/about/">ない</NavLink>'),
    'dots that stay in the folder: the path made plain, the page found: ' . json_encode([partOf($l1, 'header')['source'] ?? null], JSON_UNESCAPED_UNICODE));
// I-2 and I-3 of the same review: what turns the direction in another site's address percent-encoded (a
// navigation's link and a theme's link alike); a link's words without C1 controls (NEL a space, as a line end).
[, $i2] = $post($tpN, $send([$text('header.html', '<!-- wp:paragraph --><p><a href="https://evil.example/' . "\u{202E}" . 'gpj.exe">x</a></p><!-- /wp:paragraph --><!-- wp:navigation {"ref":5} /-->')], true,
    $navSend([$navPost(5, 'メイン', '2026-11-01 10:00:00', $link("a\u{0085}b\u{009B}c", 'https://evil.example/' . "\u{2066}" . 'x'))])));
$i2s = partOf($i2, 'header')['source'] ?? '';
check(str_contains($i2s, '<Link href="https://evil.example/%E2%80%AEgpj.exe">x</Link>') && str_contains($i2s, '<NavLink href="https://evil.example/%E2%81%A6x">a bc</NavLink>') && preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{0080}-\x{009F}]/u', $i2s) === 0,
    'direction marks in another site\'s address encoded, a theme\'s link and a navigation\'s; C1 controls out of a link\'s words: ' . json_encode([$i2s], JSON_UNESCAPED_UNICODE));
// A template's menu (the layouts, §12) the same way.
[$status, $t] = $post($tpN, $send([$text('templates/single.html', '<!-- wp:post-content /--><!-- wp:navigation {"ref":4} /-->')], true, $navSend([$navPost(4, '記事のメニュー', '2026-01-01 00:00:00', $link('店について', 'https://old.example.com/wp/about/'))])));
check($status === 200 && str_contains(partOf($t, 'post')['source'] ?? '', "<Nav aria-label=\"記事のメニュー\" narrow=\"list\" current=\"auto\">\n    <NavLink href=\"/about/\">店について</NavLink>") && $detailsOf(partOf($t, 'post'), 'theme-nav-post') === ['「記事のメニュー」（番号 4）'],
    'a template\'s menu named: the navigation\'s links in the post\'s layout: ' . json_encode([partOf($t, 'post')['source'] ?? partOf($t, 'post')], JSON_UNESCAPED_UNICODE));
// The check is what is written: sent again to import, the header's draft is the check's source.
[, $checked] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":5} /-->')], true, $navSend([$main])));
[$status, $done] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":5} /-->')], false, $navSend([$main]) + ['expected' => [Site::HEADER => null]]));
check($status === 200 && ($row($dbN, Site::HEADER)['draft_source'] ?? null) === partOf($checked, 'header')['source'], 'imported with the navigations: the draft is the source the check showed');
// Without the navigations: as before (the theme's links, else the site's pages).
[, $a] = $post($tpN, $send([$header('<!-- wp:navigation {"ref":5} /-->')], true));
check(kindsOf(partOf($a, 'header')) === ['theme-nav'] && substr_count(partOf($a, 'header')['source'] ?? '', '<NavLink ') === 5 && $detailsOf(partOf($a, 'header'), 'theme-nav') === ['WordPress のエクスポートファイルも選択すると、WordPress のナビゲーション（メニュー）から作成します'],
    'no navigations sent: the site\'s pages, as before, said where WordPress\'s menus are: ' . json_encode(partOf($a, 'header')['notes'] ?? null, JSON_UNESCAPED_UNICODE));
// What is refused: every shape but the one, too many, too large; nothing written.
$shapes = [
    ['navigations' => 'x'], ['navigations' => ['site' => $old]], ['navigations' => ['site' => $old, 'posts' => ['a' => $older]]], ['navigations' => ['posts' => [$older]]],
    $navSend([['id' => '3'] + $older]), $navSend([['id' => 0] + $older]), $navSend([['id' => 3.5] + $older]), $navSend([$older, $older]), $navSend([['date' => '2026-01-01'] + $older]),
    $navSend([['title' => null] + $older]), $navSend([['text' => ['x']] + $older]), $navSend([['title' => str_repeat('長', 400)] + $older]), $navSend([$older], ['link' => 'javascript:alert(1)']), $navSend([$older], ['site' => 'https://a.example/ b']),
];
$codes = [];
foreach ($shapes as $more) {
    $codes[] = $post($tpN, $send([$header('<!-- wp:navigation /-->')], true, $more))[0];
}
$many = $post($tpN, $send([$header('<!-- wp:navigation /-->')], true, $navSend(array_map(static fn (int $i): array => $navPost($i, 't', '', ''), range(1, WpThemeParts::MAX_NAVIGATIONS + 1)))));
$big = $post($tpN, $send([$header('<!-- wp:navigation /-->')], true, $navSend([$navPost(1, 't', '', str_repeat('x', WpThemeParts::MAX_FILE + 1))])));
check($codes === array_fill(0, count($shapes), 400) && $many[0] === 422 && $big[0] === 413 && ($big[1]['reason'] ?? null) === 'import-too-large', 'the navigations of any other shape refused (400), more than ' . WpThemeParts::MAX_NAVIGATIONS . ' (422), one too large (413): ' . json_encode([$codes, $many[0], $big[0]]));
// Weighed with the files: navigations up to the whole limit, then the header's file past it.
$fill = static fn (int $each): array => $navSend(array_map(static fn (int $i): array => $navPost($i, 't', '', str_repeat('x', $each)), range(1, intdiv(WpThemeParts::MAX_TOTAL, WpThemeParts::MAX_FILE))));
$under = $post($tpN, $send([$header('<!-- wp:navigation /-->')], true, $fill(WpThemeParts::MAX_FILE - 100)));
$over = $post($tpN, $send([$header('<!-- wp:navigation /-->')], true, $fill(WpThemeParts::MAX_FILE)));
check($under[0] === 200 && $over[0] === 413 && ($over[1]['reason'] ?? null) === 'import-too-large', 'the navigations weighed with the files: within the limit together taken, past it refused: ' . json_encode([$under[0], $over[0], $over[1]['reason'] ?? null]));

// ------------------------------------------------- the last part: the screens in English (admin-english.md §34)

// What is said is in the language of the request; what is made (the drafts, a sidebar's name to show)
// is the same, whatever it is. Each language on sites of its own, asked the same in the same order.
$isJaE = static fn (string $s): bool => preg_match('/[\x{3001}-\x{303F}\x{3040}-\x{30FF}\x{3400}-\x{9FFF}\x{FF01}-\x{FF60}]/u', $s) === 1;
/** What an answer says to people (messages, details, why a file is not read), taken out of it. */
$saidE = static function (mixed &$value, string $at = '') use (&$saidE): array {
    $out = [];
    if (is_array($value)) {
        foreach ($value as $k => &$v) {
            if (in_array($k, ['message', 'detail', 'refused'], true) || ($k === 'reason' && str_ends_with($at, '.files'))) {
                $out[] = [$at . '.' . $k, (string) $v];
                $v = '*';
            } else {
                $out = [...$out, ...$saidE($v, is_int($k) ? $at : $at . '.' . $k)];
            }
        }
    }
    return $out;
};
$wholeTheme = [$file('header.html'), $file('footer.html'), $file('footer-notice.html')];
$ignoredE = [$text('header.html', '<p>a</p>'), $text('notes.txt', 'x'), $text('Header.html', '<p>b</p>'), $text('functions.php', "<?php\nrequire 'x.php';\n"), $text('日本語.html', '<p>c</p>'), $text('templates/日本語.html', '<p>c</p>'),
    $text('templates/single.html', '<!-- wp:post-content /-->'), $text('templates/single.html', '<p>c</p>'), $text('other/x.html', '<p>c</p>'), $file('pattern-header.php'), $file('pattern-header.php'),
    ['edited' => true] + $text('parts/footer.html', '<p>f</p>'), $text('parts/footer.html', '<p>g</p>'), ['edited' => true] + $text('templates/page.html', '<p>f</p>'), $text('templates/page.html', '<p>g</p>'), ['edited' => true] + $text('loose.html', '<p>f</p>')];
$deepE = str_repeat('<!-- wp:group --><div class="wp-block-group">', 60) . '<!-- wp:post-content /-->' . str_repeat('</div><!-- /wp:group -->', 60);
$deepListE = str_repeat('<!-- wp:group --><div class="wp-block-group">', 60) . '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->' . str_repeat('</div><!-- /wp:group -->', 60);
$answersE = [];
$rowsE = [];
$checkE = static function (string $lang) use ($cafe, $post, $send, $sendSources, $navSend, $header, $link, $main, $newest, $older, $navPost, $side, $lSide, $sSide, $one, $text, $expectedOf, $blockFiles, $wholeTheme, $ignoredE, $deepE, $deepListE, $json, &$rowsE): array {
    $out = [];
    $rows = static fn (PDO $db): array => $db->query('SELECT p.id, p.draft_source, p.draft_revision, p.published FROM pages p ORDER BY p.id')->fetchAll(PDO::FETCH_ASSOC);
    $names = static fn (PDO $db): array => $db->query('SELECT id, title, path FROM page_meta ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    [$db, $api, , $tp] = $cafe('english-' . $lang);
    $out['the state'] = [200, $tp->state()];
    $out['the check'] = $post($tp, $send($wholeTheme, true));
    $out['the drafts written'] = $post($tp, $send($wholeTheme, false, ['expected' => $expectedOf($out['the check'][1]), 'confirm' => []]));
    $rowsE[$lang][] = [$rows($db), $names($db)];
    $api->handle('POST', '/api/pages/' . Site::HEADER . '/draft', json_encode(['source' => "<Text>手で直した</Text>\n", 'baseRevision' => 1], JSON_UNESCAPED_UNICODE), $json);
    $again = $post($tp, $send([$text('header.html', '<p>新しい</p>')], true));
    $out['a header written in'] = $again;
    $out['not confirmed'] = $post($tp, $send([$text('header.html', '<p>新しい</p>')], false, ['expected' => $expectedOf($again[1]), 'confirm' => []]));
    $out['changed since'] = $post($tp, $send([$text('header.html', '<p>新しい</p>')], false, ['expected' => [Site::HEADER => 77], 'confirm' => [Site::HEADER]]));
    $out['files not read'] = $post($tp, $send($ignoredE, true));
    $out['a block theme'] = $post($tp, $send($blockFiles(), true));
    $out['a block theme written'] = $post($tp, $send($blockFiles(), false, ['expected' => $expectedOf($out['a block theme'][1]), 'confirm' => array_keys($expectedOf($out['a block theme'][1]))]));
    $rowsE[$lang][] = [$rows($db), $names($db)];
    foreach (['single' => $deepE, 'home' => $deepListE, 'page' => '<!-- wp:post-title /--><!-- wp:post-content /-->', 'index' => '<p>a</p>'] as $slug => $markup) {
        $out["templates/{$slug}.html"] = $post($tp, $send($one("templates/{$slug}.html", $markup), true));
    }
    $out['a template without its text'] = $post($tp, $send($one('templates/single.html', '<p>a</p>'), true));
    $out['a template without its list'] = $post($tp, $send([$text('templates/home.html', '<p>a</p>')], true));
    $out['navigations'] = $post($tp, $send([$header('<!-- wp:navigation {"ref":5} /-->')], true, $navSend([$main, $newest, $older])));
    $out['a navigation not there'] = $post($tp, $send([$header('<!-- wp:navigation {"ref":99} /--><!-- wp:navigation /-->')], true, $navSend([$main, $newest, $older])));
    $out['a colour that is none'] = $post($tp, $send([$header('<!-- wp:group {"style":{"color":{"gradient":"linear-gradient(90deg,#fff,#000)"}}} --><div class="wp-block-group"><p>a</p></div><!-- /wp:group -->')], true));
    // The classic theme's sources: a sidebar's name is the site's own words, in both languages.
    $out['sources'] = $post($tp, $sendSources(['posts' => $lSide, 'parts' => [$side('side-x')]], true));
    $out['sources written'] = $post($tp, $sendSources(['posts' => $lSide, 'parts' => [$side('side-x')]], false, ['expected' => $expectedOf($out['sources'][1]), 'confirm' => array_keys($expectedOf($out['sources'][1]))]));
    $rowsE[$lang][] = [$rows($db), $names($db)];
    $out['a slot, a picture'] = $post($tp, $sendSources(['parts' => [$side('s-a', 'x', "<Text slot=\"a\">x</Text>\n<Image src=\"https://127.0.0.1:8799/x.png\" alt=\"\" />\n")]], true));
    $out['a name read aloud'] = $post($tp, $sendSources(['posts' => str_replace('aria-label="サイドバー"', "aria-label=\"\u{202E}x\"", $lSide), 'parts' => [$side('side-x')]], true));
    $out['a name to show'] = $post($tp, $sendSources(['posts' => $lSide, 'parts' => [$side('side-x', '')]], true));
    $out['a source that is none'] = $post($tp, $sendSources(['header' => '<Nothing />', 'footer' => "<Text slot=\"x\">a</Text>\n"], true));
    // The refusals.
    $big = str_repeat('a', 1_000_001);
    foreach ([
        'no body' => '', 'not the form' => '{"files":"x","dryRun":true}', 'no file' => $send([], true), 'too many files' => $send(array_fill(0, 301, $text('a.html', '')), true),
        'a large file' => $send([$text('header.html', $big)], true), 'not a part' => $send([$text('header.html', '<p>a</p>')], true, ['assign' => ['header' => 'nothing.html', 'footer' => null]]),
        'too many navigations' => $send([$header('<p>a</p>')], true, $navSend(array_map(static fn (int $i): array => $navPost($i, 't', '', ''), range(1, WpThemeParts::MAX_NAVIGATIONS + 1)))),
        'a large navigation' => $send([$header('<p>a</p>')], true, $navSend([$navPost(5, 't', '', $big)])),
    ] as $what => $body) {
        $out[$what] = $post($tp, $body);
    }
    [$db2, , , $tp2] = $cafe('english-blog-' . $lang, ['site' => false, 'pages' => []]);
    $out['a blog alone'] = $post($tp2, $sendSources(['top' => $sSide, 'page' => $lSide], true));
    [$db3, , , $tp3] = $cafe('english-none-' . $lang, ['site' => false, 'blog' => false, 'pages' => []]);
    $out['neither'] = $post($tp3, $send($wholeTheme, true));
    $out['neither, the state'] = [200, $tp3->state()];
    return $out;
};
foreach (['ja', 'en'] as $lang) {
    $before = Words::speak(Words::in($lang));
    try {
        $answersE[$lang] = $checkE($lang);
    } finally {
        Words::speak($before);
    }
}
check($rowsE['ja'] === $rowsE['en'] && count($rowsE['en']) === 3 && count($rowsE['en'][2][0]) > 8, 'the drafts and the names a theme makes are the same, asked in Japanese or in English: ' . json_encode(array_map(static fn (array $r): int => count($r[0]), $rowsE['en'])));
// The words of the site itself (its labels, its menu's, the theme's files): as they are in both.
$siteWords = ['サイドバー', '店について', 'メインの&メニュー', '古いメニュー', '新しいメニュー', '日本語', 'アクセス', '古い記事', '危険', 'ない', '外', 'よそ'];
$leftE = [];
$sameE = [];
$countE = 0;
foreach ($answersE['en'] as $what => $answer) {
    [$ja, $en] = [$answersE['ja'][$what], $answer];
    [$wordsJa, $wordsEn] = [$saidE($ja), $saidE($en)];
    if ($ja !== $en || count($wordsJa) !== count($wordsEn)) {
        $sameE[$what] = [$ja, $en];
        continue;
    }
    foreach ($wordsEn as $n => [$at, $said]) {
        $countE++;
        $sentence = !str_ends_with($at, 'detail');
        if ($isJaE(str_replace($siteWords, '', $said)) || $sentence && (str_ends_with($wordsJa[$n][1], '。') !== str_ends_with($said, '.') || !$isJaE($wordsJa[$n][1]))) {
            $leftE[] = [$what, $at, $said];
        }
    }
}
check($sameE === [], 'only what is said differs between the languages: ' . json_encode(array_keys($sameE)) . mb_substr((string) json_encode(array_values($sameE)[0] ?? null, JSON_UNESCAPED_UNICODE), 0, 1_000));
check($countE > 100 && $leftE === [], "no Japanese but the site's own words in what is said in English ({$countE} texts): " . json_encode(array_slice($leftE, 0, 6), JSON_UNESCAPED_UNICODE));
$statusesE = array_map(static fn (array $a): int => $a[0], $answersE['en']);
check(array_slice($statusesE, 0, 3) === ['the state' => 200, 'the check' => 200, 'the drafts written' => 200] && $statusesE['a block theme written'] === 200 && $statusesE['sources written'] === 200 && $statusesE['not confirmed'] === 409 && $statusesE['changed since'] === 409 && count(array_filter($statusesE, static fn (int $s): bool => $s >= 400)) === 11, 'and each asked is what it is for: ' . json_encode($statusesE));
$whyE = array_values(array_unique(array_column(array_filter($answersE['en']['files not read'][1]['files'] ?? [], static fn (array $f): bool => $f['kind'] === 'ignored'), 'reason')));
check(count($whyE) === 10, 'every reason a file is not read, in English: ' . json_encode($whyE, JSON_UNESCAPED_UNICODE));

removeTree($tmp);
foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (theme parts): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
