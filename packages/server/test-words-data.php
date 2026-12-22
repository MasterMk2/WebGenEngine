<?php
// Tests for the words of the data types, the forms, their rules, the site's settings, the lists of pages
// and the files taken out (docs/design/admin-english.md §32; words/<language>/data.json, rules.json,
// forms.json, site.json, api.json, backups.json): asked in English, nothing of them is in Japanese, and
// in Japanese they are as before; what cron's record keeps is read in the language of whoever looks, one
// kept before as it is; and what is published (pages, posts, the lists of data, forms and the pages they
// answer with) is the same bytes whichever language the screen is in.
// Usage: php packages/server/test-words-data.php

declare(strict_types=1);

foreach (['../source/php/SourceFormat', '../source/php/Renderer', '../source/php/Fonts', 'PageStore', 'Api', 'Blog', 'Taxonomy', 'Site', 'Data', 'Plugins', 'StaticFiles', 'Accounts', 'Htaccess',
    'Standalone', 'Forms', 'Mail', 'FormNotices', 'FormRules', 'Schedules', 'Cron', 'Backups', 'Design', 'Editions', 'SiteFiles', 'SiteAdmin', 'SiteSource', 'Zip', 'Media', 'Words'] as $file) {
    require_once __DIR__ . '/' . $file . '.php';
}

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\DataError;
use WebGenEngine\Server\FormRules;
use WebGenEngine\Server\Forms;
use WebGenEngine\Server\Limits;
use WebGenEngine\Server\Media;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\SiteAdmin;
use WebGenEngine\Server\SiteFiles;
use WebGenEngine\Server\SiteSource;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\Words;
use WebGenEngine\Server\Zip;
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

/** Every file under $dir with its bytes, by its path from $dir. @return array<string, string> */
function snapshot(string $dir): array
{
    $out = [];
    $walk = static function (string $at) use (&$walk, &$out, $dir): void {
        foreach (scandir($at) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                is_dir("{$at}/{$name}") ? $walk("{$at}/{$name}") : $out[substr("{$at}/{$name}", strlen($dir) + 1)] = (string) file_get_contents("{$at}/{$name}");
            }
        }
    };
    $walk($dir);
    ksort($out);
    return $out;
}

/** What $say gives in the language $lang. */
function in(string $lang, \Closure $say): mixed
{
    $before = Words::speak(Words::in($lang));
    try {
        return $say();
    } finally {
        Words::speak($before);
    }
}

// A letter or a mark of Japanese (the values given here are ASCII, so none is the user's).
const JAPANESE = '/[\x{3000}-\x{30ff}\x{3400}-\x{9fff}\x{ff00}-\x{ffef}]/u';

/** @var array<string, array{ja: mixed, en: mixed}> what was said, by what it was asked */
$said = [];

/** $say's words in both languages: Japanese in one, none of it in the other. */
$both = static function (string $what, \Closure $say) use (&$said): void {
    $said[$what] = ['ja' => in('ja', $say), 'en' => in('en', $say)];
    ['ja' => $ja, 'en' => $en] = $said[$what];
    check(is_string($ja) && preg_match(JAPANESE, $ja) === 1, "{$what}: in Japanese: " . json_encode($ja, JSON_UNESCAPED_UNICODE));
    check(is_string($en) && $en !== '' && $en !== $ja && preg_match(JAPANESE, $en) === 0, "{$what}: in English: " . json_encode($en, JSON_UNESCAPED_UNICODE));
};

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json', 'host' => '127.0.0.1:8770'];
$tmp = sys_get_temp_dir() . '/wge-test-words-data-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$clock = 1_792_000_000_000;
$now = static fn (): int => $clock;

// ------------------------------------------------- part 1: what is wrong with the data types (types.json)

$text = ['name' => 'name', 'label' => 'Name', 'type' => 'text'];
$kinds = [
    $text,
    ['name' => 'kind', 'label' => 'Kind', 'type' => 'choice', 'values' => ['a', 'b']],
    ['name' => 'photo', 'label' => 'Photo', 'type' => 'image'],
    ['name' => 'link', 'label' => 'Link', 'type' => 'url'],
];
// A declaration of one type, changed; and one whose field is changed.
$type = static fn (array $change = [], array $fields = []): array => ['version' => 1, 'types' => [array_merge(['id' => 'booth', 'label' => 'Booth', 'title' => 'name', 'fields' => [...$kinds, ...$fields]], $change)]];
$field = static fn (array $f): array => $type([], [array_merge(['name' => 'x', 'label' => 'X', 'type' => 'text'], $f)]);
$wrong = [
    'root' => 'x',
    'an unknown key' => $type() + ['more' => 1],
    'version' => ['version' => 2] + $type(),
    'no types' => ['version' => 1, 'types' => []],
    'a type as a string' => ['version' => 1, 'types' => ['booth']],
    'a type\'s id' => $type(['id' => 'Booth!']),
    'a type twice' => ['version' => 1, 'types' => [$type()['types'][0], $type()['types'][0]]],
    'a label of two lines' => $type(['label' => "a\nb"]),
    'title' => $type(['title' => 'photo']),
    'sort' => $type(['sort' => 'name']),
    'sort by a picture' => $type(['sort' => ['photo']]),
    'card' => $type(['card' => 'name']),
    'card meta' => $type(['card' => ['meta' => 'name']]),
    'card badge' => $type(['card' => ['badge' => 'photo']]),
    'page' => $type(['page' => '../x']),
    'links' => $type(['links' => 'x']),
    'a picture linked' => $type(['links' => ['photo' => 'name']]),
    'a link by no ref' => $type(['links' => ['name' => 'kind']]),
    'table' => $type(['table' => []]),
    'a picture in a table' => $type(['table' => ['photo']]),
    'a column twice' => $type(['table' => ['name', 'name']]),
    'logo' => $type(['logo' => 'photo']),
    'logo image' => $type(['logo' => ['image' => 'name']]),
    'logo url' => $type(['logo' => ['image' => 'photo', 'url' => 'name']]),
    'a ref to its own type' => $field(['type' => 'ref', 'to' => 'booth']),
    'a ref to its own file\'s type by a plugin' => $field(['type' => 'ref', 'to' => 'booth', 'plugin' => 'maps']),
    'no fields' => $type(['fields' => []]),
    'a field as a string' => $type(['fields' => ['name']]),
    'a field\'s name' => $field(['name' => 'X!']),
    'a field twice' => $field(['name' => 'name']),
    'a field\'s type' => $field(['type' => 'colour']),
    'required' => $field(['required' => 'yes']),
    'max of a picture' => $field(['type' => 'image', 'max' => 3]),
    'max' => $field(['max' => 0]),
    'maxSide of a text' => $field(['maxSide' => 200]),
    'maxSide' => $field(['type' => 'image', 'maxSide' => 1]),
    'a choice of no values' => $field(['type' => 'choice']),
    'values of a text' => $field(['values' => ['a']]),
    'values' => $field(['type' => 'choice', 'values' => []]),
    'a value twice' => $field(['type' => 'choice', 'values' => ['a', 'a']]),
    'notes of a text' => $field(['notes' => ['a' => 'b']]),
    'notes' => $field(['type' => 'choice', 'values' => ['a'], 'notes' => 'x']),
    'a note of no value' => $field(['type' => 'choice', 'values' => ['a'], 'notes' => ['b' => 'x']]),
    'a ref to nothing' => $field(['type' => 'ref']),
    'to of a text' => $field(['to' => 'booth']),
    'to' => $field(['type' => 'ref', 'to' => 'Booth!']),
    'plugin of a text' => $field(['plugin' => 'maps']),
    'plugin' => $field(['type' => 'ref', 'to' => 'spot', 'plugin' => 'Maps!']),
    'translate of a picture' => $field(['type' => 'image', 'translate' => true]),
    'translate' => $field(['translate' => 'yes']),
    'i18n' => $type(['i18n' => 'x']),
    'i18n of another language' => $type(['i18n' => ['fr' => []]]),
    'i18n of a language' => $type(['i18n' => ['en' => 'x']]),
    'i18n fields' => $type(['i18n' => ['en' => ['fields' => 'x']]]),
    'i18n of no field' => $type(['i18n' => ['en' => ['fields' => ['none' => ['label' => 'x']]]]]),
    'i18n values of a text' => $type(['i18n' => ['en' => ['fields' => ['name' => ['values' => ['a' => 'x']]]]]]),
    'i18n values' => $type(['i18n' => ['en' => ['fields' => ['kind' => ['values' => 'x']]]]]),
    'i18n of no value' => $type(['i18n' => ['en' => ['fields' => ['kind' => ['values' => ['c' => 'x']]]]]]),
    'i18n notes' => $type(['i18n' => ['en' => ['fields' => ['kind' => ['notes' => 'x']]]]]),
];
$refused = static function (mixed $decl, bool $ofPlugin = false): ?string {
    try {
        Data::fromDeclaration($decl, [], $ofPlugin);
        return null;
    } catch (DataError $e) {
        return $e->getMessage();
    }
};
check(in('en', static fn (): ?string => $refused($type())) === null, 'the declaration they are changed from is right');
foreach ($wrong as $what => $decl) {
    $both("types.json: {$what}", static fn (): ?string => $refused($decl));
}
$both('a plugin\'s type that names another', static fn (): ?string => $refused($field(['type' => 'ref', 'to' => 'spot', 'plugin' => 'maps']), true));
check($said['types.json: a field\'s type']['en'] !== null && str_contains($said['types.json: a field\'s type']['en'], 'text, longtext, choice'), 'what may be there is listed as English lists it: ' . $said['types.json: a field\'s type']['en']);

