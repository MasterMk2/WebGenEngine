<?php
// Checks a plugin's folder as WebGenEngine reads it (docs/design/nocode-plugins.md §4.8), writing nothing:
// what the server says of it put in the data folder's plugins/ (Plugins::open, the very reading of the
// site on its own: plugin.json, its scripts, its parts' definitions and pictures, its rules), what it says
// behind a front and under router.php (no parts nor rules there), and whether an admin could add it from
// the screen (no scripts, not the id of one of WebGenEngine's own, within PluginFiles::ADDED_LIMITS). Then
// what it adds, its rights in the words the admin approves, and notes: files plugin.json does not name,
// the other sites its parts show, a rule's draft that goes in a data type the plugin does not declare.
// The server stops at the first problem it finds; so does this: fix it and check again.
//
//   php tools/check-plugin.php <plugin folder> [--json]
//
// Exit status: 0 the server reads it, 1 it does not, 2 it could not be checked (no such folder, usage).

declare(strict_types=1);

require __DIR__ . '/../packages/source/php/SourceFormat.php';
require __DIR__ . '/../packages/source/php/Renderer.php';
require __DIR__ . '/../packages/server/Site.php';
require __DIR__ . '/../packages/server/Data.php';
require __DIR__ . '/../packages/server/Api.php';
require __DIR__ . '/../packages/server/Plugins.php';
require __DIR__ . '/../packages/server/FormRules.php';
require __DIR__ . '/../packages/server/PluginFiles.php';

use WebGenEngine\Server\PluginFiles;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Source\SourceFormat;

const USAGE = "usage: php tools/check-plugin.php <plugin folder> [--json]\n";

/** Says $message (and the usage) and stops with 2: nothing was checked. */
function cannot(string $message, bool $usage = false): never
{
    fwrite(STDERR, 'check-plugin: ' . $message . "\n" . ($usage ? USAGE : ''));
    exit(2);
}

/**
 * The plugin $id of $parent as the server reads it: its row of the list (Plugins::resolve), or null when
 * it is not read at all (a name starting with ".", more than Plugins::MAX_PLUGINS folders beside it).
 *
 * @return array{0: Plugins, 1: ?array<string, mixed>}
 */
function readAs(string $parent, string $id, ?SourceFormat $format, bool $rules): array
{
    $plugins = Plugins::open(new PDO('sqlite::memory:'), $parent, null, null, false, null, $format, $rules);
    return [$plugins, array_column($plugins->resolve()['list'], null, 'id')[$id] ?? null];
}

