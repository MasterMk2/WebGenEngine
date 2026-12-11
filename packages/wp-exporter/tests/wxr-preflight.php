<?php
// WGE's check of a WordPress export (WpImport's dry run, docs/design/wp-import.md §5.1) run on each WXR
// file given, in a site of pages with a blog in memory, so that the files the migration plugin writes can
// be checked to pass it. Prints one line per file; exits 1 when one is refused.
// Used by run-wp.sh, with php:8.3-apache as WGE runs. Usage: php wxr-preflight.php <packages folder> <file.xml>…

declare(strict_types=1);

$packages = $argv[1] ?? '';
foreach (['source/php/SourceFormat.php', 'source/php/Renderer.php', 'server/PageStore.php', 'server/Api.php', 'server/Taxonomy.php', 'server/Blog.php', 'server/Site.php', 'server/Data.php', 'server/Plugins.php', 'server/StaticFiles.php', 'server/Accounts.php', 'server/Htaccess.php', 'server/Standalone.php', 'server/Schedules.php', 'server/Backups.php', 'server/Wxr.php', 'server/WpContent.php', 'server/PhpSerialized.php', 'server/WpData.php', 'server/WpImport.php'] as $f) {
    require $packages . '/' . $f;
}

$format = WebGenEngine\Source\SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = WebGenEngine\Source\Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true);
$failed = 0;
foreach (array_slice($argv, 2) as $file) {
    $db = WebGenEngine\Server\PageStore::openDatabase('sqlite::memory:');
    $api = new WebGenEngine\Server\Api($db, sys_get_temp_dir() . '/wge-preflight-' . bin2hex(random_bytes(3)), $format, $renderer, null, siteUrl: 'https://new.example.com/', blog: new WebGenEngine\Server\Blog('b', $format, $renderer, 'https://new.example.com/blog/'), site: new WebGenEngine\Server\Site('s', $schema));
    $imp = new WebGenEngine\Server\WpImport($db, $api, $format);
    $body = json_encode(['name' => basename($file), 'data' => base64_encode((string) file_get_contents($file)), 'dryRun' => true]);
    [$status, $answer] = $imp->handle('POST', '/api/import', $body, 'chief');
    if ($status !== 200) {
        $failed++;
    }
    $counts = $answer['report']['counts'] ?? null;
    echo basename($file) . ': ' . $status . ' ' . json_encode($counts ?? ($answer['code'] ?? null), JSON_UNESCAPED_UNICODE) . ' ' . json_encode($answer['report']['others'] ?? ($answer['message'] ?? ''), JSON_UNESCAPED_UNICODE) . "\n";
}
exit($failed > 0 ? 1 : 0);
