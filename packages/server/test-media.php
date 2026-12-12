<?php
// Tests for the list of uploaded pictures and PDFs (Media.php, Api's GET /api/media and
// POST /api/media/<file>/delete, the names uploads come with; docs/design/media.md): the folder is
// what is listed and the table only adds to it, made with the first named upload; where each file is
// used (drafts, the version published, the others kept, schedules, the trash, the site's settings);
// taking away only what nothing uses, never outside media/; without it, all as before; and the site
// written the same with the table as without it.
// Usage: php packages/server/test-media.php (WGE_TEST_MYSQL: its data in MySQL, test-db-open.php)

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
require __DIR__ . '/Forms.php';
require __DIR__ . '/Mail.php';
require __DIR__ . '/FormNotices.php';
require __DIR__ . '/FormRules.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Design.php';
require __DIR__ . '/../source/php/Fonts.php';
require __DIR__ . '/Editions.php';
require __DIR__ . '/SiteFiles.php';
require __DIR__ . '/SiteAdmin.php';
require __DIR__ . '/Media.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\Media;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\SiteAdmin;
use WebGenEngine\Server\Standalone;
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
    if (is_link($dir)) {
        unlink($dir);
        return;
    }
    foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
        if ($name !== '.' && $name !== '..') {
            $path = "{$dir}/{$name}";
            is_dir($path) && !is_link($path) ? removeTree($path) : unlink($path);
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

/** A PNG whose header says $w×$h (getimagesize reads no further); $salt makes its bytes its own. */
function png(int $w, int $h, string $salt): string
{
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0)) . $chunk('IDAT', $salt) . $chunk('IEND', '');
}

/** The files under $dir with their bytes' hashes, by path from it. @return array<string, string> */
function filesOf(string $dir): array
{
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $files[substr($file->getPathname(), strlen($dir) + 1)] = hash_file('sha256', $file->getPathname());
    }
    ksort($files);
    return $files;
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-media-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
// Noon in Tokyo, 2 December 2026, in ms; each request moves it on by a second.
$noon = (new DateTimeImmutable('2026-12-02T12:00:00+09:00'))->getTimestamp() * 1000;
$tables = static fn (PDO $db): array => $db->query("SELECT name FROM sqlite_master WHERE type IN ('table', 'index') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$page = static fn (string $body): string => "<Section padding=\"lg\">\n  <Heading level=\"1\">合成のページ</Heading>\n{$body}</Section>\n";
$image = static fn (string $src, string $alt = '合成の写真'): string => "  <Image src=\"{$src}\" alt=\"{$alt}\" />\n";
$decl = ['version' => 1, 'types' => [['id' => 'exhibitor', 'label' => '出展', 'title' => 'name', 'fields' => [
    ['name' => 'name', 'label' => '企画名', 'type' => 'text'],
    ['name' => 'photo', 'label' => '写真', 'type' => 'image'],
]]]];

$logo = png(600, 584, 'logo');
$photo = png(1600, 1200, 'photo');
$third = png(320, 240, 'third');
$pdf = "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n";
$nameOf = static fn (string $bytes, string $ext): string => substr(hash('sha256', $bytes), 0, 16) . '.' . $ext;

// ------------------------------------------------- part 1: the name an upload comes with

check(Media::cleanName('logo.png') === 'logo.png' && Media::cleanName('C:\\fakepath\\写真 1.JPG') === '写真 1.JPG' && Media::cleanName('/forms/2026/b.pdf') === 'b.pdf', 'a name keeps what follows the last / or \\');
check(Media::cleanName("  a\tb\n c  ") === 'a b c' && Media::cleanName("a\x00b\x7fc") === 'a b c', 'one line: control characters and runs of spaces are one space, trimmed');
check(Media::cleanName(str_repeat('あ', 130)) === str_repeat('あ', 120), 'at most 120 characters (not bytes)');
check(Media::cleanName('') === null && Media::cleanName(' / ') === null && Media::cleanName("\n") === null, 'nothing left is no name');
check(Media::cleanName(5) === false && Media::cleanName(null) === false && Media::cleanName(['a']) === false && Media::cleanName("\xff") === false, 'anything but a string of UTF-8 is refused');
check(preg_match('/^' . Media::FILE . '$/D', '0123456789abcdef.png') === 1 && preg_match('/^' . Media::FILE . '$/D', '0123456789ABCDEF.png') !== 1 && preg_match('/^' . Media::FILE . '$/D', '0123456789abcdef.svg') !== 1 && preg_match('/^' . Media::FILE . '$/D', '../0123456789abcdef.png') !== 1, 'a file is named as Api names it: 16 lower-case hex digits and jpg, png, gif, webp or pdf');

// The server never reads a picture's pixels (media.md §2.5, §10.2 の 1): no GD nor Imagick call in its
// code, so it is the same with them as on a server without them (php:8.3-apache, the CI's). Only the
// diagnosis (tools/diagnose.php) looks for them, to say so. (getimagesize reads a picture's head only,
// and needs no GD: Media and Api use it for the width and height.)
$readsPixels = [];
foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
    if (str_starts_with(basename($file), 'test')) {
        continue;
    }
    $code = (string) file_get_contents($file);
    if (preg_match('/\b(?:image(?:create\w*|webp|avif|jpeg|png|gif|scale|copy\w*)|gd_info)\s*\(|\bImagick\b|\bGmagick\b/i', $code, $m) === 1) {
        $readsPixels[] = basename($file) . ': ' . $m[0];
    }
}
check($readsPixels === [], 'no GD nor Imagick in the server\'s code: ' . json_encode($readsPixels));

