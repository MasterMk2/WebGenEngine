<?php
// Development server for the editor with the PHP save API, using PHP's built-in server:
//   php -S 0.0.0.0:8080 -t packages packages/server/router.php
// (run-dev.sh starts it in Docker, published on 127.0.0.1 only). It serves the editor
// and the source packages as static files, the API under /api/, and the published site
// under /site/. Nothing else is served, and no other PHP file is ever run from a URL.
//
// Not for a public server: there are no accounts here, so anyone who can open it can save
// and publish (Html content is sanitized on publish, rendering.md §7). Keep it on 127.0.0.1.
// To run behind an app that signs its users in, use trusted-front.php (server.md §6).

declare(strict_types=1);

// The language of what is answered, as standalone-entry.php sets it (admin-english.md §30).
require_once __DIR__ . '/Words.php';
\WebGenEngine\Server\Words::speak(\WebGenEngine\Server\Words::forServer($_SERVER));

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
require __DIR__ . '/Design.php';
require __DIR__ . '/../source/php/Fonts.php';
require __DIR__ . '/Media.php';

use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\Db;
use WebGenEngine\Server\Design;
use WebGenEngine\Server\Media;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\StaticFiles;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

$packages = dirname(__DIR__);
$data = getenv('WGE_DATA') ?: __DIR__ . '/data';
$site = $data . '/site';
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

if ($path === '/') {
    header('Location: /editor/', true, 302);
    return true;
}

if (str_starts_with($path, '/api/')) {
    if (!is_dir($data)) {
        mkdir($data, 0775, true);
    }
    $db = Db::open($data, null, null);
    // The port the browser uses, which differs from the container's (run-dev.sh sets it).
    $port = getenv('WGE_PORT') ?: '8766';
    $format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
    // The fonts admins chose on the screen, over the theme, as with trusted-front.php (design.md).
    $design = devDesign($db, $data, $packages);
    $renderer = Renderer::fromFiles($packages . '/source', devTheme($data))->withTheme($design->theme(...));
    // The layouts' rules in style.css while the site uses layouts or their parts (rendering.md §7.21).
    $renderer = $renderer->withLayoutStyles(static fn (): bool => Api::layoutsUsed($db));
    // WGE_BLOG_TITLE makes the site a blog, and WGE_SITE_NAME a site of pages, as with trusted-front.php.
    $blogTitle = trim((string) getenv('WGE_BLOG_TITLE'));
    $siteName = trim((string) getenv('WGE_SITE_NAME'));
    // WGE_SITE_LANGS gives a site its languages (i18n.md §1); a wrong one fails loudly here.
    $siteLangs = $siteName === '' ? '' : trim((string) getenv('WGE_SITE_LANGS'));
    $langs = $siteLangs === '' ? null : (Site::parseLangs($siteLangs) ?? throw new RuntimeException('WGE_SITE_LANGS must be ja,en or en,ja'));
    // WGE_SITE_NAME_EN and the like: the site's name in its other languages, as with trusted-front.php.
    $names = Site::parseNames($langs, static fn (string $lang): string => (string) getenv('WGE_SITE_NAME_' . strtoupper($lang)));
    if (is_string($names)) {
        throw new RuntimeException($names);
    }
    // WGE_SITE_URL as with trusted-front.php, so the canonical address, the sitemap and the plugins'
    // scripts' source can be tried here (the server still answers 127.0.0.1 only, run-dev.sh).
    $siteUrl = getenv('WGE_SITE_URL') ?: null;
    if ($siteUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $siteUrl) !== 1) {
        throw new RuntimeException('WGE_SITE_URL must be an http:// or https:// address');
    }
    $blogUrl = $siteName !== '' && $siteUrl !== null ? rtrim($siteUrl, '/') . '/blog/' : $siteUrl;
    // The site's icon, share picture and pages' type (site.md §10), as with trusted-front.php.
    $share = $siteName === '' ? [] : Site::parseShare(trim((string) getenv('WGE_SITE_ICON')), trim((string) getenv('WGE_SITE_IMAGE')), trim((string) getenv('WGE_SITE_PAGE_TYPE')));
    if (is_string($share)) {
        throw new RuntimeException($share);
    }
    // A site's data types (data.md §2); a wrong declaration fails loudly here. Plugins as in trusted-front.php.
    $declared = $siteName !== '' && is_file($data . '/types.json') ? json_decode((string) file_get_contents($data . '/types.json'), true, 64, JSON_THROW_ON_ERROR) : null;
    $types = $declared === null ? null : Data::fromDeclaration($declared);
    $plugins = $siteName !== '' && is_dir($data . '/plugins') ? Plugins::open($db, $data . '/plugins', $declared) : null;
    if ($plugins !== null) {
        $types = $plugins->resolve()['data'];
    }
    $api = new Api(
        $db,
        $site,
        $format,
        $renderer,
        siteUrl: $siteUrl,
        hosts: ["127.0.0.1:{$port}", "localhost:{$port}"],
        blog: $blogTitle === '' ? null : new Blog($blogTitle, $format, $renderer, $blogUrl),
        site: $siteName === '' ? null : new Site($siteName, json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR), $langs, $share, $names),
        data: $types,
        plugins: $plugins,
        design: $design,
        // The uploaded files to choose again (media.md), with the icon and share picture of the environment.
        media: new Media($db, $site, static fn (): array => ['icon' => (string) getenv('WGE_SITE_ICON'), 'image' => (string) getenv('WGE_SITE_IMAGE')]),
    );
    $headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
    [$status, $body] = $api->handle($_SERVER['REQUEST_METHOD'], $path, (string) file_get_contents('php://input'), $headers);
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    return true;
}

