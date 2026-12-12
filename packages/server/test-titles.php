<?php
// The site's name in the public pages' <title> (docs/design/rendering.md §5.2): what each kind of page
// is titled in each form of site, og:title keeping the page's own title, and a rebuild writing them all.
// Included by test.php, whose check(), removeTree(), $format, $renderer, $schema and $json it uses.

declare(strict_types=1);

use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Site;

// ------------------------------------------------- the rule

check(Site::titled('出展', '合成の祭') === '出展 – 合成の祭', 'a title: the page\'s, then the site\'s name after " – "');
check(Site::titled('合成の祭', '合成の祭') === '合成の祭' && Site::titled('', '合成の祭') === '合成の祭', 'the name alone when the page\'s title is the name, or empty');
check(Site::titled('出展', '') === '出展', 'no name: the page\'s title as it is');

// ------------------------------------------------- each form of site

$tiDir = sys_get_temp_dir() . '/wge-test-titles-' . bin2hex(random_bytes(4));
mkdir($tiDir);
// A written page's <title> and og:title (null: none), as text.
$tiTitle = static fn (string $html): ?string => preg_match('#<title>([^<]*)</title>#', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
$tiOg = static fn (string $html): ?string => preg_match('#<meta property="og:title" content="([^"]*)">#', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
// An Api writing to $dir: [api, post(path, body), read(file)].
$tiOpen = static function (string $dir, array $args) use ($format, $renderer, $json): array {
    mkdir($dir, 0775, true);
    $api = new Api(...['db' => TestDb::open('sqlite::memory:'), 'siteDir' => $dir, 'format' => $format, 'renderer' => $renderer] + $args);
    $post = static fn (string $path, array $body): array => $api->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
    $read = static fn (string $path): string => (string) @file_get_contents($dir . '/' . $path);
    return [$api, $post, $read];
};
// A page loaded and published; its status.
$tiPublish = static function (callable $post, string $id, array $meta, string $source = "<Text>合成の本文</Text>\n"): int {
    $post("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => $meta]);
    [$status] = $post("/api/pages/{$id}/publish", ['revision' => 0]);
    return $status;
};

// Neither a site's name nor a blog's: as before, to the byte.
[, $bareP, $bareR] = $tiOpen($tiDir . '/bare', []);
$tiPublish($bareP, 'top', ['title' => '合成の題', 'date' => '2026-12-12']);
$tiPublish($bareP, 'about', ['title' => '合成の案内', 'date' => '2026-12-12']);
check($tiTitle($bareR('index.html')) === '合成の題' && $tiTitle($bareR('about/index.html')) === '合成の案内' && !str_contains($bareR('about/index.html'), ' – '), 'no name: a page is titled with its own title alone, as before: ' . json_encode([$tiTitle($bareR('index.html')), $tiTitle($bareR('about/index.html'))], JSON_UNESCAPED_UNICODE));

// A blog alone: its name after a post's title; its contents page is titled with its name alone.
[, $soloP, $soloR] = $tiOpen($tiDir . '/blog', ['siteUrl' => 'https://blog.example/', 'blog' => new Blog('合成の日記', $format, $renderer, 'https://blog.example/')]);
check($tiPublish($soloP, '20261212-aaaa', ['title' => '合成の記事 & <b>', 'date' => '2026-12-12']) === 200, 'a blog alone: a post is published');
$soloPost = $soloR('20261212-aaaa/index.html');
check($tiTitle($soloPost) === '合成の記事 & <b> – 合成の日記' && str_contains($soloPost, '<title>合成の記事 &amp; &lt;b&gt; – 合成の日記</title>'), 'a blog alone: a post\'s title, then the blog\'s name, escaped');
$soloData = preg_match('#<script type="application/ld\+json">(\{"@context":"https://schema.org","@type":"BlogPosting",[^<]*)</script>#', $soloPost, $dm) === 1 ? json_decode($dm[1], true) : null;
check($tiOg($soloPost) === '合成の記事 & <b>' && ($soloData['headline'] ?? null) === '合成の記事 & <b>', 'and its og:title and headline are its own title: ' . json_encode([$tiOg($soloPost), $soloData['headline'] ?? null], JSON_UNESCAPED_UNICODE));
check($tiTitle($soloR('index.html')) === '合成の日記' && $tiOg($soloR('index.html')) === '合成の日記', 'a blog alone: its contents page is the blog\'s name alone');

// A site in two languages, its name in English too, with a page for addresses not found.
$tiSite = new Site('合成の祭 & <夏>', $schema, ['ja', 'en'], [], ['en' => 'Synthetic Fest']);
[$siteApi, $siteP, $siteR] = $tiOpen($tiDir . '/site', ['siteUrl' => 'https://fest.example/', 'site' => $tiSite]);
$tiPublish($siteP, 'top', ['title' => '合成の祭のトップ', 'path' => 'index.html']);
$tiPublish($siteP, 'exh', ['title' => '出展', 'path' => 'exhibitors.html']);
$tiPublish($siteP, 'same', ['title' => '合成の祭 & <夏>', 'path' => 'same.html']);
$tiPublish($siteP, 'en-top', ['title' => 'Home', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']);
$tiPublish($siteP, 'en-exh', ['title' => 'Exhibitors', 'path' => 'en/exhibitors.html', 'lang' => 'en', 'of' => 'exh']);
$siteP('/api/pages/part-404/load', ['initialSource' => "<Heading level=\"1\">合成のページは見つかりません</Heading>\n"]);
$siteP('/api/pages/part-404/publish', ['revision' => 0]);
check(str_contains($siteR('index.html'), '<title>合成の祭 &amp; &lt;夏&gt;</title>') && $tiOg($siteR('index.html')) === '合成の祭のトップ', 'a site\'s top page: its name alone, escaped; og:title the page\'s own title');
check($tiTitle($siteR('exhibitors.html')) === '出展 – 合成の祭 & <夏>' && $tiOg($siteR('exhibitors.html')) === '出展', 'a site\'s page: its title, then the site\'s name');
check($tiTitle($siteR('same.html')) === '合成の祭 & <夏>', 'a page titled with the site\'s name: the name once');
check($tiTitle($siteR('en/index.html')) === 'Synthetic Fest' && $tiOg($siteR('en/index.html')) === 'Home', 'the top page\'s translation: the name in its language alone');
check($tiTitle($siteR('en/exhibitors.html')) === 'Exhibitors – Synthetic Fest' && $tiOg($siteR('en/exhibitors.html')) === 'Exhibitors', 'a translation: the name in its language');
check($tiTitle($siteR('404.html')) === 'ページが見つかりません – 合成の祭 & <夏>' && $tiOg($siteR('404.html')) === null, 'the page for addresses not found: titled with the name too, still nothing for sharing');

// A rebuild (--rebuild, blog.md §7) writes every page's title again: each file given an old title first.
$tiHtml = static function (string $dir): array {
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if (str_ends_with($f->getPathname(), '.html')) {
            $files[substr(str_replace('\\', '/', $f->getPathname()), strlen($dir) + 1)] = (string) file_get_contents($f->getPathname());
        }
    }
    ksort($files);
    return $files;
};
$siteBefore = $tiHtml($tiDir . '/site');
foreach ($siteBefore as $path => $html) {
    file_put_contents($tiDir . '/site/' . $path, (string) preg_replace('#<title>[^<]*</title>#', '<title>前の題</title>', $html));
}
$siteApi->rebuildSite();
check(count($siteBefore) === 6 && $tiHtml($tiDir . '/site') === $siteBefore, 'a rebuild writes every page with its title again, to the byte: ' . implode(', ', array_keys($siteBefore)));

// Without the site's address: the name all the same, and nothing for sharing.
[, $noUrlP, $noUrlR] = $tiOpen($tiDir . '/no-url', ['site' => new Site('合成の祭', $schema)]);
$tiPublish($noUrlP, 'top', ['title' => 'トップページ', 'path' => 'index.html']);
$tiPublish($noUrlP, 'exh', ['title' => '出展', 'path' => 'exhibitors.html']);
check($tiTitle($noUrlR('index.html')) === '合成の祭' && $tiTitle($noUrlR('exhibitors.html')) === '出展 – 合成の祭' && $tiOg($noUrlR('exhibitors.html')) === null, 'a site without its address: the same titles, and no og:title');

// A site with its blog: the site's name on the blog's pages too; og:site_name stays the blog's.
[, $sbP, $sbR] = $tiOpen($tiDir . '/site-blog', ['siteUrl' => 'https://fest.example/', 'site' => new Site('合成の祭', $schema), 'blog' => new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/')]);
$tiPublish($sbP, 'top', ['title' => 'トップページ', 'path' => 'index.html']);
$tiPublish($sbP, '20261212-bbbb', ['title' => '合成の記事', 'date' => '2026-12-12']);
$sbPost = $sbR('blog/20261212-bbbb/index.html');
check($tiTitle($sbR('index.html')) === '合成の祭', 'a site with its blog: the top page is the site\'s name');
check($tiTitle($sbPost) === '合成の記事 – 合成の祭' && $tiOg($sbPost) === '合成の記事' && str_contains($sbPost, '<meta property="og:site_name" content="合成のブログ">'), 'its post: its title, then the site\'s name; og:title and og:site_name as before');
check($tiTitle($sbR('blog/index.html')) === '合成のブログ – 合成の祭' && $tiOg($sbR('blog/index.html')) === '合成のブログ', 'its contents page: the blog\'s name, then the site\'s');

// A post's author and publisher (rendering.md §5.1.3.1): the site, as an Organization, by the name
// its <title> is given (§5.2.1 5): a blog alone's name; a site's name, not its blog's; in the blog's
// language (the site's main one, #247). With the site's top as its address. Never a person's account name.
$tiPosting = static fn (string $html): ?array => preg_match('#<script type="application/ld\+json">(\{"@context":"https://schema.org","@type":"BlogPosting",[^<]*)</script>#', $html, $m) === 1 ? json_decode($m[1], true) : null;
$tiOrg = static fn (string $name, string $url): array => ['@type' => 'Organization', 'name' => $name, 'url' => $url];
$soloLd = $tiPosting($soloR('20261212-aaaa/index.html'));
check(($soloLd['author'] ?? null) === $tiOrg('合成の日記', 'https://blog.example/') && ($soloLd['publisher'] ?? null) === $tiOrg('合成の日記', 'https://blog.example/'), 'a blog alone: a post\'s author and publisher are the blog, by its name: ' . json_encode($soloLd, JSON_UNESCAPED_UNICODE));
$sbLd = $tiPosting($sbPost);
check(($sbLd['author'] ?? null) === $tiOrg('合成の祭', 'https://fest.example/') && ($sbLd['publisher'] ?? null) === $tiOrg('合成の祭', 'https://fest.example/'), 'a site with its blog: the site, by the site\'s name (not the blog\'s): ' . json_encode($sbLd, JSON_UNESCAPED_UNICODE));
[$lbApi, $lbP, $lbR] = $tiOpen($tiDir . '/langs-blog', ['siteUrl' => 'https://fest.example/', 'site' => new Site('合成の祭 & <夏>', $schema, ['en', 'ja'], [], ['ja' => '合成の祭（日本語）']), 'blog' => new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/')]);
$tiPublish($lbP, 'top', ['title' => 'Home', 'path' => 'index.html']);
$tiPublish($lbP, '20261212-cccc', ['title' => '合成の記事', 'date' => '2026-12-12']);
$lbLd = $tiPosting($lbR('blog/20261212-cccc/index.html'));
check(($lbLd['author']['name'] ?? null) === '合成の祭 & <夏>' && ($lbLd['publisher']['name'] ?? null) === '合成の祭 & <夏>' && $tiTitle($lbR('blog/20261212-cccc/index.html')) === '合成の記事 – 合成の祭 & <夏>', 'a site whose main language is another: the post\'s publisher is the name in its main language, as its <title> says: ' . json_encode($lbLd, JSON_UNESCAPED_UNICODE));
$tiAccountNames = (string) json_encode([$soloLd, $sbLd, $lbLd], JSON_UNESCAPED_UNICODE);
check(!str_contains($tiAccountNames, 'Person'), 'never a person');
// Written again by a rebuild (--rebuild): a post written before (no author nor publisher) gets them.
$lbFile = $tiDir . '/langs-blog/blog/20261212-cccc/index.html';
file_put_contents($lbFile, (string) preg_replace('#,"author":\{[^}]*\},"publisher":\{[^}]*\}#', '', (string) file_get_contents($lbFile)));
$lbOld = (string) file_get_contents($lbFile);
$lbApi->rebuildSite();
check(!str_contains($lbOld, '"author"') && ($tiPosting((string) file_get_contents($lbFile))['publisher']['name'] ?? null) === '合成の祭 & <夏>', 'a rebuild writes them in a post written before');
$lbApi = null;

$siteApi = null;
removeTree($tiDir);