// ------------------------------------------------- part 2: without it, as before

$oldDir = $tmp . '/old';
$oldDb = TestDb::open('sqlite::memory:');
$old = new Api($oldDb, $oldDir, $format, $renderer, site: new Site('合成の祭', $schema));
$oldTables = $tables($oldDb);
[$status, $body] = $old->handle('GET', '/api/media', '', []);
check($status === 405 && $body['reason'] === 'method', 'an Api not given the list answers GET /api/media 405, as before');
[$status, $plainAnswer] = $old->handle('POST', '/api/media', json_encode(['data' => base64_encode($logo)]), $json);
[$status2, $namedAnswer] = $old->handle('POST', '/api/media', json_encode(['data' => base64_encode($logo), 'name' => 5]), $json);
check($status === 200 && $status2 === 200 && $plainAnswer === $namedAnswer && $plainAnswer === ['wge' => 1, 'ok' => true, 'src' => '../media/' . $nameOf($logo, 'png'), 'width' => 600, 'height' => 584], 'without it, a name is not read (not even one that is not a string): ' . json_encode($namedAnswer));
[$status, $body] = $old->handle('POST', '/api/media/' . $nameOf($logo, 'png') . '/delete', '{}', $json);
check($status === 404 && $body['reason'] === 'not-found' && is_file($oldDir . '/media/' . $nameOf($logo, 'png')), 'and there is no way to take a file away (404, as any way it does not know)');
check($tables($oldDb) === $oldTables, 'nor is any table made');

// ------------------------------------------------- part 3: the list, read from the folder; the table made with the first named upload

$dir = $tmp . '/site';
mkdir($dir . '/media', 0775, true);
// Two files uploaded before: by an older WGE, a backup put back or an edition's copy.
file_put_contents($dir . '/media/' . $nameOf($third, 'png'), $third);
touch($dir . '/media/' . $nameOf($third, 'png'), 1_700_000_000);
file_put_contents($dir . '/media/' . $nameOf($pdf, 'pdf'), $pdf);
touch($dir . '/media/' . $nameOf($pdf, 'pdf'), 1_700_000_100);
// Not listed: another name, a hidden one, a folder named as a file.
file_put_contents($dir . '/media/notes.txt', 'x');
file_put_contents($dir . '/media/.' . $nameOf($logo, 'png') . '.tmp', 'x');
mkdir($dir . '/media/fedcba9876543210.png');
$db = TestDb::open('sqlite:' . $tmp . '/wge.sqlite');
$clock = $noon;
$now = static function () use (&$clock): int {
    return $clock += 1000;
};
$settings = ['icon' => '', 'image' => '', 'site' => ''];
$media = new Media($db, $dir, static function () use (&$settings): array {
    return $settings;
}, $now);
$schedules = new Schedules($db);
$api = new Api($db, $dir, $format, $renderer, $now, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: Data::fromDeclaration($decl), schedules: $schedules, media: $media);
$get = static function () use ($api): array {
    [$status, $body] = $api->handle('GET', '/api/media', '', []);
    return [$status, $body, array_column($body['files'] ?? [], null, 'file')];
};
$post = static fn (string $path, array $body) => $api->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$upload = static fn (string $bytes, mixed $name = null, string $kind = 'image') => $post('/api/media', ['data' => base64_encode($bytes)] + ($kind === 'image' ? [] : ['kind' => $kind]) + ($name === null ? [] : ['name' => $name]));

$before = $tables($db);
[$status, $body, $byFile] = $get();
check($status === 200 && $body['ok'] === true && $body['deletable'] === true && array_keys($byFile) === [$nameOf($pdf, 'pdf'), $nameOf($third, 'png')], 'the list is the files in media/ named as Api names them, newest first: ' . json_encode(array_keys($byFile)));
$t = $byFile[$nameOf($third, 'png')];
check($t === ['file' => $nameOf($third, 'png'), 'src' => '../media/' . $nameOf($third, 'png'), 'kind' => 'image', 'name' => null, 'bytes' => strlen($third), 'width' => 320, 'height' => 240, 'at' => 1_700_000_000_000, 'pages' => 0, 'usedBy' => [], 'settings' => []], 'one not in the table: no name, its time from the file, its size read from its first bytes: ' . json_encode($t));
$d = $byFile[$nameOf($pdf, 'pdf')];
check($d['kind'] === 'document' && !isset($d['width']) && $d['name'] === null && $d['bytes'] === strlen($pdf), 'a PDF is a document, without a size');
check($tables($db) === $before, 'listing makes no table and writes nothing');