/** The files of $folder and below (by their names in it), but those whose names start with "." and what is in such a folder. @return list<string> */
function filesIn(string $folder, string $prefix = ''): array
{
    $out = [];
    foreach (scandir($folder) ?: [] as $name) {
        if ($name === '' || $name[0] === '.') {
            continue;
        }
        $path = $folder . '/' . $name;
        if (is_dir($path) && !is_link($path)) {
            array_push($out, ...filesIn($path, $prefix . $name . '/'));
        } else {
            $out[] = $prefix . $name;
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

$json = false;
$folder = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--json') {
        $json = true;
    } elseif ($folder === null && $arg !== '' && !str_starts_with($arg, '--')) {
        $folder = $arg;
    } else {
        cannot('unknown argument: ' . $arg, true);
    }
}
if ($folder === null) {
    cannot('give the folder of the plugin (the one with plugin.json)', true);
}
$path = rtrim($folder, '/\\');
if ($path === '' || in_array(basename($path), ['', '.', '..'], true)) {
    $path = (string) realpath($folder === '' ? '.' : $folder);
}
if (!file_exists($path) && !is_link($path)) {
    cannot("{$folder} is not there");
}
if (!is_dir($path)) {
    cannot("{$folder} is not a folder");
}
$id = basename($path);
$parent = realpath(dirname($path));
if ($parent === false) {
    cannot("cannot read the folder {$folder} is in");
}
$format = SourceFormat::fromSchemaFile(__DIR__ . '/../packages/source/schema.json');

// The site on its own (standalone-entry.php, SiteAdmin): parts and rules read. Then behind a front and under
// router.php, which read neither.
[$plugins, $row] = readAs($parent, $id, $format, true);
if ($row === null) {
    cannot("the server does not read {$id}: a folder whose name starts with \".\" is never read, nor one past the " . Plugins::MAX_PLUGINS . ' first of its folder (move it to a folder of its own)');
}
[, $plainRow] = readAs($parent, $id, null, false);
$problem = $row['state'] === 'broken' ? $row['problem'] : null;
$plain = ($plainRow['state'] ?? 'broken') === 'broken' ? ($plainRow['problem'] ?? ['key' => '', 'message' => '']) : null;

$out = [
    'ok' => $problem === null,
    'id' => $id,
    'problem' => $problem,
    'plain' => ['ok' => $plain === null, 'problem' => $plain],
    'import' => ['ok' => false, 'reasons' => []],
    'plugin' => null,
    'notes' => [],
];

if ($problem === null) {
    $text = (string) file_get_contents($path . '/plugin.json');
    $manifest = json_decode($text, true);
    $rights = array_column($row['permissions'], 'id');
    // Turned on in this database of its own, to have what it adds as the site would: its parts' slots,
    // pictures and other sites, its rules as they run, its data types. Alone, nothing can clash with it.
    $on = $plugins->enable($id, $rights, time()) === null ? $plugins->resolve() : null;
    $parts = array_filter($on['parts'] ?? [], static fn (array $p): bool => $p['plugin'] === $id);
    $out['plugin'] = [
        'name' => $row['name'],
        'description' => $row['description'],
        'version' => $row['version'],
        'permissions' => $row['permissions'],
        'types' => $row['types'],
        'parts' => array_values(array_map(static fn (array $p): array => ['name' => $p['name'], 'label' => $p['label'], 'slots' => $p['slots'], 'media' => array_map('strval', array_keys($p['media'])), 'external' => $p['external']], $parts)),
        'rules' => array_map(static fn (array $r): array => ['id' => $r['id'], 'label' => $r['label'], 'enabled' => $r['enabled'] ?? true, 'form' => $r['on']['form'], 'do' => $r['do']], $row['rules'] ?? []),
        'scripts' => $row['scripts'],
    ];

    // Added from the screen (PluginFiles::plan): the same reading of plugin.json, with no scripts; never
    // the id of one of WebGenEngine's own; its definitions and files within the limits.
    [, $refused] = Plugins::decode($id, $text, true, true);
    if ($refused !== null) {
        $out['import']['reasons'][] = $refused[0] === 'scripts' ? PluginFiles::MESSAGES['scripts'] : "plugin.json の {$refused[0]}: {$refused[1]}";
    }
    if (isset(Plugins::BUNDLED[$id])) {
        $out['import']['reasons'][] = 'WebGenEngine に同梱のプラグインと同じ id のため、画面からはインポートできません。';
    }
    // What an import writes (plugin.json, the parts' definitions, the pictures they use), and what the server reads.
    $written = ['plugin.json' => true];
    $definitions = 0;
    foreach ($manifest['parts'] ?? [] as $p) {
        $written[$p['file']] = true;
        $definitions += (int) filesize($path . '/' . $p['file']);
    }
    foreach ($parts as $p) {
        foreach (array_keys($p['media']) as $m) {
            $written['media/' . $m] = true;
        }
    }
    $named = $written + array_fill_keys(array_column($manifest['scripts'] ?? [], 'file'), true);
    $limits = PluginFiles::ADDED_LIMITS;
    if ($definitions > $limits['definitions']) {
        $out['import']['reasons'][] = '共通パーツの定義が合わせて大きすぎるため、画面からはインポートできません（' . number_format($limits['definitions']) . ' バイトまでです）。';
    }
    $size = array_sum(array_map(static fn (string $f): int => (int) filesize($path . '/' . $f), array_keys($written)));
    if ($size > $limits['plugin']) {
        $out['import']['reasons'][] = 'プラグインのファイルが合わせて大きすぎるため、画面からはインポートできません（' . number_format($limits['plugin']) . ' バイトまでです）。';
    }
    $out['import']['ok'] = $out['import']['reasons'] === [];

    // The notes: what is there and not read, what its parts show of other sites, where a draft goes.
    $unread = array_values(array_filter(filesIn($path), static fn (string $f): bool => !isset($named[$f])));
    if ($unread !== []) {
        $shown = array_slice($unread, 0, 20);
        $out['notes'][] = 'plugin.json に書かれていないため読み込まないファイル: ' . implode('、', $shown) . (count($unread) > 20 ? '、ほか ' . (count($unread) - 20) . ' 個' : '') . '。';
    }
    $hosts = array_values(array_unique(array_merge([], ...array_map(static fn (array $p): array => $p['external'], array_values($parts)))));
    if ($hosts !== []) {
        sort($hosts, SORT_STRING);
        $out['notes'][] = '共通パーツが、ほかのサイトの画像・埋め込みを表示するか、ほかのサイトへリンクします: ' . implode('、', array_map(static fn (string $h): string => str_starts_with($h, '?') ? '（表示できない名前）' : $h, $hosts)) . '。インポートの事前チェックでも管理者に示します。';
    }
    foreach ($row['rules'] ?? [] as $r) {
        foreach ($r['do'] as $a) {
            if ($a['action'] === 'entry' && !isset($a['typeLabel'])) {
                $out['notes'][] = "ルール「{$r['label']}」の下書きは、このプラグインに無いデータの種類 {$a['type']} に作ります。サイトにその種類が無いと、下書きは作られません。";
            }
        }
    }
    if (isset($manifest['rules'])) {
        $out['notes'][] = 'ルールは、サイトの公開中のフォームの名前（on.form）と欄の識別名で動きます。サイトに無いフォーム・欄は、インポートの事前チェックで知らせます。';
    }
}

if ($json) {
    fwrite(STDOUT, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    exit($problem === null ? 0 : 1);
}

$lines = [];
if ($problem !== null) {
    $lines[] = "check-plugin: {$id} は読めません";
    $lines[] = '  ' . ($problem['key'] === 'plugin.json' ? 'plugin.json' : "plugin.json の {$problem['key']}") . ": {$problem['message']}";
    $lines[] = '  （WGE は最初に見つけた 1 つで止まります。直したら、もう一度確かめてください）';
} else {
    $p = $out['plugin'];
    $lines[] = "check-plugin: {$id}「{$p['name']}」" . ($p['version'] !== '' ? "（{$p['version']}）" : '') . 'は読めます';
    $lines[] = '  サーバーのデータのフォルダの plugins/ に置いたとき: 読めます（管理者が権限を許可すると有効になります）';
    $lines[] = '  画面からのインポート: ' . ($out['import']['ok'] ? 'できます' : 'できません — ' . implode(' ', $out['import']['reasons']));
    $lines[] = '  フロントの後ろ・router.php（開発用のサーバー）: ' . ($plain === null ? '読めます' : "読めません — {$plain['message']}");
    $lines[] = '求める権限（管理者に示す言葉）:';
    foreach ($p['permissions'] as $r) {
        $lines[] = "  {$r['id']}: {$r['label']}";
    }
    foreach ($p['types'] as $t) {
        $lines[] = "データの種類: {$t['id']}「{$t['label']}」";
    }
    foreach ($p['parts'] as $part) {
        $slots = implode('、', array_map(static fn (array $s): string => "{$s['name']}「{$s['label']}」", $part['slots']));
        $lines[] = "共通パーツ: {$part['name']}「{$part['label']}」" . ($slots === '' ? '' : " 差し込み口: {$slots}") . ($part['media'] === [] ? '' : ' 画像・PDF: ' . count($part['media']) . ' 個');
    }
    foreach ($p['rules'] as $r) {
        $what = implode('、', array_map(static fn (array $a): string => $a['action'] === 'notify' ? "メールで知らせる（件名「{$a['subject']}」）" : 'データの下書きを作る（' . ($a['typeLabel'] ?? $a['type']) . '）', $r['do']));
        $lines[] = "ルール: {$r['id']}「{$r['label']}」 フォーム {$r['form']} が送信されたとき: {$what}" . ($r['enabled'] ? '' : '（止めてあります）');
    }
    foreach ($p['scripts'] as $s) {
        $lines[] = "スクリプト: {$s['file']}（{$s['on']}）";
    }
    if ($out['notes'] !== []) {
        $lines[] = '注意:';
        foreach ($out['notes'] as $n) {
            $lines[] = "  - {$n}";
        }
    }
}
fwrite(STDOUT, implode("\n", $lines) . "\n");
exit($problem === null ? 0 : 1);
