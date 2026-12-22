<?php
// Checks a plugin's folder as WebGenEngine reads it (docs/design/nocode-plugins.md §4.8): what the server
// says of it put in the data folder's plugins/ (Plugins::open, the very reading of the site on its own:
// plugin.json, its scripts, its parts' definitions and pictures, its rules), what it says behind a front
// and under router.php (no parts nor rules there), and whether an admin could add it from the screen (no
// scripts, not the id of one of WebGenEngine's own, within PluginFiles::ADDED_LIMITS). Then what it adds,
// its rights in the words the admin approves, and notes: files plugin.json does not name, the other sites
// its parts show, a rule's draft that goes in a data type the plugin does not declare. The server stops at
// the first problem it finds; so does this: fix it and check again.
//
//   php tools/check-plugin.php <plugin folder> [--json] [--preview=<folder>] [--try=<submission.json>]
//
// --preview: its parts drawn as a page that places them is written (Parts::expand, the renderer), each as
// defined and with words in the slots a page fills with words, in a folder of its own (index.html,
// style.css ending with its styles as the site would write them, the pictures they use): a new or empty
// folder, or one this wrote before, never the plugin's,
// never through a link (each file written new, then renamed into place). Nothing else is written.
// --try: its rules tried on a form's submission, a JSON file {"form": "<name>", "values": {"<field>":
// "<value>", …}, "fieldTypes": {"<field>": "email" | "tel" | "checkbox", …}}: which meet their conditions
// and what each action would do (FormRules::meets, FormRules::draft); nothing is sent nor kept.
//
// Exit status: 0 the server reads it, 1 it does not, 2 it could not be checked (no such folder, usage, or
// whatever stopped it, said in one line: as JSON too with --json; never PHP's own message, the review of #195).

declare(strict_types=1);

// Whatever stops it is said in one line, with 2 (stopped()): an exception, and from the shutdown, an error PHP
// cannot go on after (its memory: what is kept aside here lets it say so). PHP says nothing itself. A warning
// stops it only while the preview writes ($strict, preview()): elsewhere the server's code reads as on the
// server, where a warning stops nothing (a folder beside it that cannot be read is "broken"; the second review
// of #195), and the warnings are kept to be said ($warnings).
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$asJson = in_array('--json', array_slice($argv, 1), true);
$keptAside = str_repeat(' ', 1 << 20);
$strict = false;
$warnings = [];
set_error_handler(static function (int $level, string $message): bool {
    if ((error_reporting() & $level) === 0 || $level === E_DEPRECATED || $level === E_USER_DEPRECATED) {
        return true;
    }
    if (!$GLOBALS['strict']) {
        $GLOBALS['warnings'][] = str_replace(["\r", "\n"], ' ', $message);
        return true;
    }
    throw new \ErrorException($message, 0, $level);
});
set_exception_handler(static function (\Throwable $e): void {
    stopped($e->getMessage());
});
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        $GLOBALS['keptAside'] = null;
        stopped($e['message']);
    }
});

require __DIR__ . '/../packages/source/php/SourceFormat.php';
require __DIR__ . '/../packages/source/php/Renderer.php';
require __DIR__ . '/../packages/server/Site.php';
require __DIR__ . '/../packages/server/Data.php';
require __DIR__ . '/../packages/server/Api.php';
require __DIR__ . '/../packages/server/Plugins.php';
require __DIR__ . '/../packages/server/FormRules.php';
require __DIR__ . '/../packages/server/PluginFiles.php';

use WebGenEngine\Server\Data;
use WebGenEngine\Server\FormRules;
use WebGenEngine\Server\PluginFiles;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Words;
use WebGenEngine\Source\Node;
use WebGenEngine\Source\Parts;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

const USAGE = "usage: php tools/check-plugin.php <plugin folder> [--json] [--preview=<folder>] [--try=<submission.json>]\n";
/** The mark of a folder --preview wrote, which it may write again. */
const PREVIEW_MARK = '.check-plugin-preview';
/** The kinds of a form's field a submission may say for one that is not words (FormRules::PRIVATE, a check box). */
const FIELD_TYPES = ['email', 'tel', 'checkbox'];