[$status, $answer] = $upload($logo);
check($status === 200 && $answer === $plainAnswer && $tables($db) === $before, 'an upload without a name answers as before and makes no table');
// Its time, before the table: as a file uploaded a while ago (the clock here is not the files').
touch($dir . '/media/' . $nameOf($logo, 'png'), 1_700_000_050);
[$status, $answer] = $upload($photo, 'C:\\fakepath\\合成の 写真.png');
check($status === 200 && $answer === ['wge' => 1, 'ok' => true, 'src' => '../media/' . $nameOf($photo, 'png'), 'width' => 1600, 'height' => 1200], 'an upload with a name answers as before, byte for byte: ' . json_encode($answer));
check(in_array('media', $tables($db), true), 'the first named upload makes the table');
$rows = array_column($db->query('SELECT file, name, bytes, width, height, at FROM media')->fetchAll(PDO::FETCH_ASSOC), null, 'file');
check(count($rows) === 4 && $rows[$nameOf($third, 'png')]['name'] === null && (int) $rows[$nameOf($third, 'png')]['at'] === 1_700_000_000_000 && (int) $rows[$nameOf($third, 'png')]['width'] === 320 && $rows[$nameOf($pdf, 'pdf')]['width'] === null && $rows[$nameOf($logo, 'png')]['name'] === null, 'with it, every file already there gets its row: no name, its time and size: ' . json_encode($rows));
check($rows[$nameOf($photo, 'png')]['name'] === '合成の 写真.png' && (int) $rows[$nameOf($photo, 'png')]['bytes'] === strlen($photo), 'the upload\'s own row has its name (what followed the path)');
check(!isset($rows['fedcba9876543210.png']) && !isset($rows['notes.txt']), 'a folder named as a file, and other names, get none');
$at = (int) $rows[$nameOf($photo, 'png')]['at'];
$clock += 60_000;
$upload($photo, 'another.png');
$upload($logo, 'logo.png');
$rows = array_column($db->query('SELECT file, name, at FROM media')->fetchAll(PDO::FETCH_ASSOC), null, 'file');
check($rows[$nameOf($photo, 'png')]['name'] === '合成の 写真.png' && (int) $rows[$nameOf($photo, 'png')]['at'] === $at, 'the same bytes uploaded again keep the first name and time');
check($rows[$nameOf($logo, 'png')]['name'] === 'logo.png', 'a file with no name yet gets the one it comes with now');
$fourth = png(10, 10, 'fourth');
$upload($fourth);
$fifth = png(20, 20, 'fifth');
[$status] = $upload($fifth, '   ');
$rows = array_column($db->query('SELECT file, name FROM media')->fetchAll(PDO::FETCH_ASSOC), null, 'file');
check(array_key_exists($nameOf($fourth, 'png'), $rows) && $rows[$nameOf($fourth, 'png')]['name'] === null && $status === 200 && $rows[$nameOf($fifth, 'png')]['name'] === null, 'once the table is there, an upload without a name (or an empty one) gets a row without one');
[$status, $body] = $upload(png(30, 30, 'refused'), ['a']);
check($status === 400 && $body['reason'] === 'bad-request' && !is_file($dir . '/media/' . $nameOf(png(30, 30, 'refused'), 'png')), 'a name that is not a string is refused, and nothing is kept');
[$status, $answer] = $upload($pdf, '申込書.pdf', 'document');
check($status === 200 && $answer === ['wge' => 1, 'ok' => true, 'src' => '../media/' . $nameOf($pdf, 'pdf')], 'a PDF with a name answers as before');
[, , $byFile] = $get();
check($byFile[$nameOf($pdf, 'pdf')]['name'] === '申込書.pdf' && $byFile[$nameOf($photo, 'png')]['name'] === '合成の 写真.png' && $byFile[$nameOf($photo, 'png')]['width'] === 1600, 'the list says the names');
$order = array_keys($byFile);
check($order[0] === $nameOf($fifth, 'png') && end($order) === $nameOf($third, 'png'), 'newest first, the oldest file last: ' . json_encode($order) . ' fifth ' . $nameOf($fifth, 'png') . ' third ' . $nameOf($third, 'png') . ' ' . json_encode(array_column($byFile, 'at')));

// ------------------------------------------------- part 4: where each file is used