// The editor's preview uses the site's theme with its design, as trusted-front.php does (rendering.md
// §4, design.md §7). Without a database yet, there is no design.
if ($path === '/source/theme.json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $theme = devTheme($data) ?? json_decode((string) file_get_contents($packages . '/source/theme.default.json'), true);
    if (is_file($data . '/wge.sqlite')) {
        $theme = devDesign(Db::open($data, null, null), $data, $packages)->theme();
    }
    echo json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    return true;
}

if (preg_match('#^/site/(.*)$#D', $path, $m) === 1) {
    // Until there is a media library, the sample page's images come from the editor's sample folder.
    // The site's sitemap.xml and the blog's feed are given out here too, so they can be opened as on
    // the real site; the editor's and source packages' files stay as StaticFiles lists them.
    if (str_starts_with($m[1], 'sample/')) {
        StaticFiles::send($packages . '/editor', $m[1]);
    } else {
        StaticFiles::send($site, $m[1], ['xml' => 'application/xml; charset=utf-8']);
    }
    return true;
}

// Images and PDFs saved from the editor (../media/… from the editor and from pages one folder down).
if (preg_match('#^/(?:site/)?media/([0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf))$#D', $path, $m) === 1) {
    StaticFiles::send($site . '/media', $m[1]);
    return true;
}

// No plugin's screen here (plugin-admin-ui.md §4.1, as behind a front): nothing of its way is an
// editor's file. Judged on the request as it came and as decoded, in any case of its letters; and, as
// Standalone and a front, no file by a path with "//" in it (/editor//plugin-ui/… is the way's files).
if (str_starts_with(strtolower((string) ($_SERVER['REQUEST_URI'] ?? '')), '/editor/plugin-ui/') || str_starts_with(strtolower($path), '/editor/plugin-ui/') || str_contains($path, '//')) {
    http_response_code(404);
    return true;
}

if (preg_match('#^/(editor|source)/(.*)$#D', $path, $m) === 1) {
    StaticFiles::send($packages . '/' . $m[1], $m[2]);
    return true;
}

http_response_code(404);
return true;

// WGE_DATA/theme.json, the site's own theme, or null for the default one.
function devTheme(string $data): ?array
{
    $file = $data . '/theme.json';
    if (!is_file($file)) {
        return null;
    }
    // As the entries read it: what this version does not know left out (updates.md §11).
    $schema = json_decode((string) file_get_contents(dirname(__DIR__) . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
    return Renderer::knownTheme($schema, json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR))[0];
}

// The site's design over its theme (design.md).
function devDesign(PDO $db, string $data, string $packages): Design
{
    return Design::open($db, $packages . '/source', devTheme($data));
}