// ------------------------------------------------- part 2: what is wrong with the forms' rules (rules.json)

$notify = ['action' => 'notify', 'subject' => 'Hi'];
$entry = ['action' => 'entry', 'type' => 'booth', 'map' => ['name' => 'name']];
$rule = static fn (array $change = []): array => ['version' => 1, 'rules' => [array_merge(['id' => 'r1', 'label' => 'Rule', 'on' => ['form' => 'inquiry'], 'do' => [$notify]], $change)]];
$when = static fn (mixed $row): array => $rule(['if' => ['all' => [$row]]]);
$wrong = [
    'no JSON' => '{',
    'root' => '[]',
    'an unknown key' => $rule() + ['more' => 1],
    'version' => ['version' => 2] + $rule(),
    'rules' => ['version' => 1, 'rules' => 'x'],
    'a rule as a string' => ['version' => 1, 'rules' => ['x']],
    'id' => $rule(['id' => 'R 1']),
    'a rule twice' => ['version' => 1, 'rules' => [$rule()['rules'][0], $rule()['rules'][0]]],
    'label' => $rule(['label' => ' ']),
    'enabled' => $rule(['enabled' => 'yes']),
    'form' => $rule(['on' => ['form' => 'No Form']]),
    'if' => $rule(['if' => (object) []]),
    'no conditions' => $rule(['if' => ['all' => []]]),
    'a condition\'s field' => $when(['field' => 'A B', 'is' => 'filled']),
    'a condition\'s is' => $when(['field' => 'name', 'is' => 'like']),
    'a condition\'s value' => $when(['field' => 'name', 'is' => 'equals', 'value' => '']),
    'a value not compared' => $when(['field' => 'name', 'is' => 'filled', 'value' => 'x']),
    'nothing to do' => $rule(['do' => []]),
    'action' => $rule(['do' => [['action' => 'call']]]),
    'two notices' => $rule(['do' => [$notify, $notify]]),
    'subject' => $rule(['do' => [['subject' => ''] + $notify]]),
    'fields' => $rule(['do' => [$notify + ['fields' => 'x']]]),
    'type' => $rule(['do' => [['type' => 'Booth!'] + $entry]]),
    'map' => $rule(['do' => [['map' => (object) []] + $entry]]),
    'a map\'s item' => $rule(['do' => [['map' => ['A B' => 'name']] + $entry]]),
];
$encode = static fn (mixed $v): string => is_string($v) ? $v : json_encode($v, JSON_THROW_ON_ERROR);
check(FormRules::read($encode($rule()))[1] === null, 'the rules they are changed from are right');
foreach ($wrong as $what => $doc) {
    $both("rules.json: {$what}", static fn (): ?string => FormRules::read($encode($doc))[1]['message'] ?? null);
}

$formFields = [
    ['name' => 'name', 'label' => 'Name', 'type' => 'text'],
    ['name' => 'mail', 'label' => 'Mail', 'type' => 'email'],
    ['name' => 'tel', 'label' => 'Phone', 'type' => 'tel'],
    ['name' => 'kind', 'label' => 'Kind', 'type' => 'select', 'options' => ['a', 'b']],
    ['name' => 'agree', 'label' => 'Agree', 'type' => 'checkbox'],
    ['name' => 'days', 'label' => 'Days', 'type' => 'checkboxes', 'options' => ['mon', 'tue']],
];
$types = [['id' => 'booth', 'label' => 'Booth', 'fields' => $kinds]];
$copying = static fn (string $to, string $from): array => $rule(['do' => [['map' => [$to => $from]] + $entry]]);
$names = [
    'a form not published' => $rule(['on' => ['form' => 'other']]),
    'a field not in the form' => $when(['field' => 'none', 'is' => 'filled']),
    'a check box compared' => $when(['field' => 'agree', 'is' => 'equals', 'value' => 'on']),
    'check boxes compared' => $when(['field' => 'days', 'is' => 'equals', 'value' => 'mon']),
    'a choice not there' => $when(['field' => 'kind', 'is' => 'equals', 'value' => 'c']),
    'a type not there' => $rule(['do' => [['type' => 'spot'] + $entry]]),
    'an item not there' => $copying('none', 'name'),
    'a picture copied to' => $copying('photo', 'name'),
    'an address copied' => $copying('name', 'mail'),
    'a telephone number copied' => $copying('name', 'tel'),
    'a check box copied' => $copying('name', 'agree'),
    'check boxes copied' => $copying('name', 'days'),
];
foreach ($names as $what => $doc) {
    $both("a rule's names: {$what}", static fn (): ?string => FormRules::refs($doc['rules'], ['inquiry' => $formFields], $types)[0]['message'] ?? null);
}
$both('a plugin\'s rule that copies an address', static fn (): ?string => FormRules::pluginRefs($copying('name', 'mail')['rules'], ['inquiry' => $formFields], $types)[0][0]['message'] ?? null);

