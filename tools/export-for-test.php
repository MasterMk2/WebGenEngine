<?php
// Take the pages, theme, types and images of one WGE site (an edition's data folder) out for a test copy,
// leaving everything about people behind: accounts, password hashes, second factors, sessions, sign-in
// logs, keys, what the contact form took and who it mails. Reads the site; writes only into OUT.
//
//   php export-for-test.php <WGE_DATA> <WGE_SITE_DIR> <OUT>
//   tar czf wge-2026-copy.tar.gz -C <OUT> .
//
// OUT must not exist yet. Needs PHP 8.1+ with pdo_sqlite.

declare(strict_types=1);

if ($argc !== 4) {
    fwrite(STDERR, "usage: php export-for-test.php <WGE_DATA> <WGE_SITE_DIR> <OUT>\n");
    exit(2);
}
[, $data, $site, $out] = $argv;
$db = rtrim($data, '/') . '/wge.sqlite';
if (!is_file($db)) {
    fwrite(STDERR, "no wge.sqlite in $data\n");
    exit(1);
}
if (file_exists($out)) {
    fwrite(STDERR, "$out already exists\n");
    exit(1);
}

// The site's own tables. Nothing about people is in these but an "actor" column, which is blanked.
const TABLES = [
    'pages', 'versions', 'page_meta', 'deleted_pages', 'page_lang', 'part_meta', 'page_layout',
    'post_titles', 'site_files', 'raw_html', 'redirects', 'media', 'design_draft', 'design_versions', 'plugin_state',
];
const BLANK = ['actor'];

$src = new PDO('sqlite:' . $db, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
]);
mkdir($out, 0700, true);
$dst = new PDO('sqlite:' . $out . '/wge.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dst->exec('BEGIN');
$counts = [];
$schema = $src->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?");
foreach (TABLES as $table) {
    $schema->execute([$table]);
    $sql = $schema->fetchColumn();
    if (!is_string($sql)) {
        continue; // this version of WGE has no such table
    }
    $dst->exec($sql);
    $columns = array_column($src->query("PRAGMA table_info(\"$table\")")->fetchAll(PDO::FETCH_ASSOC), 'name');
    $quoted = implode(', ', array_map(static fn ($c) => '"' . $c . '"', $columns));
    $marks = implode(', ', array_fill(0, count($columns), '?'));
    $insert = $dst->prepare("INSERT INTO \"$table\" ($quoted) VALUES ($marks)");
    $n = 0;
    foreach ($src->query("SELECT $quoted FROM \"$table\"", PDO::FETCH_ASSOC) as $row) {
        foreach (BLANK as $c) {
            if (array_key_exists($c, $row)) {
                $row[$c] = '';
            }
        }
        $insert->execute(array_values($row));
        $n++;
    }
    $counts[$table] = $n;
}
$dst->exec('COMMIT');

foreach (['theme.json', 'types.json'] as $file) {
    if (is_file("$data/$file")) {
        copy("$data/$file", "$out/$file");
    }
}
$media = rtrim($site, '/') . '/media';
$files = 0;
if (is_dir($media)) {
    mkdir("$out/media", 0700);
    foreach (new DirectoryIterator($media) as $f) {
        if ($f->isFile() && !$f->isLink()) {
            copy($f->getPathname(), "$out/media/" . $f->getFilename());
            $files++;
        }
    }
}
// The plugins the site has (their code is WGE's own; only which ones are on goes with the table above).
$plugins = is_dir("$data/plugins") ? array_values(array_diff(scandir("$data/plugins"), ['.', '..'])) : [];
file_put_contents("$out/export.json", json_encode([
    'tables' => $counts, 'mediaFiles' => $files, 'plugins' => $plugins,
    'theme' => is_file("$out/theme.json"), 'types' => is_file("$out/types.json"),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
echo file_get_contents("$out/export.json");
echo "next: tar czf wge-2026-copy.tar.gz -C " . escapeshellarg($out) . " .\n";