/** Says $message (and the usage) and stops with 2: nothing was checked. With --json, said as JSON too. */
function cannot(string $message, bool $usage = false): never
{
    if ($GLOBALS['asJson'] ?? false) {
        fwrite(STDOUT, json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }
    fwrite(STDERR, 'check-plugin: ' . shown($message) . "\n" . ($usage ? USAGE : ''));
    exit(2);
}

/** What stopped it, in one line (a warning, an exception, PHP's memory), and 2. */
function stopped(string $message): never
{
    cannot('stopped: ' . str_replace(["\r", "\n"], ' ', $message));
}

/**
 * Words as a terminal is given them (the review of #195, low 3): only UTF-8 (a byte not of it as "?"), and
 * no control character (C0, DEL, C1), each said as \x.. (\u{....} for one of C1).
 */
function shown(string $s): string
{
    return (string) preg_replace_callback('/[\x00-\x1f\x7f\x{80}-\x{9f}]/u', static function (array $m): string {
        $c = mb_ord($m[0], 'UTF-8');
        return $c < 0x80 ? sprintf('\x%02x', $c) : sprintf('\u{%04x}', $c);
    }, mb_scrub($s, 'UTF-8'));
}

/**
 * $path as it is on the disk, absolute, whether there yet or not: what is there by realpath (its links
 * followed), the rest of it as written, "." and ".." taken as they read (the review of #195, P1d: a folder
 * named through folders not there yet).
 */
function plainPath(string $path): string
{
    $rest = [];
    $at = $path === '' ? '.' : $path;
    while (($real = realpath($at)) === false) {
        array_unshift($rest, basename($at));
        $up = dirname($at);
        if ($up === $at) {
            break;
        }
        $at = $up;
    }
    $parts = explode('/', rtrim(str_replace('\\', '/', $real === false ? $at : $real), '/'));
    foreach ($rest as $part) {
        if ($part === '..') {
            if (count($parts) > 1) {
                array_pop($parts);
            }
        } elseif ($part !== '' && $part !== '.') {
            $parts[] = $part;
        }
    }
    return implode('/', $parts);
}

/**
 * Why --preview may not write in $dir, or null (the review of #195, medium): never through a link (the
 * folder itself, its mark, page, stylesheet, media/ or a picture in it); never in the plugin's folder, the
 * path read as plainPath() reads it; only a new or empty folder, or one --preview wrote (its mark a file).
 */
function previewRefusal(string $dir, string $plugin): ?string
{
    if (is_link($dir)) {
        return "{$dir} is a link: give a folder of its own (the preview never writes through a link)";
    }
    $inside = realpath($plugin);
    if ($inside !== false && str_starts_with(plainPath($dir) . '/', rtrim(str_replace('\\', '/', $inside), '/') . '/')) {
        return "put the preview outside the plugin's folder (it would be in the plugin then): {$dir}";
    }
    if (!file_exists($dir)) {
        return null;
    }
    if (!is_dir($dir)) {
        return "{$dir} is a file: give a new or empty folder, or one --preview wrote before";
    }
    $ours = [PREVIEW_MARK, 'index.html', 'style.css', 'media'];
    foreach (is_dir("{$dir}/media") && !is_link("{$dir}/media") ? array_diff(scandir("{$dir}/media") ?: [], ['.', '..']) : [] as $name) {
        $ours[] = "media/{$name}";
    }
    foreach ($ours as $name) {
        if (is_link("{$dir}/{$name}")) {
            return "{$dir}/{$name} is a link: the preview never writes through one";
        }
    }
    if (file_exists("{$dir}/media") && !is_dir("{$dir}/media")) {
        return "{$dir}/media is a file: give a new or empty folder, or one --preview wrote before";
    }
    if (array_diff(scandir($dir) ?: [], ['.', '..']) !== [] && !is_file("{$dir}/" . PREVIEW_MARK)) {
        return "{$dir} holds other files: give a new or empty folder, or one --preview wrote before";
    }
    return null;
}

/** A new file of its own in $dir (fopen "x": never one there, nor a link), to be put in place by rename. @return array{0: string, 1: resource} */
function newFile(string $dir): array
{
    for ($try = 0; $try < 10; $try++) {
        $path = "{$dir}/.check-plugin-" . bin2hex(random_bytes(6)) . '.tmp';
        $file = @fopen($path, 'x');
        if ($file !== false) {
            return [$path, $file];
        }
    }
    throw new \RuntimeException("cannot write in {$dir}");
}

/** $bytes put as $dir/$name: written in a new file first, then renamed, which puts it in place of a link and never writes through one. */
function putFile(string $dir, string $name, string $bytes): void
{
    [$path, $file] = newFile($dir);
    try {
        if (fwrite($file, $bytes) !== strlen($bytes)) {
            throw new \RuntimeException("cannot write {$dir}/{$name}");
        }
    } finally {
        fclose($file);
    }
    if (!rename($path, "{$dir}/{$name}")) {
        @unlink($path);
        throw new \RuntimeException("cannot write {$dir}/{$name}");
    }
}

/** A page as the renderer writes one, about its content: what comes before it and after it. @return array{0: string, 1: string} */
function frame(Renderer $renderer, SourceFormat $format, string $title): array
{
    $mark = 'check-plugin-' . bin2hex(random_bytes(8));
    $lines = explode("\n", $renderer->renderPage($format->parse("<Text>{$mark}</Text>\n"), $title));
    $at = array_keys(array_filter($lines, static fn (string $line): bool => str_contains($line, $mark)));
    if (count($at) !== 1) {
        throw new \RuntimeException('the preview\'s page could not be made');
    }
    return [implode("\n", array_slice($lines, 0, $at[0])) . "\n", implode("\n", array_slice($lines, $at[0] + 1))];
}

/**
 * The plugin $id of $parent as the server reads it: its row of the list (Plugins::resolve), or null when
 * it is not read at all (a name starting with ".", more than Plugins::MAX_PLUGINS folders beside it).
 *
 * @return array{0: Plugins, 1: ?array<string, mixed>}
 */
function readAs(string $parent, string $id, ?SourceFormat $format, bool $rules): array
{
    // The styles are read where the rules are (the site on its own), nowhere else (plugins.md §12.1).
    $plugins = Plugins::open(new PDO('sqlite::memory:'), $parent, null, null, false, null, $format, $rules, $rules);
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

/** Words as a source's text writes them. */
function inSource(string $s): string
{
    return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $s);
}

/** The element in $list or below it that marks the slot $name, or null. @param list<Node> $list */
function slotNode(array $list, string $name): ?Node
{
    foreach ($list as $n) {
        if (($n->props['slot'] ?? null) === $name) {
            return $n;
        }
        if ($n->children !== null && ($found = slotNode($n->children, $name)) !== null) {
            return $found;
        }
    }
    return null;
}

/** The pictures $node and those in it show (../media/…, as a source one folder down names them), as the preview's own (media/…). */
function relink(Node $node): void
{
    foreach ($node->props as $k => $v) {
        if (is_string($v) && str_starts_with($v, '../media/')) {
            $node->props[$k] = substr($v, 3);
        }
    }
    foreach ($node->children ?? [] as $child) {
        relink($child);
    }
}

/**
 * The plugin's parts drawn as a page that places them is written, in $dir (previewRefusal() said it may):
 * each as its definition is (its slots' own content), then with "見本：<the slot's label>" in each slot of
 * words, as a page fills it (Parts::expand, lenient: a Fill that does not fit keeps the slot's own, and is
 * said). Each placed alone on a page (the limits of a page are each one's), drawn, and written to the page
 * before the next is read (the review of #195, low 2: nothing drawn is kept); one that cannot be drawn is
 * said, and the others are drawn. Every file is written new and then put in place (putFile), never through
 * a link: the page, its stylesheet, the pictures the parts use (as checked when read), and the mark that
 * this wrote it. Nothing when none could be drawn.
 *
 * @param array<string, array<string, mixed>> $parts as Plugins::resolve gives them
 * @return array{files: list<string>, notices: list<string>}
 */
function preview(array $parts, string $title, SourceFormat $format, string $dir, array $styles = []): array
{
    $kinds = array_column($format->schema()['components'], 'kind', 'name');
    // Its styles at the end of style.css, as the site would write them (plugins.md §12): [{id, css}].
    $renderer = Renderer::fromFiles(__DIR__ . '/../packages/source')->withPluginStyles(static fn (): array => $styles);
    $expander = new Parts($format);
    [$head, $tail] = frame($renderer, $format, $title);
    // From here it writes: a warning stops it (the server's reading is done).
    $GLOBALS['strict'] = true;
    $made = !is_dir($dir);
    if ($made && !mkdir($dir, 0775, true)) {
        throw new \RuntimeException("cannot make {$dir}");
    }
    if (is_link($dir)) {
        throw new \RuntimeException("{$dir} is a link: the preview never writes through one");
    }
    [$page, $file] = newFile($dir);
    $notices = [];
    $media = [];
    $drawn = 0;
    try {
        fwrite($file, $head);
        foreach ($parts as $name => $part) {
            try {
                $bytes = Plugins::partSource($part);
                if ($bytes === null) {
                    throw new \RuntimeException('定義のファイルが、確かめたときから変わっています');
                }
                $def = $format->parse($bytes);
                $fills = '';
                foreach ($part['slots'] as $slot) {
                    $node = slotNode($def->children, $slot['name']);
                    if ($node !== null && ($kinds[$node->type] ?? null) === 'text') {
                        $fills .= "  <Fill slot=\"{$slot['name']}\">見本：" . inSource($slot['label']) . "</Fill>\n";
                    }
                }
                $placed = ['定義のまま' => "<Part name=\"{$name}\"></Part>\n"] + ($fills === '' ? [] : ['差し込み口に見本の文字を入れたとき' => "<Part name=\"{$name}\">\n{$fills}</Part>\n"]);
                $heading = "  <Heading level=\"2\">" . inSource($part['label']) . "（{$name}）</Heading>\n";
                $html = '';
                $said = [];
                foreach ($placed as $what => $source) {
                    $html .= $renderer->renderFragment($format->parse("<Section padding=\"lg\">\n{$heading}  <Text tone=\"muted\">{$what}</Text>\n</Section>\n"), '  ');
                    $heading = '';
                    $found = [];
                    [$expanded] = $expander->expand($format->parse($source), [$name => $def], true, $found);
                    relink($expanded);
                    $html .= $renderer->renderFragment($expanded, '  ');
                    unset($expanded);
                    foreach ($found as $n) {
                        $said[] = $name . ($n['slot'] === null ? '' : "（{$n['slot']}）") . ": {$n['message']}";
                    }
                }
                unset($def);
                fwrite($file, $html);
                unset($html);
                array_push($notices, ...$said);
                $drawn++;
                foreach (array_keys($part['media']) as $m) {
                    $media[(string) $m] = $part['dir'] . '/media/' . $m;
                }
            } catch (\Throwable $e) {
                $notices[] = "{$name}: 見本を描けませんでした（" . str_replace(["\r", "\n"], ' ', $e->getMessage()) . '）';
            }
        }
        fwrite($file, $tail);
        fclose($file);
        $file = null;
        if ($drawn === 0) {
            return ['files' => [], 'notices' => $notices];
        }
        putFile($dir, PREVIEW_MARK, "check-plugin --preview\n");
        if (!rename($page, "{$dir}/index.html")) {
            throw new \RuntimeException("cannot write {$dir}/index.html");
        }
        $page = null;
        putFile($dir, 'style.css', $renderer->stylesheet());
        $files = ['index.html', 'style.css'];
        if ($media !== []) {
            if (!is_dir("{$dir}/media") && !mkdir("{$dir}/media", 0775)) {
                throw new \RuntimeException("cannot make {$dir}/media");
            }
            if (is_link("{$dir}/media")) {
                throw new \RuntimeException("{$dir}/media is a link: the preview never writes through one");
            }
            foreach ($media as $m => $from) {
                // As it was checked when read (named by its hash), or not at all.
                $bytes = is_link($from) ? false : @file_get_contents($from);
                if (!is_string($bytes) || substr(hash('sha256', $bytes), 0, 16) !== substr($m, 0, 16)) {
                    $notices[] = "media/{$m}: 確かめたときから変わっているため、書きませんでした";
                    continue;
                }
                putFile("{$dir}/media", $m, $bytes);
                $files[] = "media/{$m}";
            }
        }
        return ['files' => $files, 'notices' => $notices];
    } finally {
        if (is_resource($file)) {
            fclose($file);
        }
        if ($page !== null && is_file($page)) {
            unlink($page);
        }
        if ($made && $drawn === 0 && is_dir($dir) && array_diff(scandir($dir) ?: [], ['.', '..']) === []) {
            rmdir($dir);
        }
        $GLOBALS['strict'] = false;
    }
}

/**
 * The plugin's rules tried on a submission of $form with $values (by field name), $fieldTypes saying the
 * fields that are not words, in the order they run after the site's own (FormRules): whether each is for
 * this form and on, whether it meets its conditions (FormRules::meets), and what each action would do:
 * one mail at most, FormRules::MAX_RUN actions at most, a draft into one of the plugin's own types made as
 * FormRules::draft makes it (nothing kept), one into another type not tried here.
 *
 * @param list<array{plugin: string, pluginName: string, rule: array<string, mixed>}> $rules
 * @param array<string, string> $values
 * @param array<string, string> $fieldTypes
 * @return list<array<string, mixed>>
 */
function tryRules(array $rules, ?Data $data, string $form, array $values, array $fieldTypes): array
{
    $message = [];
    foreach ($values as $name => $value) {
        $message[] = ['name' => (string) $name, 'label' => (string) $name, 'type' => $fieldTypes[$name] ?? 'text', 'value' => $value];
    }
    $out = [];
    $mailed = false;
    $count = 0;
    foreach ($rules as ['rule' => $rule]) {
        $on = ($rule['enabled'] ?? true) === true;
        $applies = $on && $rule['on']['form'] === $form;
        $meets = $applies && FormRules::meets($rule, $message);
        $actions = [];
        foreach ($rule['do'] as $a) {
            $one = ['action' => $a['action']];
            if (!$meets) {
                $actions[] = $one + ['state' => 'none'];
            } elseif ($a['action'] === 'notify' && $mailed) {
                $actions[] = $one + ['state' => 'skipped', 'reason' => 'one-mail'];
            } elseif ($count >= FormRules::MAX_RUN) {
                $actions[] = $one + ['state' => 'skipped', 'reason' => 'too-many'];
            } elseif ($a['action'] === 'notify') {
                $count++;
                $mailed = true;
                $actions[] = $one + ['state' => 'would', 'subject' => $a['subject'], 'fields' => $a['fields'] ?? null];
            } else {
                $count++;
                $type = $data?->type($a['type']);
                if ($type === null) {
                    $actions[] = $one + ['state' => 'elsewhere', 'type' => $a['type']];
                    continue;
                }
                [$source, $refused] = FormRules::draft($type, $a['map'], $message);
                $actions[] = $one + ['type' => $a['type'], 'typeLabel' => $type['label']]
                    + ($refused === null ? ['state' => 'would', 'draft' => (object) json_decode((string) $source, true)['fields']] : ['state' => 'refused', 'reason' => $refused]);
            }
        }
        $out[] = ['rule' => $rule['id'], 'label' => $rule['label'], 'on' => $on, 'applies' => $applies, 'meets' => $meets, 'actions' => $actions];
    }
    return $out;
}

/** Why a draft would not be made (FormRules::draft's reason), as the rules screen says it (rules-core.mjs's reasonWords). */
function draftRefusal(string $reason): string
{
    [$code, $detail] = array_pad(explode(':', $reason, 2), 2, '');
    return match ($code) {
        'copy-private' => "メールアドレスか電話番号の欄（{$detail}）はコピーできないため、作成しません",
        'item-kind' => "項目「{$detail}」には、フォームの内容をコピーできないため、作成しません",
        default => 'データの検査に通りません' . ($detail === '' ? '' : "（項目「{$detail}」）"),
    };
}

$json = false;
$folder = null;
$previewDir = null;
$tryFile = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--json') {
        $json = true;
    } elseif (str_starts_with($arg, '--preview=') && strlen($arg) > 10 && $previewDir === null) {
        $previewDir = rtrim(substr($arg, 10), '/\\');
    } elseif (str_starts_with($arg, '--try=') && strlen($arg) > 6 && $tryFile === null) {
        $tryFile = substr($arg, 6);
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
// What was asked besides, checked before anything is read: a submission as said above; a folder of its own
// for the preview (never one with other files, never in the plugin's folder, which would hold it then).
$try = null;
if ($tryFile !== null) {
    $try = is_file($tryFile) ? json_decode((string) file_get_contents($tryFile), true) : null;
    $values = $try['values'] ?? null;
    $kinds = $try['fieldTypes'] ?? [];
    $ok = is_array($try) && array_diff(array_keys($try), ['form', 'values', 'fieldTypes']) === [] && is_string($try['form'] ?? null)
        && is_array($values) && ($values === [] || !array_is_list($values)) && array_filter($values, 'is_string') === $values
        && is_array($kinds) && ($kinds === [] || !array_is_list($kinds)) && array_diff($kinds, FIELD_TYPES) === [];
    if (!$ok) {
        cannot("{$tryFile}: give a submission as {\"form\": \"<name>\", \"values\": {\"<field>\": \"<value>\", …}, \"fieldTypes\": {\"<field>\": \"email\" | \"tel\" | \"checkbox\"}} (fieldTypes may be left out)");
    }
}
if ($previewDir !== null && ($refusal = previewRefusal($previewDir, $path)) !== null) {
    cannot($refusal);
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
    // Its displays (display-templates.md §2.1): their files and pictures are read and imported as the parts'.
    $displays = array_filter($on['displays'] ?? [], static fn (array $d): bool => $d['plugin'] === $id);
    $out['plugin'] = [
        'name' => $row['name'],
        'description' => $row['description'],
        'version' => $row['version'],
        'permissions' => $row['permissions'],
        'types' => $row['types'],
        'parts' => array_values(array_map(static fn (array $p): array => ['name' => $p['name'], 'label' => $p['label'], 'slots' => $p['slots'], 'media' => array_map('strval', array_keys($p['media'])), 'external' => $p['external']], $parts)),
        'rules' => array_map(static fn (array $r): array => ['id' => $r['id'], 'label' => $r['label'], 'enabled' => $r['enabled'] ?? true, 'form' => $r['on']['form'], 'do' => $r['do']], $row['rules'] ?? []),
        'scripts' => $row['scripts'],
        // Its styles as WGE writes them again at the end of style.css (plugins.md §12.2).
        'styles' => array_values(array_map(static fn (array $s): string => $s['css'], array_filter($on['styles'] ?? [], static fn (array $s): bool => $s['id'] === $id))),
        'styleFiles' => $row['styles'] ?? [],
    ];

    // Added from the screen (PluginFiles::plan): the same reading of plugin.json, with no scripts; never
    // the id of one of WebGenEngine's own; its definitions and files within the limits.
    [, $refused] = Plugins::decode($id, $text, true, true);
    if ($refused !== null) {
        $out['import']['reasons'][] = in_array($refused[0], ['scripts', 'styles'], true) ? Words::say(PluginFiles::MESSAGES[$refused[0]]) : "plugin.json の {$refused[0]}: {$refused[1]}";
    }
    if (isset(Plugins::BUNDLED[$id])) {
        $out['import']['reasons'][] = 'WebGenEngine に同梱のプラグインと同じ id のため、画面からはインポートできません。';
    }
    // What an import writes (plugin.json, the parts' definitions, the pictures they use), and what the server reads.
    $written = ['plugin.json' => true];
    $definitions = 0;
    foreach ([...($manifest['parts'] ?? []), ...($manifest['displays'] ?? [])] as $p) {
        $written[$p['file']] = true;
        $definitions += (int) filesize($path . '/' . $p['file']);
    }
    foreach ([...array_values($parts), ...array_values($displays)] as $p) {
        foreach (array_keys($p['media']) as $m) {
            $written['media/' . $m] = true;
        }
    }
    $named = $written + array_fill_keys(array_column($manifest['scripts'] ?? [], 'file'), true) + array_fill_keys(array_column($manifest['styles'] ?? [], 'file'), true);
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

    if ($previewDir !== null) {
        $out['preview'] = $parts === [] ? ['folder' => null, 'files' => [], 'notices' => []]
            : ['folder' => $previewDir] + preview($parts, "{$row['name']}の共通パーツ（見本）", $format, plainPath($previewDir), array_values(array_filter($on['styles'] ?? [], static fn (array $s): bool => $s['id'] === $id)));
    }
    if ($try !== null) {
        $mine = array_values(array_filter($on['rules'] ?? [], static fn (array $r): bool => $r['plugin'] === $id));
        $out['try'] = ['form' => $try['form'], 'rules' => tryRules($mine, $on['data'] ?? null, $try['form'], $try['values'], $try['fieldTypes'] ?? [])];
    }
}

// What PHP warned of while the server's code read (each once): the server goes on after them, and so did this.
$out['warnings'] = array_values(array_unique($warnings));
if ($json) {
    fwrite(STDOUT, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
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
        $what = implode('、', array_map(static fn (array $a): string => $a['action'] === 'notify' ? "メールで通知（件名「{$a['subject']}」）" : 'データの下書きを作成（' . ($a['typeLabel'] ?? $a['type']) . '）', $r['do']));
        $lines[] = "ルール: {$r['id']}「{$r['label']}」 フォーム {$r['form']} が送信されたとき: {$what}" . ($r['enabled'] ? '' : '（無効）');
    }
    foreach ($p['scripts'] as $s) {
        $lines[] = "スクリプト: {$s['file']}（{$s['on']}）";
    }
    if ($p['styleFiles'] !== []) {
        $lines[] = 'スタイル（CSS）: ' . implode('、', $p['styleFiles']) . '（WebGenEngine が書き直して style.css の最後に追加するもの、' . strlen(implode("\n", $p['styles'])) . ' バイト。--json で中身を見られます）';
    }
    if ($out['notes'] !== []) {
        $lines[] = '注意:';
        foreach ($out['notes'] as $n) {
            $lines[] = "  - {$n}";
        }
    }
    if (isset($out['preview'])) {
        $lines[] = match (true) {
            $out['preview']['folder'] === null => '見本: 共通パーツが無いので、書きませんでした',
            $out['preview']['files'] === [] => '見本: 描ける共通パーツが無かったので、書きませんでした',
            default => "見本: {$out['preview']['folder']}/index.html をブラウザで開いてください（" . implode('、', $out['preview']['files']) . ' を書きました）',
        };
        foreach ($out['preview']['notices'] as $n) {
            $lines[] = "  - {$n}";
        }
    }
    if (isset($out['try'])) {
        $lines[] = "試した送信（フォーム {$out['try']['form']}。サイトのルールはこの前に動き、サイトのルールがメールを送るときは、プラグインのメールは送られません）:";
        if ($out['try']['rules'] === []) {
            $lines[] = '  このプラグインにルールはありません';
        }
        foreach ($out['try']['rules'] as $r) {
            $lines[] = "  ルール {$r['rule']}「{$r['label']}」: " . (!$r['on'] ? '無効のため実行されません' : (!$r['applies'] ? 'ほかのフォームのルールです' : ($r['meets'] ? '条件に合います' : '条件に合いません')));
            foreach ($r['meets'] ? $r['actions'] : [] as $a) {
                $lines[] = '    - ' . match (true) {
                    $a['action'] === 'notify' && $a['state'] === 'would' => "メールで通知します（件名「{$a['subject']}」、含める欄: " . ($a['fields'] === null ? 'すべて' : implode('、', $a['fields'])) . '）',
                    $a['state'] === 'skipped' && $a['reason'] === 'one-mail' => 'メールで通知：先のルールの通知が送信されるため、このルールからは送信しません（1 回の送信でメールは 1 通まで）',
                    $a['state'] === 'skipped' => ($a['action'] === 'notify' ? 'メールで通知' : 'データの下書き') . '：1 回の送信で実行する動作は ' . FormRules::MAX_RUN . ' 個までのため、実行しません',
                    $a['state'] === 'elsewhere' => "データの種類 {$a['type']} はこのプラグインに無いため、下書きはここでは試せません",
                    $a['state'] === 'refused' => "データ「{$a['typeLabel']}」の下書きは作成しません: " . draftRefusal($a['reason']),
                    default => "データ「{$a['typeLabel']}」の下書きを作成します: " . json_encode($a['draft'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                };
            }
        }
        $lines[] = '  （メールの送信も、データの作成もしていません）';
    }
}
if ($out['warnings'] !== []) {
    $lines[] = 'PHP の警告（サーバーと同じく、読むのは続けました。同じフォルダのほかのプラグインのものもあります）:';
    foreach ($out['warnings'] as $w) {
        $lines[] = "  - {$w}";
    }
}
// Said to a terminal: no name of a file nor any word of the plugin moves it (shown()).
fwrite(STDOUT, implode("\n", array_map('shown', $lines)) . "\n");
exit($problem === null ? 0 : 1);