// Saving them, trying them, and turning a plugin's off, as the screen does.
$rulesDir = $tmp . '/rules';
mkdir($rulesDir . '/plugins/stalls', 0775, true);
file_put_contents($rulesDir . '/plugins/stalls/plugin.json', json_encode(['version' => 1, 'id' => 'stalls', 'name' => 'Stalls', 'permissions' => ['rule-mail'], 'rules' => $rule()['rules']], JSON_THROW_ON_ERROR));
$rulesDb = PageStore::openDatabase('sqlite:' . $rulesDir . '/wge.sqlite');
$plugins = Plugins::open($rulesDb, $rulesDir . '/plugins', null, null, false, null, $format);
$rulesData = Data::fromDeclaration($type());
$rules = new FormRules($rulesDb, $rulesDir, null, static fn (): array => ['api' => null, 'data' => $rulesData, 'plugins' => $plugins]);
$published = ['inquiry' => ['fields' => $formFields, 'pages' => []]];
$ask = static fn (string $target, array $body): array => $rules->manage('POST', $target, json_encode($body, JSON_THROW_ON_ERROR), $published)[1];
$none = str_repeat('0', 64);
$both('the rules saved without what was read', static fn (): ?string => $ask('/api/rules', ['rules' => $rule()])['message'] ?? null);
$both('rules saved that copy an address', static fn (): ?string => $ask('/api/rules', ['rules' => $copying('name', 'mail'), 'expectedHash' => null])['message'] ?? null);
$both('the rules changed by another', static fn (): ?string => $ask('/api/rules', ['rules' => $rule(), 'expectedHash' => $none])['message'] ?? null);
$both('a form tried that is not published', static fn (): ?string => $ask('/api/rules/test', ['form' => 'other', 'values' => (object) []])['message'] ?? null);
$both('a plugin\'s rule turned off, asked wrongly', static fn (): ?string => $ask('/api/rules/plugin', ['plugin' => 'stalls'])['message'] ?? null);
$both('a plugin\'s rules that changed', static fn (): ?string => $ask('/api/rules/plugin', ['plugin' => 'stalls', 'rule' => 'r1', 'enabled' => false, 'expectedHash' => $none])['message'] ?? null);
$both('a plugin\'s rule not there', static fn (): ?string => $ask('/api/rules/plugin', ['plugin' => 'stalls', 'rule' => 'r9', 'enabled' => false, 'expectedHash' => hash('sha256', '[]')])['message'] ?? null);

// What a screen read is what it sends back: read in one language, taken in the other.
$read = in('en', static fn (): array => $rules->manage('GET', '/api/rules', '', $published)[1]);
check(($read['pluginHash'] ?? null) === (in('ja', static fn (): array => $rules->manage('GET', '/api/rules', '', $published)[1])['pluginHash'] ?? null), 'the plugins\' rules have the same hash in either language');

// ------------------------------------------------- part 3: what a page's forms may not be published with, and their messages as a CSV