$n = static fn (string $bytes): string => $nameOf($bytes, 'png');
[$photoF, $logoF, $thirdF, $fourthF, $fifthF, $pdfF] = [$n($photo), $n($logo), $n($third), $n($fourth), $n($fifth), $nameOf($pdf, 'pdf')];
// A page published with the photo; its draft goes on without it.
$post('/api/pages/top/load', ['initialSource' => $page($image('../media/' . $photoF)), 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
$post('/api/pages/top/publish', ['revision' => 0]);
$post('/api/pages/top/draft', ['source' => $page(''), 'baseRevision' => 0]);
// A page whose draft has the logo; and a button to the PDF.
$post('/api/pages/about/load', ['initialSource' => $page($image('../media/' . $logoF) . "  <Button href=\"../media/{$pdfF}\">申込書（PDF）</Button>\n"), 'meta' => ['title' => '概要', 'path' => 'about.html']]);
// A page that had the fourth in a draft saved once, then replaced: it is left in a version kept.
$post('/api/pages/news/load', ['initialSource' => $page(''), 'meta' => ['title' => 'お知らせ', 'path' => 'news.html']]);
$post('/api/pages/news/draft', ['source' => $page($image('../media/' . $fourthF)), 'baseRevision' => 0]);
$post('/api/pages/news/draft', ['source' => $page(''), 'baseRevision' => 1]);
// The header, published with the logo.
$post('/api/pages/part-header/load', ['initialSource' => $page($image('../media/' . $logoF, '合成の祭'))]);
$post('/api/pages/part-header/publish', ['revision' => 0]);
// A thing of a data type, written as JSON with its slashes escaped.
$post('/api/pages/data-exhibitor-chorus/load', ['initialSource' => '{"v":1,"fields":{"name":"コーラス","photo":"..\\/media\\/' . $thirdF . '"}}', 'create' => true]);
// A page in the trash with the fifth.
$post('/api/pages/old/load', ['initialSource' => $page($image('../media/' . $fifthF)), 'meta' => ['title' => '古いページ', 'path' => 'old.html']]);
[$status] = $post('/api/pages/old/delete', []);
check($status === 200, 'a page with a picture is put in the trash');
[$status, , $byFile] = $get();
$top = $byFile[$photoF]['usedBy'][0] ?? [];
check($status === 200 && $byFile[$photoF]['pages'] === 1 && $top === ['id' => 'top', 'title' => 'トップ', 'kind' => 'page', 'how' => ['published']], 'the photo: in the version published, no more in the draft (the autosave keeps the draft as saved): ' . json_encode($byFile[$photoF]['usedBy']));
$logoUses = array_column($byFile[$logoF]['usedBy'], null, 'id');
check($byFile[$logoF]['pages'] === 2 && $logoUses['about']['how'] === ['draft'] && $logoUses['about']['title'] === '概要' && $logoUses['part-header'] === ['id' => 'part-header', 'title' => 'ヘッダー', 'kind' => 'part', 'how' => ['published', 'draft']], 'the logo: a draft, and the header (published, and its draft): ' . json_encode($byFile[$logoF]['usedBy']));
check($byFile[$pdfF]['usedBy'] === [['id' => 'about', 'title' => '概要', 'kind' => 'page', 'how' => ['draft']]], 'the PDF: the button\'s page');
check($byFile[$fourthF]['usedBy'] === [['id' => 'news', 'title' => 'お知らせ', 'kind' => 'page', 'how' => ['history']]], 'the fourth: only in a version kept (history): ' . json_encode($byFile[$fourthF]['usedBy']));
check($byFile[$thirdF]['usedBy'] === [['id' => 'data-exhibitor-chorus', 'title' => '出展：コーラス', 'kind' => 'entry', 'how' => ['draft']]], 'the third: a thing of a data type, though its JSON escapes the slashes: ' . json_encode($byFile[$thirdF]['usedBy']));
check($byFile[$fifthF]['usedBy'] === [['id' => 'old', 'title' => '古いページ', 'kind' => 'page', 'how' => ['draft'], 'deleted' => true]], 'the fifth: a page in the trash, said so');
// Scheduled: the about page's draft at a time to come, then the draft changed without the logo.
[$status] = $post('/api/pages/about/schedule', ['revision' => 0, 'at' => '2026-12-02T15:00']);
$post('/api/pages/about/draft', ['source' => $page(''), 'baseRevision' => 0]);
[, , $byFile] = $get();
$about = array_column($byFile[$logoF]['usedBy'], null, 'id')['about'] ?? [];
check($status === 200 && in_array('scheduled', $about['how'] ?? [], true) && !in_array('draft', $about['how'] ?? [], true), 'the about page\'s logo is in its schedule now, no more in its draft: ' . json_encode($about));
// Published again without the photo: it is left in the version published before only.
[$status] = $post('/api/pages/top/publish', ['revision' => 1]);
[, , $byFile] = $get();
check($status === 200 && ($byFile[$photoF]['usedBy'][0]['how'] ?? null) === ['history'], 'published again without it, the photo is in a version published before (history): ' . json_encode($byFile[$photoF]['usedBy']));
// The site's settings: the icon, and a value in site.json alone.
$sixth = png(512, 512, 'sixth');
$seventh = png(1200, 630, 'seventh');
$upload($sixth, 'icon.png');
$upload($seventh, 'ogp.png');
$settings = ['icon' => '/media/' . $n($sixth), 'image' => '', 'site' => '{"icon":"/media/' . $n($sixth) . '","image":"/media/' . $n($seventh) . '"}'];
[, , $byFile] = $get();
check($byFile[$n($sixth)]['settings'] === ['icon'] && $byFile[$n($sixth)]['pages'] === 0 && $byFile[$n($seventh)]['settings'] === ['site'], 'the settings: the icon as it is used, and a value kept in site.json alone');

// ------------------------------------------------- part 5: taking a file away

$refusedFor = static function (string $file) use ($post, $dir): array {
    [$status, $body] = $post('/api/media/' . $file . '/delete', []);
    return [$status === 409 && ($body['reason'] ?? null) === 'in-use' && is_file($dir . '/media/' . $file), $body];
};
foreach (['a version published before' => $photoF,'a draft and the header' => $logoF, 'a version kept only' => $fourthF, 'a thing of a data type' => $thirdF, 'the trash' => $fifthF, 'the button' => $pdfF, 'the icon' => $n($sixth), 'site.json' => $n($seventh)] as $what => $file) {
    [$ok, $body] = $refusedFor($file);
    check($ok, "one used in {$what} is not taken away (409 in-use, the file stays): " . json_encode($body, JSON_UNESCAPED_UNICODE));
}
[, $body] = $post('/api/media/' . $logoF . '/delete', []);
check($body['pages'] === 2 && count($body['usedBy']) === 2 && $body['settings'] === [], 'the refusal says where it is used, as the list does');
[, $body] = $post('/api/media/' . $n($sixth) . '/delete', []);
check($body['pages'] === 0 && $body['settings'] === ['icon'], 'and which setting');
// A picture only a part people made names (nocode-plugins.md §2.6): used by the part, said by its name
// to show, and not taken away (every page with the part would lose it).
$eighth = png(40, 40, 'eighth');
$upload($eighth, 'card.png');
$post('/api/pages/part-card/load', ['initialSource' => '<Image src="../media/' . $n($eighth) . "\" alt=\"\" slot=\"photo\" />\n", 'meta' => ['label' => 'カード']]);
[, , $byFile] = $get();
[$ok, $body] = $refusedFor($n($eighth));
check($ok && ($byFile[$n($eighth)]['usedBy'] ?? null) === [['id' => 'part-card', 'title' => 'カード', 'kind' => 'part', 'how' => ['draft']]], 'a picture only a part names is in use by the part, by its name, and not taken away: ' . json_encode($byFile[$n($eighth)]['usedBy'] ?? null, JSON_UNESCAPED_UNICODE));
// The schedule goes out: the about page's logo is in its version published now.
$clock = (new DateTimeImmutable('2026-12-02T15:01:00+09:00'))->getTimestamp() * 1000;
$done = $api->publishDue(20);
[, , $byFile] = $get();
$about = array_column($byFile[$logoF]['usedBy'], null, 'id')['about'] ?? [];
check(($done[0]['ok'] ?? false) && $about['how'] === ['published'], 'once its time came, the about page\'s logo is in the version published: ' . json_encode($about));

$unused = png(64, 64, 'unused');
$upload($unused, 'unused.png');
$clock += 1000;
[$status, $body] = $post('/api/media/' . $n($unused) . '/delete', []);
[, , $byFile] = $get();
check($status === 200 && $body === ['wge' => 1, 'ok' => true, 'deleted' => $n($unused)] && !is_file($dir . '/media/' . $n($unused)) && !isset($byFile[$n($unused)]), 'one nothing uses is taken away from media/ and the list');
check($db->query("SELECT COUNT(*) FROM media WHERE file = '" . $n($unused) . "'")->fetchColumn() === 0, 'with its row');
[$status, $body] = $post('/api/media/' . $n($unused) . '/delete', []);
check($status === 404 && $body['reason'] === 'not-found', 'one not there: 404');
[$status, $body] = $api->handle('GET', '/api/media/' . $photoF . '/delete', '', []);
check($status === 405, 'GET on the way: 405');
[$status] = $api->handle('POST', '/api/media/' . $photoF . '/delete', '{}', ['content-type' => 'application/json']);
check($status === 403 && is_file($dir . '/media/' . $photoF), 'without the editor\'s header: 403, as every POST');
// Paths: only a file's name inside media/ is ever a way in.
$outside = $tmp . '/outside.png';
file_put_contents($outside, $logo);
foreach (['/api/media/../outside.png/delete', '/api/media/..%2Foutside.png/delete', '/api/media/' . strtoupper(substr($photoF, 0, 16)) . '.png/delete', '/api/media/0123456789abcdef.svg/delete', '/api/media//tmp/x.png/delete', '/api/media/' . $photoF . '/x/delete', '/api/media/notes.txt/delete'] as $path) {
    [$status, $body] = $post($path, []);
    check($status === 404 && is_file($outside) && is_file($dir . '/media/notes.txt'), "not a file's name: {$path} is 404 and nothing goes ({$status})");
}
[$status, $body] = $media->delete('../outside.png', static fn (): array => []);
check($status === 404 && is_file($outside), 'nor when asked of Media itself');
// A link in media/ named as a file, to a file outside: neither listed nor taken away, nor what it points to.
$link = '0000000000000001.png';
$linked = @symlink($outside, $dir . '/media/' . $link);
if ($linked) {
    [, , $byFile] = $get();
    [$status, $body] = $post('/api/media/' . $link . '/delete', []);
    check(!isset($byFile[$link]) && $status === 409 && $body['reason'] === 'not-a-file' && is_link($dir . '/media/' . $link) && is_file($outside), 'a link named as a file is not listed, and neither it nor what it points to is taken away');
    unlink($dir . '/media/' . $link);
    @symlink($tmp . '/nowhere.png', $dir . '/media/' . $link);
    [$status, $body] = $post('/api/media/' . $link . '/delete', []);
    check($status === 409 && $body['reason'] === 'not-a-file' && is_link($dir . '/media/' . $link), 'nor a link to nothing');
    unlink($dir . '/media/' . $link);
} else {
    check(false, 'symlinks could be made here');
}
[$status, $body] = $post('/api/media/fedcba9876543210.png/delete', []);
check($status === 409 && $body['reason'] === 'not-a-file' && is_dir($dir . '/media/fedcba9876543210.png'), 'a folder named as a file is not taken away');
// media/ itself a link: nothing is listed, nothing is taken away.
$linkSite = $tmp . '/link-site';
mkdir($linkSite, 0775, true);
symlink($dir . '/media', $linkSite . '/media');
$linkMedia = new Media($db, $linkSite);
[$status, $body] = $linkMedia->delete($n($fourth), static fn (): array => []);
check($linkMedia->list(static fn (): array => []) === [] && $status === 409 && $body['reason'] === 'not-a-file' && is_file($dir . '/media/' . $n($fourth)), 'where media/ is a link, nothing is listed nor taken away');
// A server with editions: listed and chosen, never taken away there.
$edApi = new Api($db, $dir, $format, $renderer, $now, site: new Site('合成の祭', $schema), edition: ['id' => 'y2026', 'label' => '2026', 'state' => 'live'], media: $media);
$spare = png(8, 8, 'spare');
$edApi->handle('POST', '/api/media', json_encode(['data' => base64_encode($spare), 'name' => 'spare.png']), $json);
[$status, $body] = $edApi->handle('GET', '/api/media', '', []);
[$status2, $body2] = $edApi->handle('POST', '/api/media/' . $n($spare) . '/delete', '{}', $json);
check($status === 200 && $body['deletable'] === false && $status2 === 409 && $body2['reason'] === 'edition' && is_file($dir . '/media/' . $n($spare)), 'where the server keeps editions, the list says so and nothing is taken away');

// ------------------------------------------------- part 6: the site is written the same with the table as without it

// The same story on two sites: one whose uploads named their files (so the table is made), one whose did not.
$story = static function (string $name, bool $named) use ($tmp, $format, $renderer, $schema, $json, $logo, $photo, $pdf, $page, $image, $nameOf, $noon): array {
    $siteDir = $tmp . '/' . $name;
    mkdir($siteDir, 0775, true);
    $db = TestDb::open('sqlite:' . $tmp . '/' . $name . '.sqlite');
    $clock = $noon;
    $now = static function () use (&$clock): int {
        return $clock += 1000;
    };
    // The table's times from the wall clock: the pages' clock moves the same on both sites.
    $api = new Api($db, $siteDir, $format, $renderer, $now, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), schedules: new Schedules($db), media: new Media($db, $siteDir));
    $post = static fn (string $path, array $body) => $api->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
    $answers = [];
    foreach ([[$logo, 'logo.png', 'image'], [$photo, 'photo.png', 'image'], [$pdf, '申込書.pdf', 'document']] as [$bytes, $fileName, $kind]) {
        $answers[] = $post('/api/media', ['data' => base64_encode($bytes), 'kind' => $kind] + ($named ? ['name' => $fileName] : []));
    }
    $answers[] = $post('/api/pages/top/load', ['initialSource' => $page($image('../media/' . $nameOf($photo, 'png')) . "  <Button href=\"../media/{$nameOf($pdf, 'pdf')}\">申込書</Button>\n"), 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
    $answers[] = $post('/api/pages/top/publish', ['revision' => 0]);
    $answers[] = $post('/api/pages/part-header/load', ['initialSource' => $page($image('../media/' . $nameOf($logo, 'png'), '合成の祭'))]);
    $answers[] = $post('/api/pages/part-header/publish', ['revision' => 0]);
    $answers[] = $post('/api/pages/guide/load', ['initialSource' => $page($image('../media/' . $nameOf($logo, 'png'))), 'meta' => ['title' => '案内', 'path' => 'guide/index.html']]);
    $answers[] = $post('/api/pages/guide/schedule', ['revision' => 0, 'at' => '2026-12-02T13:00']);
    $clock = (new DateTimeImmutable('2026-12-02T13:01:00+09:00'))->getTimestamp() * 1000;
    $answers[] = $api->publishDue(20);
    $answers[] = $api->rebuildSite();
    $rows = [];
    foreach (['pages', 'versions', 'page_meta', 'site_files', 'schedules'] as $table) {
        $rows[$table] = $db->query("SELECT * FROM {$table} ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC);
    }
    return ['answers' => $answers, 'files' => filesOf($siteDir), 'rows' => $rows, 'tables' => $db->query("SELECT name FROM sqlite_master WHERE type IN ('table', 'index') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN)];
};
$withTable = $story('with-table', true);
$without = $story('without-table', false);
check($withTable['answers'] === $without['answers'], 'every answer is the same with the table as without it (uploads, publishing, the schedule, writing it again)');
check($withTable['files'] === $without['files'] && isset($withTable['files']['index.html'], $withTable['files']['guide/index.html'], $withTable['files']['media/' . $nameOf($pdf, 'pdf')]), 'the published folder is the same, byte for byte, after publishing, a schedule and writing it again: ' . json_encode(array_keys($withTable['files'])));
check($withTable['rows'] === $without['rows'], 'and so are the pages\' tables');
// SQLite lists its key's own index too; MySQL's ledger has only what the code made (mysql.md §2.4).
$mediaAdds = TestDb::onMysql() ? ['media'] : ['media', 'sqlite_autoindex_media_1'];
check(array_values(array_diff($withTable['tables'], $without['tables'])) === $mediaAdds && array_diff($without['tables'], $withTable['tables']) === [], 'the one difference is the table "media" (and its key\'s index): ' . json_encode([$withTable['tables'], $without['tables']]));

// ------------------------------------------------- part 7: a backup put back brings a file back, without its row

// A backup is a copy of SQLite's file, or on MySQL its tables' rows (mysql.md §4.2).
{
    $bkData = $tmp . '/bk-data';
    $bkSite = $tmp . '/bk-data/site';
    mkdir($bkSite, 0775, true);
    $bkDb = TestDb::open('sqlite:' . $bkData . '/wge.sqlite');
    $bkClock = $noon;
    $bkNow = static function () use (&$bkClock): int {
        return $bkClock += 1000;
    };
    $bkApi = new Api($bkDb, $bkSite, $format, $renderer, $bkNow, site: new Site('合成の祭', $schema), backups: new Backups($bkDb, $bkData, $bkSite, now: $bkNow), media: new Media($bkDb, $bkSite, null, $bkNow));
    $bkPost = static fn (string $path, array $body) => $bkApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
    $bkPost('/api/media', ['data' => base64_encode($logo), 'name' => 'logo.png']);
    [$status, $body] = $bkPost('/api/backups', []);
    $bkId = $body['backup']['id'] ?? '';
    check($status === 200 && $body['backup']['complete'] === true, 'a backup is taken with the named picture');
    $bkClock += 60_000;
    [$status] = $bkPost('/api/media/' . $nameOf($logo, 'png') . '/delete', []);
    check($status === 200 && !is_file($bkSite . '/media/' . $nameOf($logo, 'png')) && is_file($bkData . '/backups/media/' . $nameOf($logo, 'png')), 'taken away from the site, it stays in the backups (media.md §2.4)');
    $bkClock += 60_000;
    [$status, $body] = $bkPost('/api/backups/' . $bkId . '/restore', []);
    [, $listed] = $bkApi->handle('GET', '/api/media', '', []);
    check($status === 200 && is_file($bkSite . '/media/' . $nameOf($logo, 'png')) && ($listed['files'][0]['file'] ?? null) === $nameOf($logo, 'png') && $listed['files'][0]['name'] === null, 'putting the backup back brings the file back, listed without its name (the table is kept as it is): ' . json_encode($listed['files'] ?? null));
}
check(in_array('media', Backups::KEPT, true) && !in_array('media', Backups::RESTORED, true), 'the table is kept by a restore, as site_files');

// ------------------------------------------------- part 8: on its own (SiteAdmin::open and the table of ways)

$pw = ['admin' => 'admin-password-1', 'editor' => 'editor-password-1', 'writer' => 'writer-password-1'];
$host = '127.0.0.1:8770';
$saDir = $tmp . '/standalone';
mkdir($saDir . '/site', 0775, true);
$saDb = TestDb::open('sqlite:' . $saDir . '/wge.sqlite');
$saNow = static fn (): int => $noon;
$accounts = new Accounts($saDb, $saNow, hashOptions: ['cost' => 4]);
foreach ($pw as $role => $password) {
    $accounts->addUser($role, $role, $password);
}
$operator = static fn (string $key): string => '';
$schedules2 = new Schedules($saDb);
$cron = new Cron($saDb, $saDir);
$backups = new Backups($saDb, $saDir, $saDir . '/site', settingsFile: SiteAdmin::FILE);
$origins = ['http://127.0.0.1:8770'];
$open = static function () use ($packages, $saDir, $saDb, $format, $operator, $origins, $host, $schedules2, $cron, $backups): array|string {
    $screen = SiteAdmin::readScreen($saDir . '/' . SiteAdmin::FILE);
    return is_string($screen) ? $screen : SiteAdmin::open($packages, $saDir, $saDir . '/site', 'http://127.0.0.1:8771/', $saDb, $format, SiteAdmin::merged($operator, $screen), $origins, '', [$host], $schedules2, $cron, $backups);
};
$jar = [];
$sa = static function (string $method, string $target, mixed $body = null, string $as = 'admin') use ($open, $accounts, $saDb, $packages, $saDir, $origins, $operator, $saNow, &$jar, $json, $host, $pw): array {
    $opened = $open();
    $sa = new Standalone($accounts, $opened['api'], $saDb, $packages, $saDir . '/site', $origins, null, $saNow, copySamples: $opened['copySamples'], theme: $opened['theme'], forms: $opened['forms'], siteAdmin: new SiteAdmin($saDir, $operator, $open, $saDb, $packages . '/source'));
    if (!isset($jar[$as])) {
        [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => $as, 'password' => $pw[$as]]), ['host' => $host] + $json);
        preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'] ?? '', $m);
        $jar[$as] = $m[1] ?? '';
    }
    $h = ['host' => $host, 'cookie' => 'wge-session=' . $jar[$as]] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770'] : []);
    [$status, $headers, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $h);
    return [$status, json_decode($out, true)];
};
[$status, $body] = $sa('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶'], 'expectedHash' => null]);
check($status === 200, 'a site is chosen on the screen');
[$status, $body] = $sa('POST', '/api/media', ['data' => base64_encode($sixth), 'name' => 'icon.png'], 'writer');
[$status2, $body2] = $sa('POST', '/api/media', ['data' => base64_encode($unused), 'name' => 'unused.png'], 'writer');
check($status === 200 && $status2 === 200, 'a writer uploads');
[, $set] = $sa('GET', '/api/settings');
[$status, $body] = $sa('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'icon' => '/media/' . $n($sixth)], 'expectedHash' => $set['hash']]);
check($status === 200, 'the icon is set on the screen');
[$status, $body] = $sa('GET', '/api/media', null, 'writer');
$byFile = array_column($body['files'] ?? [], null, 'file');
check($status === 200 && ($byFile[$n($sixth)]['name'] ?? null) === 'icon.png' && $byFile[$n($sixth)]['settings'] === ['icon'] && $byFile[$n($unused)]['settings'] === [], 'a writer lists them: the icon set on the screen is used by the settings');
[$status, $body] = $sa('POST', '/api/media/' . $n($unused) . '/delete', [], 'writer');
check($status === 403 && $body['need'] === 'publish' && is_file($saDir . '/site/media/' . $n($unused)), 'a writer may not take one away (it goes from the site at once, for good)');
[$status, $body] = $sa('POST', '/api/media/' . $n($sixth) . '/delete', [], 'editor');
check($status === 409 && $body['reason'] === 'in-use' && $body['settings'] === ['icon'], 'an editor may not take the icon away');
// Set on the screen and hidden by the operator's value: still used (site.json keeps it).
$operator2 = static fn (string $key): string => $key === 'icon' ? '/img/icon.png' : '';
$merged = SiteAdmin::merged($operator2, SiteAdmin::readScreen($saDir . '/' . SiteAdmin::FILE));
$opened = SiteAdmin::open($packages, $saDir, $saDir . '/site', 'http://127.0.0.1:8771/', $saDb, $format, $merged, $origins, '', [$host], $schedules2, $cron, $backups);
[$status, $body] = $opened['api']->handle('POST', '/api/media/' . $n($sixth) . '/delete', '{}', ['host' => $host] + $json);
check($status === 409 && $body['settings'] === ['site'], 'an icon the operator\'s value hides is still used (site.json keeps it)');
[$status, $body] = $sa('POST', '/api/media/' . $n($unused) . '/delete', [], 'editor');
check($status === 200 && !is_file($saDir . '/site/media/' . $n($unused)), 'an editor takes away one nothing uses');
$opened = null;

// A blog post's featured picture (blog.md §15): a use of its post, as the post is now (published or a
// draft), never taken away while set; taken away once nothing names it.
$fiDir = $tmp . '/featured';
mkdir($fiDir);
$fiDb = TestDb::open('sqlite:' . $tmp . '/featured.sqlite');
$fiMedia = new Media($fiDb, $fiDir, static fn (): array => ['icon' => '', 'image' => '', 'site' => ''], $now);
$fiApi = new Api($fiDb, $fiDir, $format, $renderer, $now, siteUrl: 'https://site.example/', blog: new Blog('合成のお知らせ', $format, $renderer, 'https://site.example/'), media: $fiMedia);
$fip = static fn (string $path, array $body) => $fiApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$fiFile = basename((string) ($fip('/api/media', ['data' => base64_encode(png(400, 300, 'featured'))])[1]['src'] ?? ''));
$fiUses = static function () use ($fiApi, $fiFile): array {
    [, $body] = $fiApi->handle('GET', '/api/media', '', []);
    return array_column($body['files'] ?? [], null, 'file')[$fiFile]['usedBy'] ?? ['none'];
};
$fip('/api/pages/20261201-aaaa/load', ['initialSource' => "<Text>写真の無い記事</Text>\n", 'meta' => ['title' => '合成の記事', 'date' => '2026-12-01']]);
check($fiUses() === [], 'uploaded, named by nothing yet');
$fip('/api/pages/20261201-aaaa/meta', ['title' => '合成の記事', 'date' => '2026-12-01', 'featured' => $fiFile]);
check($fiUses() === [['id' => '20261201-aaaa', 'title' => '合成の記事', 'kind' => 'post', 'how' => ['draft']]], 'a draft post\'s featured picture: used by it, as a draft: ' . json_encode($fiUses(), JSON_UNESCAPED_UNICODE));
$fip('/api/pages/20261201-aaaa/publish', ['revision' => 0]);
check(($fiUses()[0]['how'] ?? null) === ['published'], 'published: as published');
[$status, $body] = $fip('/api/media/' . $fiFile . '/delete', []);
check($status === 409 && ($body['reason'] ?? null) === 'in-use' && is_file($fiDir . '/media/' . $fiFile), 'never taken away while it is the featured picture (409 in-use): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
$fip('/api/pages/20261201-aaaa/meta', ['title' => '合成の記事', 'date' => '2026-12-01', 'featured' => '']);
[$status] = $fip('/api/media/' . $fiFile . '/delete', []);
check($status === 200 && !is_file($fiDir . '/media/' . $fiFile), 'cleared, it is taken away as any other');
$fiApi = $fiMedia = $fiDb = null;

$api = $edApi = $media = $linkMedia = $bkApi = $db = $bkDb = $saDb = $oldDb = $old = $accounts = $backups = $cron = null;
removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (media): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