$formsDb = PageStore::openDatabase('sqlite:' . $tmp . '/forms.sqlite');
$formsSite = $tmp . '/forms-site';
mkdir($formsSite, 0775, true);
$editor = 'https://cms.example.com';
$forms = new Forms($formsDb, $format, $renderer, $formsSite, 'https://example.com/', $editor, [$editor], null, $now, dataDir: $tmp);
$formsApi = new Api($formsDb, $formsSite, $format, $renderer, $now, siteUrl: 'https://example.com/', site: new Site('Fest', $schema), formAction: $forms->actionFor(...));
$post = static fn (Api $api, string $path, array $body = [], array $headers = []): array => $api->handle('POST', $path, json_encode($body ?: new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $headers + $json);
$name = '<Field type="text" name="name" label="Name" />';
$send = '<Submit>Send</Submit>';
$form = static fn (string $in, string $as = 'inquiry'): string => "  <Form name=\"{$as}\">\n    {$in}\n  </Form>\n";
$bad = [
    'a form in the header' => ['part-header', $form($name . "\n    " . $send)],
    'too many forms' => [null, implode('', array_map(static fn (int $i): string => $form($name . "\n    " . $send, "f{$i}"), range(1, 30)))],
    'a form\'s name twice' => [null, str_repeat($form($name . "\n    " . $send), 2)],
    'no fields' => [null, $form($send)],
    'too many fields' => [null, $form(implode("\n    ", array_map(static fn (int $i): string => "<Field type=\"text\" name=\"n{$i}\" label=\"N\" />", range(1, 80))) . "\n    " . $send)],
    'no button' => [null, $form($name)],
    'a field\'s name twice' => [null, $form("{$name}\n    {$name}\n    {$send}")],
    'no label' => [null, $form("<Field type=\"text\" name=\"name\" label=\"\" />\n    {$send}")],
    'no choices' => [null, $form("<Field type=\"select\" name=\"kind\" label=\"Kind\" />\n    {$send}")],
    'a range' => [null, $form("<Field type=\"number\" name=\"n\" label=\"N\" min=\"9\" max=\"1\" />\n    {$send}")],
    'too long' => [null, $form(implode("\n    ", array_map(static fn (int $i): string => "<Field type=\"textarea\" name=\"n{$i}\" label=\"N\" />", range(1, 20))) . "\n    " . $send)],
];
foreach (array_keys($bad) as $i => $what) {
    [$id, $source] = $bad[$what];
    $post($formsApi, '/api/pages/' . ($id ?? "p{$i}") . '/load', ['initialSource' => "<Section>\n{$source}</Section>\n"] + ($id === null ? ['meta' => ['title' => 'P', 'path' => "p{$i}.html"]] : []));
    $both("a form not to be published: {$what}", static fn (): ?string => $forms->publishProblem($id ?? "p{$i}", 0)['message'] ?? null);
}

$post($formsApi, '/api/pages/contact/load', ['initialSource' => "<Section>\n" . $form("{$name}\n    <Field type=\"text\" name=\"name2\" label=\"Name\" />\n    <Field type=\"checkbox\" name=\"agree\" label=\"Agree\" />\n    {$send}") . "</Section>\n", 'meta' => ['title' => 'Contact', 'path' => 'contact.html']]);
check($post($formsApi, '/api/pages/contact/publish', ['revision' => 0])[0] === 200, 'a page with a form is published');
foreach (['name=A&name2=B&agree=on', 'name=C&name2=D'] as $body) {
    $forms->receive('contact', 'inquiry', $body, ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com']);
}
$ids = array_column($forms->manage('GET', '/api/inquiries', null)[1]['inquiries'], 'id');
check(count($ids) === 2, 'two messages are kept');
$forms->manage('POST', "/api/inquiries/{$ids[0]}/read", ['read' => true]);
$csv = static function () use ($forms): string {
    $reply = $forms->manage('POST', '/api/inquiries/export', [])[1];
    $csv = is_resource($reply['file'] ?? null) ? (string) stream_get_contents($reply['file'], null, 0) : json_encode($reply, JSON_UNESCAPED_UNICODE);
    if (is_string($reply['path'] ?? null)) {
        @unlink($reply['path']);
    }
    return $csv;
};
$both('the messages as a CSV', $csv);
foreach (['Number', 'Received', 'Read', 'Unread', 'Checked', 'Not checked', 'Name (name2)'] as $word) {
    check(str_contains($said['the messages as a CSV']['en'], $word), "the CSV in English: {$word}: " . $said['the messages as a CSV']['en']);
}

// The CSV not made (its table is not as it must be).
$brokenDb = PageStore::openDatabase('sqlite::memory:');
$brokenDb->exec('CREATE TABLE form_messages (id INTEGER PRIMARY KEY)');
$broken = new Forms($brokenDb, $format, $renderer, $formsSite, 'https://example.com/', $editor, [$editor], null, $now, dataDir: $tmp);
$both('the messages\' CSV not made', static fn (): ?string => $broken->manage('POST', '/api/inquiries/export', [])[1]['message'] ?? null);

// ------------------------------------------------- part 4: the site's settings, theme and data types (SiteAdmin, SiteFiles)

$data = $tmp . '/screen';
mkdir($data . '/site', 0775, true);
$db = PageStore::openDatabase('sqlite:' . $data . '/wge.sqlite');
$operator = [];
$given = static function (string $key) use (&$operator): string {
    return $operator[$key] ?? '';
};
$open = static function (bool $scripts = true) use ($packages, $data, $db, $format, $given): array|string {
    $screen = SiteAdmin::readScreen($data . '/' . SiteAdmin::FILE);
    return is_string($screen) ? $screen : SiteAdmin::open($packages, $data, $data . '/site', 'https://fest.example/', $db, $format, SiteAdmin::merged($given, $screen), ['http://127.0.0.1:8770'], '', ['127.0.0.1:8770'], new Schedules($db), new Cron($db, $data),
        new Backups($db, $data, $data . '/site', settingsFile: SiteAdmin::FILE), onlyBundled: !$scripts);
};
$screen = static fn (string $what, array $body, ?\Closure $with = null, bool $scripts = true): array => (new SiteAdmin($data, $given, $with ?? $open, $db, $packages . '/source', scriptsAllowed: $scripts))->handle('POST', $what, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
$message = static fn (string $what, array $body, ?\Closure $with = null, bool $scripts = true): \Closure => static fn (): ?string => $screen($what, $body, $with, $scripts)[1]['message'] ?? null;
$hashOf = static fn (string $file): ?string => is_file($data . '/' . $file) ? hash_file('sha256', $data . '/' . $file) : null;
$both('data types where the site has no name', $message('types', ['types' => $type(), 'expectedHash' => null]));
$settings = ['name' => 'Fest'];
check($screen('settings', ['settings' => $settings, 'expectedHash' => null])[0] === 200, 'the site has a name');
$hash = $hashOf(SiteAdmin::FILE);
$both('settings without what was read', $message('settings', ['settings' => $settings]));
$both('settings as a string', $message('settings', ['settings' => 'x', 'expectedHash' => $hash]));
$both('a setting not known', $message('settings', ['settings' => $settings + ['colour' => 'red'], 'expectedHash' => $hash]));
$both('a setting as a number', $message('settings', ['settings' => ['name' => 3], 'expectedHash' => $hash]));
$both('a time zone not there', $message('settings', ['settings' => $settings + ['timeZone' => 'Mars/Base'], 'expectedHash' => $hash]));
$both('settings changed by another', $message('settings', ['settings' => ['name' => 'Fest 2'], 'expectedHash' => $none]));
$both('Google Analytics beside the editor', $message('settings', ['settings' => $settings + ['analytics' => 'G-T1ABC2DE3F'], 'expectedHash' => $hash], null, false));
$both('Google Tag Manager beside the editor', $message('settings', ['settings' => $settings + ['tagManager' => 'GTM-ABC1234'], 'expectedHash' => $hash], null, false));
$operator = ['name' => 'Fest'];
$both('a setting of settings.php', $message('settings', ['settings' => ['name' => 'Other'], 'expectedHash' => $hash]));
$operator = [];

$theme = static fn (array $change): array => array_replace_recursive(json_decode((string) file_get_contents($packages . '/source/theme.default.json'), true, 512, JSON_THROW_ON_ERROR), $change);
$both('a theme without what was read', $message('theme', ['theme' => $theme([])]));
$both('a theme with another stylesheet', $message('theme', ['theme' => $theme(['font' => ['stylesheet' => 'https://fonts.example/x.css']]), 'expectedHash' => null]));
$both('a theme changed by another', $message('theme', ['theme' => $theme([]), 'expectedHash' => $none]));
$both('types without what was read', $message('types', ['types' => $type()]));
$both('types as a string', $message('types', ['types' => 'x', 'expectedHash' => null]));
$both('types too large', $message('types', ['types' => $type() + ['more' => str_repeat('x', 3_000_000)], 'expectedHash' => null]));
$both('types that are wrong', $message('types', ['types' => $type(['title' => 'photo']), 'expectedHash' => null]));
$both('types changed by another', $message('types', ['types' => $type(), 'expectedHash' => $none]));

// The versions kept: each file saved twice, then one of the history broken in each way.
foreach ([['theme', 'theme.json', $theme([]), $theme(['radius' => '1rem'])], ['types', 'types.json', $type(), $type(['label' => 'Stand'])]] as [$what, $file, $one, $two]) {
    foreach ([$one, $two] as $v) {
        [$status, $body] = $screen($what, [$what => $v, 'expectedHash' => $hashOf($file)]);
        check($status === 200, "{$file} saved: " . json_encode($body, JSON_UNESCAPED_UNICODE));
    }
}
check($screen('settings', ['settings' => ['name' => 'Fest 2'], 'expectedHash' => $hashOf(SiteAdmin::FILE)])[0] === 200, 'the settings saved again');
foreach ([['theme', 'theme.json'], ['types', 'types.json'], ['settings', SiteAdmin::FILE]] as [$what, $file]) {
    $kept = array_values(array_filter(array_keys(snapshot($data . '/history')), static fn (string $f): bool => str_contains(basename($f), pathinfo($file, PATHINFO_FILENAME))));
    check($kept !== [], "{$file}: a version is kept: " . json_encode(array_keys(snapshot($data . '/history'))));
    $version = $kept[0] ?? 'none';
    $hash = $hashOf($file);
    $both("{$file}: a version put back without what was read", $message("{$what}/restore", ['name' => basename($version)]));
    $both("{$file}: a version put back, changed by another", $message("{$what}/restore", ['name' => basename($version), 'expectedHash' => $none]));
    $both("{$file}: a version not there", $message("{$what}/restore", ['name' => preg_replace('/\d/', '0', basename($version)), 'expectedHash' => $hash]));
    $was = (string) file_get_contents("{$data}/history/{$version}");
    foreach (['unreadable' => '{', 'not as it must be' => '{"version":7,"name":3,"colour":1}', 'too large' => '{"x":"' . str_repeat('x', 9_000_000) . '"}'] as $how => $bytes) {
        file_put_contents("{$data}/history/{$version}", $bytes);
        $refusing = $message("{$what}/restore", ['name' => basename($version), 'expectedHash' => $hash]);
        // What is wrong with a theme is the renderer's to say (stage 5g): only what is said of the version is looked at here.
        $both("{$file}: a version {$how}", $what === 'theme' ? static fn (): ?string => preg_replace('/: E_THEME .*$/s', '', (string) $refusing()) : $refusing);
    }
    if ($what === 'theme') {
        file_put_contents("{$data}/history/{$version}", json_encode($theme(['font' => ['stylesheet' => 'https://fonts.example/x.css']]), JSON_THROW_ON_ERROR));
        $both("{$file}: a version with another stylesheet", $message("{$what}/restore", ['name' => basename($version), 'expectedHash' => $hash]));
    }
    if ($what === 'settings') {
        file_put_contents("{$data}/history/{$version}", (string) file_get_contents("{$data}/{$file}"));
        $both("{$file}: the version it is now", $message("{$what}/restore", ['name' => basename($version), 'expectedHash' => $hash]));
    }
    file_put_contents("{$data}/history/{$version}", $was);
}

// A file saved that the site cannot be opened with, and one whose pages cannot be written again. (Each
// language in turn: the file is as before after both.)
$fails = static function (int $opens) use ($open): \Closure {
    $n = 0;
    return static function () use (&$n, $opens, $open): array|string {
        return ++$n > $opens ? 'it broke' : $open();
    };
};
$replacing = static fn (int $opens, bool $stops): \Closure => static fn (): ?string => (new SiteFiles($data, $fails($opens), static fn (): PDO => $db, $packages . '/source', static fn (): \Closure => $given, $stops ? static function (string $point): void {
    if ($point === 'rebuild') {
        throw new \RuntimeException('it stopped');
    }
} : null))->replace($data . '/theme.json', json_encode($theme(['radius' => '2rem']), JSON_THROW_ON_ERROR), 'theme')[0][1]['message'] ?? null;
$before = $hashOf('theme.json');
$both('a file put back, the site not opened with it', $replacing(1, false));
$both('a file put back, the pages not written again', $replacing(9, true));
check($hashOf('theme.json') === $before, 'and it is as before');
$both('a file put back, the pages not written again after it either', $replacing(2, true));

// The version before it that cannot be kept (history/ is a file here), and settings that cannot be read.
mkdir($tmp . '/full', 0775, true);
file_put_contents($tmp . '/full/history', 'x');
file_put_contents($tmp . '/full/theme.json', '{}');
$both('a file saved, the one before it not kept', static fn (): ?string => (new SiteFiles($tmp . '/full', $open, static fn (): PDO => $db, $packages . '/source', static fn (): \Closure => $given))->replace($tmp . '/full/theme.json', '{"radius":"1rem"}', 'theme')[0][1]['message'] ?? null);
$was = (string) file_get_contents($data . '/' . SiteAdmin::FILE);
file_put_contents($data . '/' . SiteAdmin::FILE, '{');
$both('data types where the settings cannot be read', $message('types', ['types' => $type(), 'expectedHash' => $hashOf('types.json')]));
file_put_contents($data . '/' . SiteAdmin::FILE, $was);

// Types of a plugin that is on: one of the same name is not the site's to make.
mkdir($data . '/plugins/spots', 0775, true);
file_put_contents($data . '/plugins/spots/plugin.json', json_encode(['version' => 1, 'id' => 'spots', 'name' => 'Spots', 'permissions' => ['data-types'], 'types' => [['id' => 'spot'] + $type()['types'][0]]], JSON_THROW_ON_ERROR));
[$status, $body] = $post($open()['api'], '/api/plugins/spots/enable', ['permissions' => ['data-types']]);
check($status === 200, 'a plugin with a type is on: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
$clash = $message('types', ['types' => $type(['id' => 'spot']), 'expectedHash' => $hashOf('types.json')]);
// (Why, after the ": ", is the plugins' to say: stage 5b.)
$both('types with a plugin\'s', static fn (): ?string => is_string($said = $clash()) ? preg_replace('/: .*$/s', '', $said) : null);

// Its kind, once something is published.
$opened = $open();
$post($opened['api'], '/api/pages/top/load', ['initialSource' => "<Text>x</Text>\n"]);
$post($opened['api'], '/api/pages/top/publish', ['revision' => 0]);
$both('the kind of a published site', $message('settings', ['settings' => ['blogTitle' => 'Diary'], 'expectedHash' => $hashOf(SiteAdmin::FILE)]));

$post($opened['api'], '/api/pages/old/load', ['initialSource' => "<Text>x</Text>\n"]);
$both('a blog given to a site with a page of no address', $message('settings', ['settings' => ['name' => 'Fest 2', 'blogTitle' => 'Diary'], 'expectedHash' => $hashOf(SiteAdmin::FILE)]));

// Said by the gate (Standalone): the forms off, and a short time limit that cannot be extended.
$accounts = new Accounts($db, $now, hashOptions: ['cost' => 4]);
$accounts->addUser('admin', 'admin', 'admin-password-1');
file_put_contents($data . '/' . Limits::FILE, json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'time' => ['limit' => 30, 'extend' => false], 'memory' => ['limit' => -1, 'raise' => null]], JSON_THROW_ON_ERROR));
$backup = (new Backups($db, $data, $data . '/site', settingsFile: SiteAdmin::FILE))->take('manual')['id'] ?? 'none';
$gate = new Standalone($accounts, $opened['api'], $db, $packages, $data . '/site', ['http://127.0.0.1:8770'], null, $now, siteAdmin: new SiteAdmin($data, $given, $open, $db, $packages . '/source'), formsOff: 'no-site-url', limits: new Limits($data . '/' . Limits::FILE), editions: static fn (): ?array => null);
[, $headers] = $gate->handle('POST', '/api/login', json_encode(['name' => 'admin', 'password' => 'admin-password-1'], JSON_THROW_ON_ERROR), $json);
$cookie = explode(';', (string) ($headers['Set-Cookie'] ?? ''))[0];
$gated = static fn (string $method, string $target, array $body = []): \Closure => static function () use ($gate, $cookie, $json, $method, $target, $body): ?string {
    // By the cookie of the language, as a page's own requests are.
    $said = json_decode((string) $gate->handle($method, $target, $method === 'GET' ? '' : json_encode($body ?: new \stdClass(), JSON_THROW_ON_ERROR), ['cookie' => $cookie . '; wge_lang=' . Words::now()->lang(), 'origin' => 'http://127.0.0.1:8770'] + $json)[2], true);
    return $said['timeLimit']['note'] ?? $said['message'] ?? json_encode($said);
};
// Who one is, confirmed again: the switch and a backup taken out ask for it.
$gate->handle('POST', '/api/account/reauth', json_encode(['password' => 'admin-password-1'], JSON_THROW_ON_ERROR), ['cookie' => $cookie, 'origin' => 'http://127.0.0.1:8770'] + $json);
$both('the messages where the forms are off', $gated('GET', '/api/inquiries'));
$both('settings saved under a short time limit', static fn (): ?string => $gated('POST', '/api/settings', ['settings' => ['name' => 'Fest 2'], 'expectedHash' => $hashOf(SiteAdmin::FILE)])());
$both('a backup taken out under a short time limit', $gated('POST', "/api/backups/{$backup}/download"));
foreach (['/api/editions/2027/switch' => ['archivePath' => '2026'], '/api/editions/folders' => ['folder' => 'fest'], '/api/editions/2027/rename' => ['folder' => '2027b']] as $target => $body) {
    $both("{$target} under a short time limit", $gated('POST', $target, $body));
}

foreach (['a backup taken out under a short time limit', '/api/editions/2027/switch under a short time limit', '/api/editions/folders under a short time limit', '/api/editions/2027/rename under a short time limit'] as $what) {
    check(str_contains((string) $said[$what]['en'], '30 seconds'), "{$what}: it is the time that is said: {$said[$what]['en']}");
}

// ------------------------------------------------- part 5: the lists of pages, parts and files (Api)

$apiDir = $tmp . '/api';
mkdir($apiDir . '/plugins/cards', 0775, true);
file_put_contents($apiDir . '/plugins/cards/card.wge', "<Text>card</Text>\n");
file_put_contents($apiDir . '/plugins/cards/plugin.json', json_encode(['version' => 1, 'id' => 'cards', 'name' => 'Cards', 'permissions' => ['parts'], 'parts' => [['name' => 'staff-card', 'label' => 'Card', 'file' => 'card.wge']]], JSON_THROW_ON_ERROR));
$apiDb = PageStore::openDatabase('sqlite:' . $apiDir . '/wge.sqlite');
$apiPlugins = Plugins::open($apiDb, $apiDir . '/plugins', null, null, false, null, $format);
$make = static fn (array $more = []): Api => new Api(...($more + ['db' => $apiDb, 'siteDir' => $apiDir . '/site', 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'siteUrl' => 'https://fest.example/',
    'blog' => new Blog('Diary', $format, $renderer, 'https://fest.example/blog/'), 'site' => new Site('Fest', $schema, ['ja', 'en']), 'data' => null, 'plugins' => $apiPlugins, 'media' => new Media($apiDb, $apiDir . '/site', null, $now)]));
mkdir($apiDir . '/site', 0775, true);
$api = $make();
check($post($api, '/api/plugins/cards/enable', ['permissions' => ['parts']])[0] === 200, 'a plugin with a part is on');
$both('a part of a plugin\'s name', static fn (): ?string => $post($api, '/api/pages/part-staff-card/load', ['initialSource' => "<Text>x</Text>\n"])[1]['message'] ?? null);
$both('an import\'s part of a plugin\'s name', static fn (): ?string => $api->userPartRefusal('part-staff-card')[1] ?? null);
$both('an import\'s part of a name not taken', static fn (): ?string => $api->userPartRefusal('part-Bad Name')[1] ?? null);
$post($api, '/api/pages/part-side/load', ['initialSource' => "<Text>side</Text>\n", 'label' => 'Side']);
$post($api, '/api/pages/about/load', ['initialSource' => "<Part name=\"side\" />\n", 'meta' => ['title' => 'About', 'path' => 'about.html']]);
$both('a page with a part not published', static fn (): ?string => $post($api, '/api/pages/about/publish', ['revision' => 0])[1]['message'] ?? null);

// What each row that uses a picture is called, in the list of files.
$titled = static fn (string $id): \Closure => static fn (): ?string => (new ReflectionMethod(Api::class, 'describeForMedia'))->invoke($api, $id)['title'];
foreach (['part-header', 'part-header-ja', 'part-header-en', 'part-footer', 'part-footer-en', 'plugin:cards', 'plugin:gone', 'part-post', 'part-posts', 'part-page', 'part-front', 'part-page-en'] as $id) {
    $both("the title of {$id}", $titled($id));
}
$both('the title of a part in the list of deleted pages', static fn (): ?string => (new ReflectionMethod(Api::class, 'titleOf'))->invoke($api, ['id' => 'part-side', 'title' => null]));
check(array_column($said, 'en') !== [] && $said['the title of part-page-en']['en'] === 'Layout (Page · English)' && $said['the title of part-header']['en'] === 'Header', 'as the screens call them: ' . $said['the title of part-page-en']['en']);

// A source that belongs somewhere else (a layout's part's own words are the format's, stage 5g: not looked at here), and what a site without parts or forms refuses.
$alone = $make(['db' => PageStore::openDatabase('sqlite::memory:'), 'site' => null, 'plugins' => null, 'media' => null, 'siteDir' => $apiDir . '/alone', 'noForms' => true]);
mkdir($apiDir . '/alone', 0775, true);
$both('a part where there are none', static fn (): ?string => $alone->userPartRefusal('part-side')[1] ?? null);
$post($alone, '/api/pages/20261222-aaaa/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'P', 'date' => '2026-12-22']]);
$sources = ['a part' => "<Part name=\"side\" />\n", 'a form' => "<Section>\n" . $form("{$name}\n    {$send}") . "</Section>\n"];
foreach ($sources as $what => $source) {
    $both("{$what} saved where there are none", static fn (): ?string => $post($alone, '/api/pages/20261222-aaaa/draft', ['source' => $source, 'baseRevision' => 0])[1]['message'] ?? null);
    $doing = $what === 'a part' ? 'partClosed' : 'formClosed';
    $both("{$what} published where there are none", static fn (): ?string => (new ReflectionMethod(Api::class, $doing))->invoke($alone, $source, 'publish')[1]['message'] ?? null);
}

// A layout's part in a page: what it is comes first, said by the format (stage 5g), then what to do.
foreach (['save', 'publish'] as $doing) {
    $closed = static fn (): ?string => (new ReflectionMethod(Api::class, 'templateClosed'))->invoke($api, 'about', "<PostDate />\n", $doing)[1]['message'] ?? null;
    $both("a layout's part in a page ({$doing})", static fn (): ?string => is_string($said = $closed()) && preg_match('/(?:この部品を|Remove this block).*$/su', $said, $m) === 1 ? $m[0] : $said);
}

// Raw HTML that does not end closed, and one not in the draft.
$raws = ['<script>/*' => 'raw-text', '<!-- x' => 'comment', '<b class="x' => 'tag', '<script><!-- x</script>' => 'script-comment', '<plaintext>x' => 'plaintext', '<svg></svg>' => 'foreign', '<select></select>' => 'select',
    '<template></template>' => 'template', '<noscript><b class="</noscript>' => 'noscript'];
$rawApi = $make(['db' => PageStore::openDatabase('sqlite::memory:'), 'siteDir' => $apiDir . '/raw', 'plugins' => null, 'media' => null, 'rawHtml' => true]);
mkdir($apiDir . '/raw', 0775, true);
$n = 0;
foreach ($raws as $html => $problem) {
    $id = 'raw' . ++$n;
    [$status, $body] = $post($rawApi, "/api/pages/{$id}/load", ['initialSource' => "<Html>{$html}</Html>\n", 'meta' => ['title' => $id, 'path' => "{$id}.html"]]);
    check($status === 200, "a page with {$html}: " . json_encode($body, JSON_UNESCAPED_UNICODE));
    $both("raw HTML: {$problem}", static fn (): ?string => $post($rawApi, "/api/pages/{$id}/raw-html", ['content' => $html, 'trust' => true])[1]['message'] ?? null);
}
$both('raw HTML not in the draft', static fn (): ?string => $post($rawApi, '/api/pages/raw1/raw-html', ['content' => '<b>x</b>', 'trust' => true])[1]['message'] ?? null);

// The language its editor names is the one it is answered in, whatever the entry set.
[, $body] = in('ja', static fn (): array => $post($api, '/api/pages/part-staff-card/load', ['initialSource' => "<Text>x</Text>\n"], ['x-wge-lang' => 'en']));
check(($body['message'] ?? null) === $said['a part of a plugin\'s name']['en'], 'x-wge-lang: en: ' . json_encode($body, JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- part 6: a thing's title, for who reads it

$thing = static fn (array $fields): string => json_encode(['v' => 1, 'fields' => $fields], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$dataDb = PageStore::openDatabase('sqlite::memory:');
$dataApi = $make(['db' => $dataDb, 'siteDir' => $apiDir . '/data', 'plugins' => null, 'media' => null, 'data' => Data::fromDeclaration($type())]);
mkdir($apiDir . '/data', 0775, true);
$post($dataApi, '/api/pages/data-booth-a/load', ['initialSource' => $thing(['name' => 'Tea']), 'create' => true]);
$post($dataApi, '/api/pages/data-booth-b/load', ['initialSource' => $thing(['name' => '']), 'create' => true]);
$titleIn = static fn (string $id, ?Words $words = null): ?string => $words === null ? $dataApi->entryTitle($id) : $dataApi->entryTitle($id, null, $words);
check($titleIn('data-booth-a') === 'Booth：Tea' && in('en', static fn (): ?string => $titleIn('data-booth-a')) === 'Booth：Tea', 'a thing\'s title in a mail is Japanese while no language is given, whoever asks: ' . json_encode($titleIn('data-booth-a'), JSON_UNESCAPED_UNICODE));
check($titleIn('data-booth-a', Words::in('en')) === 'Booth: Tea' && preg_match(JAPANESE, (string) $titleIn('data-booth-b', Words::in('en'))) === 0, 'and in English to one who reads English: ' . json_encode($titleIn('data-booth-b', Words::in('en')), JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- part 7: the README of what is taken out

foreach (['draft', 'live'] as $of) {
    $both("the README of the site's source ({$of})", static fn (): string => (new ReflectionMethod(SiteSource::class, 'readme'))->invoke(null, $of));
}
foreach ([0, 1, 2] as $left) {
    $both("the README of a backup ({$left} left out)", static fn (): string => (new ReflectionMethod(Backups::class, 'downloadReadme'))->invoke(null, '20261222-030000', $left));
}
// In the zips themselves, in the language of the one who takes them out; the backup kept on the server has none (cron takes it, in no one's language).
$files = static function (string $zip): array {
    $out = [];
    foreach (Zip::read($zip) as $e) {
        $out[$e['name']] = Zip::extract($zip, $e);
    }
    return $out;
};
$asked = static fn (string $lang, string $method, string $target): mixed => $gate->handle($method, $target, $method === 'GET' ? '' : '{}', ['cookie' => $cookie . '; wge_lang=' . $lang, 'origin' => 'http://127.0.0.1:8770'] + $json)[2];
$both('the README in a backup\'s zip', static function () use ($asked, $files, $backup): ?string {
    $lang = Words::now()->lang();
    $ticket = json_decode((string) $asked($lang, 'POST', "/api/backups/{$backup}/download"), true)['ticket'] ?? '';
    $send = $asked($lang, 'GET', "/api/backups/download/{$ticket}");
    if (!$send instanceof \Closure) {
        return is_string($send) ? $send : null;
    }
    ob_start();
    $send();
    return $files((string) ob_get_clean())['README.txt'] ?? null;
});
check(is_dir("{$data}/backups/{$backup}") && preg_grep('/README/', array_keys(snapshot("{$data}/backups/{$backup}"))) === [], 'the backup on the server has no README');

// The site's source taken out by one who reads English, looked at in English and put back in Japanese:
// the README is no part of what is compared, nor is any word of what the look says.
$source = new SiteSource($dataApi, $dataDb, $format, Data::fromDeclaration($type()), $apiDir . '/data', $tmp, static fn (string $key): string => $key === 'name' ? 'Fest' : '', 'https://fest.example/', 'Asia/Tokyo', $now);
$post($dataApi, '/api/pages/about/load', ['initialSource' => "<Heading level=\"1\">About</Heading>\n", 'meta' => ['title' => 'About', 'path' => 'about.html']]);
$taken = [];
foreach (['ja', 'en'] as $lang) {
    $taken[$lang] = $files((string) (in($lang, static fn (): array => $source->handle('POST', 'export', '{"of":"draft"}', $json))[1]['zip'] ?? ''));
}
$both('the README in the source\'s zip', static fn (): ?string => $taken[Words::now()->lang()]['README.txt'] ?? null);
check(count($taken['en']) > 3 && array_diff_key($taken['en'], ['README.txt' => 1]) === array_diff_key($taken['ja'], ['README.txt' => 1]), 'the rest of the zip is the same bytes: ' . json_encode(array_keys($taken['en'])));
$changed = $taken['en'];
$changed['pages/about.wge'] = str_replace('About', 'About us', $changed['pages/about.wge'] ?? '');
$zip = base64_encode(Zip::build(array_map(static fn (string $name, string $bytes): array => [$name, $bytes], array_keys($changed), $changed), intdiv($clock, 1000), 'Asia/Tokyo'));
$put = static fn (string $lang, string $what, array $more = []): array => in($lang, static fn (): array => $source->handle('POST', $what, json_encode(['zip' => $zip] + $more, JSON_THROW_ON_ERROR), ['x-wge-lang' => $lang] + $json));
[$status, $look] = $put('en', 'check');
check($status === 200 && is_string($look['plan'] ?? null) && $look['plan'] === ($put('ja', 'check')[1]['plan'] ?? null), 'a source looked at: the same plan in either language: ' . json_encode($look, JSON_UNESCAPED_UNICODE));
[$status, $body] = $put('ja', 'import', ['plan' => $look['plan'] ?? '']);
check($status === 200 && ($body['ok'] ?? null) === true, 'and put back in Japanese as it was looked at in English: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(!str_contains(str_replace("\r\n", '', $said['the README of a backup (2 left out)']['en']), "\n") && str_contains($said['the README of a backup (2 left out)']['en'], '--restore-backup 20261222-030000'), 'a backup\'s: its lines end as before (CRLF), its command as it is typed');

// ------------------------------------------------- part 8: what cron's record keeps

$opening = static function (): string {
    try {
        Data::fromDeclaration(['version' => 2]);
        return '';
    } catch (DataError $e) {
        return $e->getMessage();
    }
};
foreach (['ja', 'en'] as $kept) {
    $cronDb = PageStore::openDatabase('sqlite::memory:');
    $cronDir = $tmp . '/cron-' . $kept;
    mkdir($cronDir, 0775, true);
    $cron = new Cron($cronDb, $cronDir, $now);
    $cron->run($api);
    $report = in($kept, static fn (): array => ['errors' => ['edition 2025: ' . 'エラー（前の版が残したもの）', Cron::unopened('2027', $opening(), $opening), Cron::unopened('2028', 'no folder', static fn (): string => 'no folder')]]);
    $cronDb->prepare('UPDATE cron_runs SET report = ?')->execute([json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    check($report['errors'][2] === 'edition 2028: no folder', "kept in {$kept}: what both languages say the same is kept as before, a string");
    foreach (['ja' => 'edition 2027: version: 1 にしてください', 'en' => 'edition 2027: version: '] as $lang => $starts) {
        $errors = in($lang, static fn (): array => $cron->status()['lastRun']['errors'] ?? []);
        check(count($errors) === 3 && is_string($errors[1]) && str_starts_with($errors[1], $starts) && (preg_match(JAPANESE, $errors[1]) === 1) === ($lang === 'ja'), "kept in {$kept}, read in {$lang}: " . json_encode($errors, JSON_UNESCAPED_UNICODE));
        check(($errors[0] ?? null) === 'edition 2025: エラー（前の版が残したもの）' && ($errors[2] ?? null) === 'edition 2028: no folder', "kept in {$kept}, read in {$lang}: one kept before is as it is");
    }
}

// ------------------------------------------------- part 9: what is published is the same, whichever language the screen is in

$declared = ['version' => 1, 'types' => [['id' => 'booth', 'label' => '出店', 'title' => 'name', 'page' => 'booths.html', 'sort' => ['kind', 'name'], 'card' => ['badge' => 'kind', 'button' => 'link'], 'table' => ['name', 'kind'],
    'fields' => [['name' => 'name', 'label' => '店名', 'type' => 'text', 'required' => true], ['name' => 'kind', 'label' => '種類', 'type' => 'choice', 'values' => ['飲食', '物販']], ['name' => 'link', 'label' => '公式サイト', 'type' => 'url']],
    'i18n' => ['en' => ['label' => 'Stalls', 'fields' => ['kind' => ['values' => ['飲食' => 'Food']]]]]]]];
$written = [];
$answers = [];
foreach (['ja', 'en'] as $lang) {
    $dir = "{$tmp}/public-{$lang}";
    mkdir($dir, 0775, true);
    $pDb = PageStore::openDatabase('sqlite::memory:');
    $styled = $renderer->withFormStyles(static fn (): bool => Forms::anyPublished($pDb));
    $pForms = new Forms($pDb, $format, $styled, $dir, 'https://fest.example/', $editor, [$editor], ['ja', 'en'], $now, nameIn: static fn (string $l): string => '合成の祭');
    $pApi = new Api($pDb, $dir, $format, $styled, $now, siteUrl: 'https://fest.example/', blog: new Blog('合成の日記', $format, $styled, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema, ['ja', 'en']), data: Data::fromDeclaration($declared), formAction: $pForms->actionFor(...));
    $do = static function (string $path, array $body = []) use ($post, $pApi, $lang): array {
        // The screen in $lang: its header, and what the entry sets for its request.
        return in($lang, static fn (): array => $post($pApi, $path, $body, ['x-wge-lang' => $lang]));
    };
    $publish = static function (string $id, string $source, ?array $meta = null) use ($do): void {
        [$status, $body] = $do("/api/pages/{$id}/load", ['initialSource' => $source] + (str_starts_with($id, 'data-') ? ['create' => true] : []) + ($meta === null ? [] : ['meta' => $meta]));
        check($status === 200, "{$id} made: " . json_encode($body, JSON_UNESCAPED_UNICODE));
        [$status, $body] = $do("/api/pages/{$id}/publish", ['revision' => $body['draft']['revision'] ?? $body['revision'] ?? 0]);
        check($status === 200, "{$id} published: " . json_encode($body, JSON_UNESCAPED_UNICODE));
    };
    $publish('part-header', "<Text>見出し</Text>\n");
    $publish('data-booth-a', $thing(['name' => '茶屋', 'kind' => '飲食', 'link' => 'https://tea.example/']));
    $publish('data-booth-b', $thing(['name' => '古本']));
    $publish('top', "<Section>\n  <Heading level=\"1\">合成の祭</Heading>\n</Section>\n");
    $publish('en-top', "<Text>Fest</Text>\n", ['title' => 'Fest', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']);
    $list = "<Section>\n  <Collection type=\"booth\" group=\"kind\" />\n  <Collection type=\"booth\" view=\"table\" />\n</Section>\n";
    $publish('booths', $list, ['title' => '出店', 'path' => 'booths.html']);
    $publish('en-booths', $list, ['title' => 'Stalls', 'path' => 'en/booths.html', 'lang' => 'en', 'of' => 'booths']);
    $publish('contact', "<Section>\n" . $form("{$name}\n    <Field type=\"checkbox\" name=\"agree\" label=\"同意\" required=\"true\" />\n    {$send}") . "</Section>\n", ['title' => '連絡', 'path' => 'contact.html']);
    foreach (range(1, 14) as $i) {
        $publish(sprintf('202612%02d-aaaa', $i), "<Text>記事 {$i}</Text>\n", ['title' => "記事 {$i}", 'date' => sprintf('2026-12-%02d', $i)]);
    }
    in($lang, static fn () => $pForms->writePages());
    foreach (['name=A&agree=on', 'name=A', 'name=A&more=x', 'name=&agree=on&name=B'] as $sent) {
        $answers[$lang][] = in($lang, static fn (): string => $pForms->receive('contact', 'inquiry', $sent, ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://fest.example']));
    }
    $written[$lang]['published'] = snapshot($dir);
    in($lang, static fn (): array => $pApi->rebuildSite());
    $written[$lang]['written again'] = snapshot($dir);
}
$differ = static fn (string $at): array => array_keys(array_diff_assoc($written['en'][$at], $written['ja'][$at]) + array_diff_assoc($written['ja'][$at], $written['en'][$at]));
foreach (['published', 'written again'] as $at) {
    check($differ($at) === [] && count($written['ja'][$at]) > 20, "{$at}: the same files, byte for byte, from a screen in English: " . json_encode($differ($at)));
}
$pages = $written['en']['published'];
check(str_contains($pages['booths.html'] ?? '', '未分類') && str_contains($pages['en/booths.html'] ?? '', 'Others'), 'the lists of data say what the page\'s language says, not the screen\'s: ' . ($pages['en/booths.html'] ?? ''));
check(count(array_filter(array_keys($pages), static fn (string $f): bool => str_starts_with($f, 'blog/'))) > 14, 'the blog\'s posts and list are among them: ' . json_encode(array_keys($pages)));
check(count(array_filter($pages, static fn (string $html): bool => str_contains($html, '送信'))) > 0, 'so are the pages a form answers with');
check($answers['ja'] === $answers['en'] && count(array_unique($answers['ja'])) >= 3, 'a visitor is sent on to the same pages: ' . json_encode($answers['en']));

removeTree($tmp);
echo 'php ' . PHP_VERSION . " (words of the data, forms and settings): {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) {
    echo "  FAIL {$f}\n";
}
exit($failures === [] ? 0 : 1);
