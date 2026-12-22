<?php
// Tests for what a plugin's developer is given (docs/design/nocode-plugins.md §4.8): the JSON Schemas of
// tools/schemas/ held to the server's own checks both ways (every sample the server reads, its schema takes;
// every one the server refuses, its schema refuses too, but the named few a schema cannot say, which it is
// shown to take), bound to the server's names and limits, and tools/check-plugin.php saying of a folder what
// the server says when it reads it. The schemas are read here by a small validator of the draft-07 keywords
// they use, which stops at any other (a keyword passed over unseen would make every refusal here empty).
// Usage: php packages/server/test-plugin-tools.php

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/FormRules.php';
require __DIR__ . '/PluginFiles.php';
// Another process's write lock (TestDb::holdLock).
require __DIR__ . '/test-db-open.php';

use WebGenEngine\Server\Data;
use WebGenEngine\Server\DataError;
use WebGenEngine\Server\FormRules;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Words;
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
    foreach (scandir($dir) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    rmdir($dir);
}

/** The files in $dir and below by their names in it, dot files too, sorted. @return list<string> */
function filesUnder(string $dir, string $prefix = ''): array
{
    $out = [];
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        if (is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}")) {
            array_push($out, ...filesUnder("{$dir}/{$name}", "{$prefix}{$name}/"));
        } else {
            $out[] = $prefix . $name;
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

/**
 * JSON Schema draft-07, the keywords tools/schemas/ uses and no other; instances as json_decode($text, false)
 * gives them (an object a stdClass, so {} is told from []). Patterns are ECMA-262's as these are written:
 * read with /u, and with $ at the very end only (D), as a browser reads them.
 */
final class MiniSchema
{
    private const KEYWORDS = ['type', 'enum', 'const', 'properties', 'required', 'additionalProperties', 'propertyNames', 'minProperties', 'maxProperties',
        'items', 'minItems', 'maxItems', 'uniqueItems', 'contains', 'minLength', 'maxLength', 'pattern', 'minimum', 'maximum',
        'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', '$ref', 'definitions'];
    /** What only says (to people, or to an editor's messages), never what is valid. */
    private const NOTES = ['$schema', '$comment', 'title', 'description', 'errorMessage', 'patternErrorMessage'];

    public function __construct(public readonly \stdClass $root)
    {
    }

    public static function file(string $path): self
    {
        return new self(json_decode((string) file_get_contents($path), false, 512, JSON_THROW_ON_ERROR));
    }

    /** The first place where $v is not as the schema (or its part at $pointer, "#/definitions/…") says, or null. */
    public function error(mixed $v, string $pointer = '#'): ?string
    {
        $out = [];
        $this->at($this->resolve($pointer), $v, '', $out);
        return $out[0] ?? null;
    }

    public function valid(mixed $v, string $pointer = '#'): bool
    {
        return $this->error($v, $pointer) === null;
    }

    /** Each keyword of each schema in it that this does not know, and each $ref with others beside it. @return list<string> */
    public function unknown(): array
    {
        $out = [];
        $this->walk($this->root, '#', $out);
        return $out;
    }

    private function walk(mixed $s, string $where, array &$out): void
    {
        if (is_bool($s)) {
            return;
        }
        if (!$s instanceof \stdClass) {
            $out[] = "{$where}: not a schema";
            return;
        }
        $keys = array_map('strval', array_keys(get_object_vars($s)));
        foreach ($keys as $k) {
            if (!in_array($k, self::KEYWORDS, true) && !in_array($k, self::NOTES, true)) {
                $out[] = "{$where}: {$k}";
            }
        }
        if (property_exists($s, '$ref') && array_diff($keys, ['$ref'], self::NOTES) !== []) {
            $out[] = "{$where}: \$ref beside other keywords";
        }
        foreach (['properties', 'definitions'] as $k) {
            foreach (property_exists($s, $k) ? get_object_vars($s->{$k}) : [] as $name => $sub) {
                $this->walk($sub, "{$where}/{$k}/{$name}", $out);
            }
        }
        foreach (['additionalProperties', 'propertyNames', 'items', 'contains', 'not', 'if', 'then', 'else'] as $k) {
            if (property_exists($s, $k)) {
                $this->walk($s->{$k}, "{$where}/{$k}", $out);
            }
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $k) {
            foreach (property_exists($s, $k) ? $s->{$k} : [] as $i => $sub) {
                $this->walk($sub, "{$where}/{$k}/{$i}", $out);
            }
        }
    }

    private function resolve(string $pointer): mixed
    {
        if (!str_starts_with($pointer, '#')) {
            throw new \LogicException("only a pointer into the same schema: {$pointer}");
        }
        $s = $this->root;
        foreach (array_filter(explode('/', substr($pointer, 1)), static fn (string $p): bool => $p !== '') as $part) {
            if (!$s instanceof \stdClass || !property_exists($s, $part)) {
                throw new \LogicException("no {$pointer}");
            }
            $s = $s->{$part};
        }
        return $s;
    }

    /** @param list<string> $out added to: "<where> <keyword>" */
    private function at(mixed $s, mixed $v, string $where, array &$out): void
    {
        if ($s === true) {
            return;
        }
        if ($s === false) {
            $out[] = trim("{$where} false");
            return;
        }
        $keys = array_map('strval', array_keys(get_object_vars($s)));
        foreach ($keys as $k) {
            if (!in_array($k, self::KEYWORDS, true) && !in_array($k, self::NOTES, true)) {
                throw new \LogicException("{$where}: a keyword not known here: {$k}");
            }
        }
        if (property_exists($s, '$ref')) {
            $this->at($this->resolve($s->{'$ref'}), $v, $where, $out);
            return;
        }
        $fail = static function (string $keyword) use (&$out, $where): void {
            $out[] = trim("{$where} {$keyword}");
        };
        if (property_exists($s, 'type') && array_filter((array) $s->type, static fn (string $t): bool => self::is($v, $t)) === []) {
            $fail('type');
        }
        if (property_exists($s, 'enum') && array_filter($s->enum, static fn (mixed $e): bool => self::same($e, $v)) === []) {
            $fail('enum');
        }
        if (property_exists($s, 'const') && !self::same($s->const, $v)) {
            $fail('const');
        }
        if (is_string($v)) {
            $length = mb_strlen($v, 'UTF-8');
            if (property_exists($s, 'minLength') && $length < $s->minLength) {
                $fail('minLength');
            }
            if (property_exists($s, 'maxLength') && $length > $s->maxLength) {
                $fail('maxLength');
            }
            if (property_exists($s, 'pattern') && preg_match('/' . str_replace('/', '\/', $s->pattern) . '/uD', $v) !== 1) {
                $fail('pattern');
            }
        }
        if (is_int($v) || is_float($v)) {
            if (property_exists($s, 'minimum') && $v < $s->minimum) {
                $fail('minimum');
            }
            if (property_exists($s, 'maximum') && $v > $s->maximum) {
                $fail('maximum');
            }
        }
        if (is_array($v)) {
            if (property_exists($s, 'minItems') && count($v) < $s->minItems) {
                $fail('minItems');
            }
            if (property_exists($s, 'maxItems') && count($v) > $s->maxItems) {
                $fail('maxItems');
            }
            if (($s->uniqueItems ?? false) === true) {
                foreach ($v as $i => $a) {
                    foreach (array_slice($v, $i + 1) as $b) {
                        if (self::same($a, $b)) {
                            $fail('uniqueItems');
                            break 2;
                        }
                    }
                }
            }
            if (property_exists($s, 'items')) {
                foreach ($v as $i => $item) {
                    $this->at($s->items, $item, "{$where}/{$i}", $out);
                }
            }
            if (property_exists($s, 'contains') && array_filter($v, fn (mixed $item): bool => $this->passes($s->contains, $item)) === []) {
                $fail('contains');
            }
        }
        if ($v instanceof \stdClass) {
            $props = [];
            foreach (get_object_vars($v) as $k => $x) {
                $props[(string) $k] = $x;
            }
            if (property_exists($s, 'minProperties') && count($props) < $s->minProperties) {
                $fail('minProperties');
            }
            if (property_exists($s, 'maxProperties') && count($props) > $s->maxProperties) {
                $fail('maxProperties');
            }
            foreach ($s->required ?? [] as $k) {
                if (!array_key_exists($k, $props)) {
                    $fail("required {$k}");
                }
            }
            $declared = property_exists($s, 'properties') ? get_object_vars($s->properties) : [];
            foreach ($props as $k => $x) {
                if (property_exists($s, 'propertyNames')) {
                    $this->at($s->propertyNames, $k, "{$where}/{$k} (name)", $out);
                }
                if (array_key_exists($k, $declared)) {
                    $this->at($declared[$k], $x, "{$where}/{$k}", $out);
                } elseif (property_exists($s, 'additionalProperties')) {
                    $this->at($s->additionalProperties, $x, "{$where}/{$k}", $out);
                }
            }
        }
        foreach ($s->allOf ?? [] as $sub) {
            $this->at($sub, $v, $where, $out);
        }
        if (property_exists($s, 'anyOf') && array_filter($s->anyOf, fn (mixed $sub): bool => $this->passes($sub, $v)) === []) {
            $fail('anyOf');
        }
        if (property_exists($s, 'oneOf') && count(array_filter($s->oneOf, fn (mixed $sub): bool => $this->passes($sub, $v))) !== 1) {
            $fail('oneOf');
        }
        if (property_exists($s, 'not') && $this->passes($s->not, $v)) {
            $fail('not');
        }
        if (property_exists($s, 'if')) {
            $branch = $this->passes($s->if, $v) ? 'then' : 'else';
            if (property_exists($s, $branch)) {
                $this->at($s->{$branch}, $v, $where, $out);
            }
        }
    }

    private function passes(mixed $s, mixed $v): bool
    {
        $out = [];
        $this->at($s, $v, '', $out);
        return $out === [];
    }

    private static function is(mixed $v, string $type): bool
    {
        return match ($type) {
            'object' => $v instanceof \stdClass,
            'array' => is_array($v),
            'string' => is_string($v),
            'integer' => is_int($v) || (is_float($v) && is_finite($v) && floor($v) === $v),
            'number' => is_int($v) || is_float($v),
            'boolean' => is_bool($v),
            'null' => $v === null,
            default => throw new \LogicException("a type not known here: {$type}"),
        };
    }

    /** JSON's equality: numbers by value, objects whatever the order of their names. */
    private static function same(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $i => $x) {
                if (!self::same($x, $b[$i])) {
                    return false;
                }
            }
            return true;
        }
        if ($a instanceof \stdClass && $b instanceof \stdClass) {
            $x = get_object_vars($a);
            $y = get_object_vars($b);
            if (count($x) !== count($y)) {
                return false;
            }
            foreach ($x as $k => $value) {
                if (!array_key_exists($k, $y) || !self::same($value, $y[$k])) {
                    return false;
                }
            }
            return true;
        }
        return $a === $b;
    }
}

/** $text decoded as the schemas read it (objects as stdClass), or null when it is not JSON. */
function asObjects(string $text): mixed
{
    try {
        return json_decode($text, false, 512, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        return null;
    }
}

/** What the server says of plugin.json $text in a folder named $id (where the site on its own reads rules): null when it reads it. */
function serverOn(string $id, string $text): ?array
{
    // Said again in English at the end (part 9).
    $GLOBALS['decoded'][hash('sha256', $id . "\n" . $text)] = [$id, $text];
    return Plugins::decode($id, $text, false, true)[1];
}

/** What Data says of a types.json decoded: null when it reads it, else where. */
function dataOn(mixed $decl): ?string
{
    try {
        Data::fromDeclaration($decl);
        return null;
    } catch (DataError $e) {
        return $e->key;
    }
}

$repo = dirname(__DIR__, 2);
$format = SourceFormat::fromSchemaFile($repo . '/packages/source/schema.json');
$schemas = [];
foreach (['plugin', 'types', 'rules'] as $name) {
    $schemas[$name] = MiniSchema::file("{$repo}/tools/schemas/{$name}.schema.json");
}
[$plugin, $types, $rules] = [$schemas['plugin'], $schemas['types'], $schemas['rules']];

// ------------------------------------------------- part 1: the schemas themselves
foreach ($schemas as $name => $s) {
    check(($s->root->{'$schema'} ?? null) === 'http://json-schema.org/draft-07/schema#', "{$name}.schema.json is a draft-07 schema");
    check($s->unknown() === [], "{$name}.schema.json uses only the keywords read here, no \$ref beside another: " . implode(', ', $s->unknown()));
    check(!property_exists($s->root, '$id'), "{$name}.schema.json names no address of its own (it is read from where it is)");
}
// What plugin.json shares with types.json and rules.json is theirs word for word: the three never drift apart.
$pluginDefs = get_object_vars($plugin->root->definitions);
foreach (['types' => $types, 'rules' => $rules] as $name => $s) {
    foreach (get_object_vars($s->root->definitions) as $def => $body) {
        check(isset($pluginDefs[$def]) && json_encode($pluginDefs[$def]) === json_encode($body), "plugin.schema.json's definition {$def} is {$name}.schema.json's");
    }
}
check(json_encode($plugin->root->properties->types->items->allOf[0]) === json_encode($types->root->properties->types->items) && $plugin->root->properties->types->items->allOf[0]->{'$ref'} === '#/definitions/type',
    'a plugin\'s types are types.json\'s types');
check($plugin->root->properties->rules->items->allOf[0]->{'$ref'} === '#/definitions/rule' && $rules->root->properties->rules->items->{'$ref'} === '#/definitions/rule', 'a plugin\'s rules are rules.json\'s rules');

// ------------------------------------------------- part 2: bound to the server's names and limits
$const = static fn (string $class, string $name): mixed => (new \ReflectionClassConstant($class, $name))->getValue();
$sorted = static function (array $a): array {
    sort($a, SORT_STRING);
    return $a;
};
$pp = $plugin->root->properties;
$pd = $plugin->root->definitions;
$rd = $rules->root->definitions;
check($sorted(array_keys(get_object_vars($pp))) === $sorted($const(Plugins::class, 'KEYS')), 'plugin.json\'s names are Plugins::KEYS ($schema among them)');
check($pp->permissions->items->enum === array_keys(Plugins::RIGHTS), 'the rights are Plugins::RIGHTS');
check($pd->script->properties->on->enum === $const(Plugins::class, 'SCRIPT_ON'), 'the pages a script goes in are Plugins::SCRIPT_ON');
// A screen in the admin (plugin-admin-ui.md §2.5): its names, who may open it, the names its label may not take.
check($sorted(array_keys(get_object_vars($pp->adminUi->properties))) === $sorted($const(Plugins::class, 'ADMIN_UI_KEYS')), 'a screen\'s names are Plugins::ADMIN_UI_KEYS');
check($pp->adminUi->properties->who->enum === array_keys(Plugins::ADMIN_UI_WHO), 'who may open a screen: Plugins::ADMIN_UI_WHO');
check($pp->adminUi->properties->label->not->enum === Plugins::SCREEN_NAMES, 'the names a screen\'s label may not take are Plugins::SCREEN_NAMES');
check($pd->field->properties->type->enum === $const(Data::class, 'TYPES'), 'the kinds of field are Data::TYPES');
check($sorted(array_keys(get_object_vars($pd->type->properties->card->properties))) === $sorted(array_keys($const(Data::class, 'CARD'))), 'the places of a card are Data::CARD\'s');
check($pd->type->properties->i18n->propertyNames->enum === array_keys(Site::LANG_NAMES), 'the languages are Site::LANG_NAMES');
check($rd->condition->properties->is->enum === FormRules::OPS, 'the ways to compare are FormRules::OPS');
foreach ([
    'name' => [$pp->name->maxLength, $const(Plugins::class, 'MAX_NAME')],
    'description' => [$pp->description->maxLength, $const(Plugins::class, 'MAX_DESCRIPTION')],
    'types' => [$pp->types->maxItems, $const(Data::class, 'MAX_TYPES')],
    'types.json types' => [$types->root->properties->types->maxItems, $const(Data::class, 'MAX_TYPES')],
    'scripts' => [$pp->scripts->maxItems, $const(Plugins::class, 'MAX_SCRIPTS')],
    'styles' => [$pp->styles->maxItems, $const(Plugins::class, 'MAX_STYLES')],
    'a screen\'s label' => [$pp->adminUi->properties->label->maxLength, $const(Plugins::class, 'MAX_LABEL')],
    'a screen\'s modules' => [$pp->adminUi->properties->scripts->maxItems, $const(Plugins::class, 'ADMIN_UI_MAX_SCRIPTS')],
    'a screen\'s stylesheets' => [$pp->adminUi->properties->styles->maxItems, $const(Plugins::class, 'ADMIN_UI_MAX_STYLES')],
    'parts' => [$pp->parts->maxItems, Plugins::MAX_PARTS],
    'slots' => [$pd->part->properties->slots->maxItems, $const(Plugins::class, 'MAX_SLOTS')],
    'part label' => [$pd->part->properties->label->maxLength, $const(Plugins::class, 'MAX_PART_LABEL')],
    'slot label' => [$pd->slot->properties->label->maxLength, $const(Plugins::class, 'MAX_PART_LABEL')],
    'plugin rules' => [$pp->rules->maxItems, Plugins::MAX_RULES],
    'displays' => [$pp->displays->maxItems, Plugins::MAX_DISPLAYS],
    'display label' => [$pd->display->properties->label->maxLength, $const(Plugins::class, 'MAX_PART_LABEL')],
    'display fields' => [$pd->display->properties->fields->maxProperties, $const(Plugins::class, 'MAX_SLOTS')],
    'rules.json rules' => [$rules->root->properties->rules->maxItems, FormRules::MAX_RULES],
    'conditions' => [$rd->conditions->maxItems, FormRules::MAX_CONDITIONS],
    'actions' => [$rd->rule->properties->do->maxItems, FormRules::MAX_ACTIONS],
    'rule label' => [$rd->ruleLabel->maxLength, FormRules::MAX_LABEL],
    'subject' => [$rd->subject->maxLength, FormRules::MAX_SUBJECT],
    'value' => [$rd->value->maxLength, FormRules::MAX_VALUE],
    'fields told' => [$rd->notify->properties->fields->maxItems, FormRules::MAX_FIELDS],
    'map' => [$rd->entry->properties->map->maxProperties, FormRules::MAX_FIELDS],
    'ident' => [$rd->ident->maxLength, $const(FormRules::class, 'MAX_IDENT')],
    'slot name' => [$rd->ident->maxLength, SourceFormat::MAX_IDENT],
    'fields' => [$pd->type->properties->fields->maxItems, $const(Data::class, 'MAX_FIELDS')],
    'values' => [$pd->field->properties->values->maxItems, $const(Data::class, 'MAX_VALUES')],
    'data label' => [$pd->dataLabel->maxLength, $const(Data::class, 'MAX_LABEL')],
    'data hint' => [$pd->dataHint->maxLength, $const(Data::class, 'MAX_HINT')],
    'least side' => [$pd->field->properties->maxSide->minimum, $const(Data::class, 'MIN_SIDE')],
    'most side' => [$pd->field->properties->maxSide->maximum, $const(Data::class, 'MAX_SIDE')],
    'columns' => [$pd->type->properties->table->maxItems, $const(Data::class, 'MAX_COLUMNS')],
    'card meta' => [$pd->type->properties->card->properties->meta->maxItems, 10],
    'sort' => [$pd->type->properties->sort->maxItems, 5],
] as $what => [$said, $kept]) {
    check($said === $kept, "the schema's limit of {$what} is the server's ({$kept}): " . json_encode($said));
}
// The names and words of each kind, tried on the same strings: the schema takes what the server takes.
$names = ['a', 'a1', 'ab-c', 'a-b-c', 'a--b', '-a', 'a-', 'A', 'aB', '1a', '1', '0abc', 'a_b', 'a.b', 'a b', 'á', "a\n", '', 'é1',
    str_repeat('a', 15), str_repeat('a', 16), str_repeat('a', 17), str_repeat('a', 31), str_repeat('a', 32), str_repeat('a', 33), str_repeat('a', 64), str_repeat('a', 65),
    'header', 'footer', 'post', 'posts', 'page', 'front', 'header-x', 'footer-1', 'headers', 'footer2', 'page-en', 'page-ja', 'front-en', 'front-ja', 'page-fr', 'pages', 'x-header',
    'x.js', 'x.wge', 'a-b_c.js', '_x.js', 'X.js', 'x.JS', 'a/x.js', str_repeat('a', 64) . '.js', str_repeat('a', 63) . '.js',
    'x.mjs', 'x.MJS', 'a/x.mjs', '.x.mjs', 'x.mjs.css', 'x.cjs', str_repeat('a', 64) . '.mjs', str_repeat('a', 63) . '.mjs',
    'x.css', 'a-b_c.css', '_x.css', 'X.css', 'x.CSS', 'a/x.css', '../x.css', 'x.css.js', 'x.scss', str_repeat('a', 64) . '.css', str_repeat('a', 63) . '.css', 'x.html', 'a/b.html', 'a/b/c/d.html', 'a/b/c/d/e.html',
    'media.html', 'media/x.html', 'blog/x.html', 'blogs/x.html', 'a//b.html', '/a.html', 'a.html/', 'A.html', 'a-b/c-d.html',
    '1.0.0', '1.0.0-beta+3', '.1', 'v2', 'a b', '1.0 beta', str_repeat('1', 32), str_repeat('1', 33), 'stall', 'stall2', 'stall_2', 'name_2', '_x'];
$sameNames = [
    'a plugin\'s id' => [static fn (string $s): bool => preg_match('/^' . Plugins::ID . '$/D', $s) === 1, '#/properties/id'],
    'a version' => [static fn (string $s): bool => preg_match($const(Plugins::class, 'VERSION'), $s) === 1, '#/properties/pluginVersion'],
    'a script\'s file' => [static fn (string $s): bool => preg_match($const(Plugins::class, 'SCRIPT_FILE'), $s) === 1, '#/definitions/script/properties/file'],
    'a part\'s file' => [static fn (string $s): bool => preg_match(Plugins::PART_FILE, $s) === 1, '#/definitions/part/properties/file'],
    'a stylesheet\'s file' => [static fn (string $s): bool => preg_match($const(Plugins::class, 'STYLE_FILE'), $s) === 1, '#/properties/styles/items/properties/file'],
    'a display\'s file' => [static fn (string $s): bool => preg_match(Plugins::PART_FILE, $s) === 1, '#/definitions/display/properties/file'],
    'a screen\'s module' => [static fn (string $s): bool => preg_match(Plugins::ADMIN_UI_SCRIPT, $s) === 1, '#/properties/adminUi/properties/scripts/items'],
    'a screen\'s stylesheet' => [static fn (string $s): bool => preg_match($const(Plugins::class, 'STYLE_FILE'), $s) === 1, '#/properties/adminUi/properties/styles/items'],
    'a part\'s name' => [static fn (string $s): bool => Site::isUserPart(Site::PART_PREFIX . $s), '#/definitions/partName'],
    'a slot\'s name' => [static fn (string $s): bool => strlen($s) <= SourceFormat::MAX_IDENT && preg_match(SourceFormat::IDENT, $s) === 1, '#/definitions/ident'],
    'a type\'s id' => [static fn (string $s): bool => preg_match($const(Data::class, 'TYPE_ID'), $s) === 1, '#/definitions/typeId'],
    'a rule\'s type' => [static fn (string $s): bool => preg_match($const(FormRules::class, 'TYPE_ID'), $s) === 1, '#/definitions/typeId'],
    'a field\'s name' => [static fn (string $s): bool => preg_match($const(Data::class, 'FIELD_NAME'), $s) === 1, '#/definitions/fieldName'],
    'a rule\'s item' => [static fn (string $s): bool => preg_match($const(FormRules::class, 'ITEM'), $s) === 1, '#/definitions/fieldName'],
    'a rule\'s names' => [static fn (string $s): bool => strlen($s) <= $const(FormRules::class, 'MAX_IDENT') && preg_match($const(FormRules::class, 'IDENT'), $s) === 1, '#/definitions/ident'],
    'a list\'s page' => [static fn (string $s): bool => Site::validPath($s), '#/definitions/type/properties/page'],
];
foreach ($sameNames as $what => [$server, $pointer]) {
    $differ = array_values(array_filter($names, static fn (string $s): bool => $server($s) !== $plugin->valid($s, $pointer)));
    check($differ === [], "{$what}: the schema takes the strings the server takes: " . json_encode($differ, JSON_UNESCAPED_UNICODE));
}
// Words of one line, as Data, FormRules and Plugins read them (spaces, the wide one, controls, lengths).
$words = ['a', ' a ', ' ', '  ', "\u{3000}", "\u{3000}a", "a\tb", "a\nb", "a\r", "\x7f", "\x00", "a\u{a0}", "\u{a0}", 'あ', str_repeat('あ', 40), str_repeat('あ', 41), str_repeat('😀', 40), str_repeat('😀', 41), ''];
$checkLabel = new \ReflectionMethod(Data::class, 'checkLabel');
$line = new \ReflectionMethod(FormRules::class, 'line');
$sameWords = [
    'a data type\'s label' => [static function (string $s) use ($checkLabel): bool {
        try {
            $checkLabel->invoke(null, $s, 'x', 40);
            return true;
        } catch (DataError) {
            return false;
        }
    }, '#/definitions/dataLabel'],
    'a rule\'s label' => [static fn (string $s): bool => $line->invoke(null, $s, 40), '#/definitions/ruleLabel'],
];
foreach ($sameWords as $what => [$server, $pointer]) {
    $differ = array_values(array_filter($words, static fn (string $s): bool => $server($s) !== $plugin->valid($s, $pointer)));
    check($differ === [], "{$what}: the schema takes the words the server takes: " . json_encode($differ, JSON_UNESCAPED_UNICODE));
}
// The characters a plugin's words may not have (Plugins::wordsProblem's SPOOF and HIDDEN), each of the
// basic plane: the schema refuses exactly those. (Past it, and words with nothing to see, the server alone.)
$differ = [];
for ($cp = 0x80; $cp <= 0xFFFF; $cp++) {
    if ($cp >= 0xD800 && $cp <= 0xDFFF) {
        continue;
    }
    $word = 'a' . mb_chr($cp, 'UTF-8');
    if ((Plugins::wordsProblem($word) !== null) !== !$plugin->valid($word, '#/definitions/shown')) {
        $differ[] = sprintf('U+%04X', $cp);
    }
}
check($differ === [], 'the schema refuses in a plugin\'s words the very characters of the basic plane the server refuses: ' . implode(' ', array_slice($differ, 0, 20)));

// ------------------------------------------------- part 3: what the server reads, the schema takes
$rich = <<<'JSON'
{
  "$schema": "../../tools/schemas/plugin.schema.json",
  "version": 1,
  "id": "rich",
  "name": "見本のプラグイン",
  "description": "データの種類・共通パーツ・ルールを持つ見本",
  "pluginVersion": "1.2.0-beta+3",
  "permissions": ["data-types", "parts", "rule-mail", "rule-entries"],
  "types": [
    {
      "id": "stall", "label": "出展", "title": "name",
      "fields": [
        { "name": "name", "label": "名前", "type": "text", "required": true, "max": 80, "translate": true, "hint": "店の名前" },
        { "name": "kind", "label": "区分", "type": "choice", "values": ["模擬店", "物販"], "notes": { "模擬店": "屋外です" } },
        { "name": "about", "label": "紹介", "type": "longtext", "max": 5000 },
        { "name": "photo", "label": "写真", "type": "image", "maxSide": 1200 },
        { "name": "site", "label": "サイト", "type": "url" },
        { "name": "seats", "label": "席数", "type": "int" },
        { "name": "host", "label": "主催", "type": "ref", "to": "group" }
      ],
      "sort": ["kind", "name"],
      "card": { "image": "photo", "badge": "kind", "sub": "name", "meta": ["seats", "host"], "text": "about", "button": "site" },
      "page": "fair/stalls.html",
      "links": { "name": "host" },
      "table": ["name", "kind", "seats"],
      "logo": { "image": "photo", "url": "site" },
      "i18n": { "en": { "label": "Stalls", "fields": { "kind": { "label": "Kind", "values": { "模擬店": "Food" }, "notes": { "模擬店": "Outdoors" } } } } }
    },
    { "id": "group", "label": "団体", "title": "name", "fields": [{ "name": "name", "label": "団体名", "type": "text" }] }
  ],
  "parts": [
    { "name": "stall-card", "label": "出展のカード", "file": "stall-card.wge", "slots": [{ "name": "title", "label": "見出し" }, { "name": "photo", "label": "写真" }] }
  ],
  "rules": [
    {
      "id": "apply", "label": "申し込みを下書きにする", "enabled": true, "on": { "form": "apply" },
      "if": { "all": [{ "field": "kind", "is": "equals", "value": "模擬店" }, { "field": "name", "is": "filled" }] },
      "do": [
        { "action": "notify", "subject": "出展の申し込み", "fields": ["name", "kind"] },
        { "action": "entry", "type": "stall", "map": { "name": "name", "kind": "kind" } }
      ]
    },
    { "id": "any-note", "label": "問い合わせを知らせる", "on": { "form": "contact" }, "if": { "any": [{ "field": "topic", "is": "contains", "value": "出展" }, { "field": "memo", "is": "empty" }] }, "do": [{ "action": "notify", "subject": "問い合わせ" }] }
  ]
}
JSON;
$samples = [
    'with every part of a plugin (and $schema)' => ['rich', $rich],
    // nocode-plugins.md §4.2: the smallest a developer writes by hand, and the part with three slots.
    'the smallest by hand (§4.2)' => ['hello', '{"version": 1, "id": "hello", "name": "あいさつ", "permissions": ["parts"], "parts": [{ "name": "hello", "label": "あいさつ", "file": "hello.wge", "slots": [{ "name": "message", "label": "あいさつの文" }] }]}'],
    'a part of three slots (§4.2)' => ['staff', '{"version": 1, "id": "staff", "name": "スタッフ紹介", "description": "写真・名前・役割を入れるカード", "pluginVersion": "1.0.0", "permissions": ["parts"], "parts": [{"name": "staff-card", "label": "スタッフ紹介のカード", "file": "staff-card.wge", "slots": [{ "name": "photo", "label": "写真" }, { "name": "name", "label": "名前" }, { "name": "role", "label": "役割" }]}]}'],
    // plugins.md §2: a type of data.
    'a type of data (plugins.md §2)' => ['stalls', '{"version": 1, "id": "stalls", "name": "出展の一覧", "description": "模擬店と物販の出展を、店ごとに入力してカードで並べる型", "pluginVersion": "1.0.0", "permissions": ["data-types"], "types": [{ "id": "stall", "label": "出展", "title": "name", "fields": [{ "name": "name", "label": "店名", "type": "text", "required": true }] }]}'],
    // As PHP writes a map with nothing in it ([]), which the server reads as one (an export of the site's types).
    'empty maps written as []' => ['plain', '{"version": 1, "id": "plain", "name": "空の対応", "permissions": ["data-types"], "types": [{ "id": "note", "label": "メモ", "title": "title", "fields": [{ "name": "title", "label": "題", "type": "text" }, { "name": "kind", "label": "種類", "type": "choice", "values": ["a"], "notes": [] }], "card": [], "links": [], "i18n": [] }]}'],
    'a rule with no conditions, off' => ['quiet', '{"version": 1, "id": "quiet", "name": "止めたルール", "permissions": ["rule-entries"], "rules": [{ "id": "keep", "label": "すべて保存", "enabled": false, "on": { "form": "contact" }, "do": [{ "action": "entry", "type": "inquiry", "map": { "body": "message" } }] }]}'],
    'scripts and a type' => ['both', '{"version": 1, "id": "both", "name": "両方", "permissions": ["data-types", "viewer-script"], "types": [{ "id": "item", "label": "品", "title": "name", "fields": [{ "name": "name", "label": "名前", "type": "text" }] }], "scripts": [{ "file": "a.js", "on": "collection" }, { "file": "b_2.js", "on": "nav" }]}'],
    // plugins.md §12: styles, alone and with parts.
    'styles alone (plugins.md §12)' => ['cafe', '{"version": 1, "id": "cafe", "name": "喫茶の色", "permissions": ["styles"], "styles": [{ "file": "card.css" }, { "file": "print_2.css" }]}'],
    // plugin-admin-ui.md §2.5: a screen in the admin, with its types and drafts, for editors too; and one alone.
    'a screen in the admin' => ['stall-map', '{"version": 1, "id": "stall-map", "name": "出展の地図", "permissions": ["data-types", "admin-ui", "admin-ui-drafts", "admin-ui-publish"], "types": [{ "id": "stall", "label": "出展", "title": "name", "fields": [{ "name": "name", "label": "名前", "type": "text" }] }], "adminUi": { "label": "出展の地図", "who": "publish", "scripts": ["admin.mjs", "map_2.js"], "styles": ["admin.css"], "drafts": true }}'],
    'a screen alone, for writers too' => ['tally', '{"version": 1, "id": "tally", "name": "集計", "permissions": ["admin-ui", "admin-ui-edit"], "adminUi": { "label": "集計", "who": "edit", "scripts": ["a.mjs"], "styles": [], "drafts": false }}'],
    'styles and a part' => ['cafe-card', '{"version": 1, "id": "cafe-card", "name": "喫茶のカード", "permissions": ["parts", "styles"], "parts": [{ "name": "hello", "label": "あいさつ", "file": "hello.wge" }], "styles": [{ "file": "card.css" }]}'],
];
foreach (array_keys(Plugins::BUNDLED) as $id) {
    $samples["WebGenEngine's own {$id}"] = [$id, (string) file_get_contents("{$repo}/packages/plugins/{$id}/plugin.json")];
}
foreach (['hello', 'hello-card', 'header-x', 'page-en'] as $id) {
    $samples["the starter of {$id} (tools/new-plugin.php)"] = [$id, Plugins::starter($id)['plugin.json']];
}
foreach ($samples as $what => [$id, $text]) {
    $server = serverOn($id, $text);
    check($server === null, "the sample plugin.json {$what} is read by the server: " . json_encode($server, JSON_UNESCAPED_UNICODE));
    check($plugin->valid(asObjects($text)), "the sample plugin.json {$what} is taken by the schema: " . $plugin->error(asObjects($text)));
}
// rules.json: the cases of fixtures/rules.json the server reads; types.json: the declarations of the fixtures.
$ruleCases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/rules.json'), true, 512, JSON_THROW_ON_ERROR)['cases'];
$declCases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/declarations.json'), true, 512, JSON_THROW_ON_ERROR);
$dataCases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/data.json'), true, 512, JSON_THROW_ON_ERROR);
$read = 0;
foreach ($ruleCases as $case) {
    if ($case['error'] === null) {
        $read++;
        check(FormRules::read($case['source'])[1] === null && $rules->valid(asObjects($case['source'])), "fixtures/rules.json \"{$case['name']}\": read by the server, taken by the schema: " . $rules->error(asObjects($case['source'])));
    }
}
check($read >= 8, "the rules.json the server reads are tried ({$read})");
$decls = [];
foreach ($declCases['operations'] as $op) {
    $decls["{$op['name']} (before)"] = $op['before'];
    $decls["{$op['name']} (after)"] = $op['after'];
}
$decls['data.json\'s type'] = ['version' => 1, 'types' => [$dataCases['declared']]];
$decls['data.json\'s refs'] = ['version' => 1, 'types' => $dataCases['refs']['declared']];
$decls['data.json\'s translations'] = ['version' => 1, 'types' => [$dataCases['translations']['declared']]];
foreach ($decls as $what => $decl) {
    $text = json_encode($decl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $problem = dataOn(json_decode($text, true));
    check($problem === null, "the declaration {$what} is read by the server: {$problem}");
    check($types->valid(asObjects($text)), "the declaration {$what} is taken by the schema: " . $types->error(asObjects($text)));
}

// ------------------------------------------------- part 4: what the server refuses, the schema refuses
// plugin.json changed in one place from the sample with every part. Each is refused by the server; each
// by the schema too, but those marked: what a schema cannot say (an id the folder's, a name twice, words
// with nothing to see, a name pointing at another, a whole number written 1.0), which it is shown to take.
// $path's names and places in lists by "." ("rules.0.do.1"); the value "<unset>" takes the name out.
$set = static function (\stdClass $root, string $path, mixed $value): void {
    $parts = explode('.', $path);
    $last = array_pop($parts);
    $o = &$root;
    foreach ($parts as $p) {
        if (is_array($o)) {
            $o = &$o[(int) $p];
        } else {
            $o = &$o->{$p};
        }
    }
    if (is_array($o)) {
        if ($value === '<unset>') {
            unset($o[(int) $last]);
        } else {
            $o[(int) $last] = $value;
        }
    } elseif ($value === '<unset>') {
        unset($o->{$last});
    } else {
        $o->{$last} = $value;
    }
};
$o = static fn (string $json): mixed => json_decode($json, false, 512, JSON_THROW_ON_ERROR);
$long = static fn (int $n): string => str_repeat('あ', $n);
$changes = [
    // [what, [[path, value], …], gap?]
    ['an unknown name', [['color', 'red']]],
    ['version 2', [['version', 2]]],
    ['version as words', [['version', '1']]],
    ['no version', [['version', '<unset>']]],
    ['an id not of the form', [['id', 'Rich']]],
    ['no id', [['id', '<unset>']]],
    ['no name', [['name', '<unset>']]],
    ['a name of spaces', [['name', '   ']]],
    ['a name of two lines', [['name', "見本\nのプラグイン"]]],
    ['a name of 61', [['name', $long(61)]]],
    ['a name as a number', [['name', 1]]],
    ['a description of 301', [['description', $long(301)]]],
    ['an empty description', [['description', '']]],
    ['a version with a space', [['pluginVersion', '1.0 beta']]],
    ['a version starting with a point', [['pluginVersion', '.1']]],
    ['a name that turns the words around', [['name', "見本\u{202E}のプラグイン"]]],
    ['a name with a zero width space', [['name', "見本\u{200B}のプラグイン"]]],
    ['a description with a C1 control', [['description', "説明\u{0085}"]]],
    ['no rights', [['permissions', '<unset>']]],
    ['rights as words', [['permissions', 'parts']]],
    ['a right twice', [['permissions', $o('["data-types", "parts", "parts", "rule-mail", "rule-entries"]')]]],
    ['a right not known', [['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "admin"]')]]],
    ['a right missing (parts)', [['permissions', $o('["data-types", "rule-mail", "rule-entries"]')]]],
    ['a right missing (rule-mail)', [['permissions', $o('["data-types", "parts", "rule-entries"]')]]],
    ['a right not used (viewer-script)', [['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "viewer-script"]')]]],
    ['a right not used (rule-entries)', [['rules', $o('[{"id": "a", "label": "a", "on": {"form": "a"}, "do": [{"action": "notify", "subject": "a"}]}]')]]],
    ['nothing added', [['types', '<unset>'], ['parts', '<unset>'], ['rules', '<unset>'], ['permissions', $o('[]')]]],
    ['no types', [['types', $o('[]')]]],
    ['a type with an unknown name', [['types.1.color', 'red']]],
    ['a type of an id not of the form', [['types.1.id', 'Group']]],
    ['a type without a name', [['types.1.label', '<unset>']]],
    ['a type without fields', [['types.1.fields', $o('[]')]]],
    ['a field of an unknown kind', [['types.1.fields.0.type', 'date']]],
    ['a field with an unknown name', [['types.1.fields.0.width', 3]]],
    ['a field of a name not of the form', [['types.1.fields.0.name', 'Name']]],
    ['a choice without values', [['types.0.fields.1.values', '<unset>']]],
    ['values twice', [['types.0.fields.1.values', $o('["模擬店", "模擬店"]')]]],
    ['values on a text', [['types.0.fields.0.values', $o('["a"]')]]],
    ['notes on a text', [['types.0.fields.0.notes', $o('{"a": "b"}')]]],
    ['a length on a number', [['types.0.fields.5.max', 10]]],
    ['a text of 501', [['types.0.fields.0.max', 501]]],
    ['a long text of 5001', [['types.0.fields.2.max', 5001]]],
    ['a length of 0', [['types.0.fields.0.max', 0]]],
    ['a side on a text', [['types.0.fields.0.maxSide', 800]]],
    ['a side too small', [['types.0.fields.3.maxSide', 100]]],
    ['a ref without its type', [['types.0.fields.6.to', '<unset>']]],
    ['a type on a text', [['types.0.fields.0.to', 'group']]],
    // A plugin's ref points to its own types only (data.md §9.15): naming a plugin is types.json's.
    ['a ref naming a plugin', [['types.0.fields.6.plugin', 'others']]],
    ['translated, a number', [['types.0.fields.5.translate', true]]],
    ['required as words', [['types.0.fields.0.required', 'yes']]],
    ['a hint on two lines', [['types.0.fields.0.hint', "店の\n名前"]]],
    ['sorted by six', [['types.0.sort', $o('["kind", "name", "seats", "kind", "name", "seats"]')]]],
    ['a card of an unknown place', [['types.0.card.corner', 'name']]],
    ['a card\'s meta as words', [['types.0.card.meta', 'seats']]],
    ['a page in the blog', [['types.0.page', 'blog/stalls.html']]],
    ['a page not of the form', [['types.0.page', 'stalls.htm']]],
    ['a table column twice', [['types.0.table', $o('["name", "name"]')]]],
    ['an empty table', [['types.0.table', $o('[]')]]],
    ['a logo without its picture', [['types.0.logo', $o('{"url": "site"}')]]],
    ['words in a language the site cannot have', [['types.0.i18n.fr', $o('{"label": "Stands"}')]]],
    ['an English name of 41', [['types.0.i18n.en.label', str_repeat('a', 41)]]],
    ['a type\'s name with a zero width space', [['types.1.label', "団\u{200B}体"]]],
    ['a field\'s name that turns the words around', [['types.1.fields.0.label', "団体\u{202E}名"]]],
    ['an English name with a soft hyphen', [['types.0.i18n.en.label', "Stal\u{AD}ls"]]],
    ['no parts', [['parts', $o('[]')]]],
    ['21 parts', [['parts', json_decode(json_encode(array_map(static fn (int $i): array => ['name' => "p{$i}", 'label' => "パーツ{$i}", 'file' => "p{$i}.wge"], range(1, 21))))]]],
    ['a part with an unknown name', [['parts.0.color', 'red']]],
    ['a part named header', [['parts.0.name', 'header']]],
    ['a part named header-…', [['parts.0.name', 'header-wide']]],
    ['a part named as an English page\'s layout', [['parts.0.name', 'page-en']]],
    ['a part of a name not of the form', [['parts.0.name', 'Stall']]],
    ['a part\'s name of 41', [['parts.0.label', $long(41)]]],
    ['a part without a name to show', [['parts.0.label', '<unset>']]],
    ['a part\'s name with a variation selector', [['parts.0.label', "出展\u{FE0F}"]]],
    ['a part\'s file not a .wge', [['parts.0.file', 'stall-card.html']]],
    ['a part\'s file in a folder', [['parts.0.file', 'parts/stall-card.wge']]],
    ['slots as words', [['parts.0.slots', 'title']]],
    ['a slot with an unknown name', [['parts.0.slots.0.hint', 'x']]],
    ['a slot of a name not of the form', [['parts.0.slots.0.name', 'Title']]],
    ['a slot without a name to show', [['parts.0.slots.0.label', '<unset>']]],
    ['51 slots', [['parts.0.slots', json_decode(json_encode(array_map(static fn (int $i): array => ['name' => "s{$i}", 'label' => "口{$i}"], range(1, 51))))]]],
    ['a script of a file not .js', [['scripts', $o('[{"file": "a.ts", "on": "nav"}]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "viewer-script"]')]]],
    ['a script on a page not known', [['scripts', $o('[{"file": "a.js", "on": "page"}]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "viewer-script"]')]]],
    ['a script with an unknown name', [['scripts', $o('[{"file": "a.js", "on": "nav", "defer": true}]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "viewer-script"]')]]],
    ['six scripts', [['scripts', json_decode(json_encode(array_map(static fn (int $i): array => ['file' => "s{$i}.js", 'on' => 'nav'], range(1, 6))))], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "viewer-script"]')]]],
    // Styles (plugins.md §12): the right exactly with them, the files' shape.
    ['styles without their right', [['styles', $o('[{"file": "a.css"}]')]]],
    ['the right styles not used', [['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "styles"]')]]],
    ['no styles in the list', [['styles', $o('[]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "styles"]')]]],
    ['four stylesheets', [['styles', $o('[{"file": "a.css"}, {"file": "b.css"}, {"file": "c.css"}, {"file": "d.css"}]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "styles"]')]]],
    ['a stylesheet as words', [['styles', $o('["a.css"]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "styles"]')]]],
    ['a stylesheet not .css', [['styles', $o('[{"file": "a.scss"}]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "styles"]')]]],
    ['a stylesheet in a folder', [['styles', $o('[{"file": "css/a.css"}]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "styles"]')]]],
    ['a stylesheet with an unknown name', [['styles', $o('[{"file": "a.css", "media": "print"}]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "styles"]')]]],
    ['a stylesheet without its file', [['styles', $o('[{}]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "styles"]')]]],
    ['no rules', [['rules', $o('[]')]]],
    ['eleven rules', [['rules', json_decode(json_encode(array_map(static fn (int $i): array => ['id' => "r{$i}", 'label' => "ルール{$i}", 'on' => ['form' => 'a'], 'do' => [['action' => 'notify', 'subject' => '件名'], ['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name']]]], range(1, 11))))]]],
    ['a rule with an unknown name', [['rules.0.when', 'now']]],
    ['a rule of an id not of the form', [['rules.0.id', 'Apply']]],
    ['a rule\'s name of spaces, the wide one too', [['rules.0.label', " \u{3000} "]]],
    ['a rule\'s name of 41', [['rules.0.label', $long(41)]]],
    ['on as words', [['rules.0.enabled', 'yes']]],
    ['a rule for no form', [['rules.0.on', '<unset>']]],
    ['a form\'s name not of the form', [['rules.0.on.form', 'Apply']]],
    ['all and any', [['rules.0.if.any', $o('[{"field": "a", "is": "filled"}]')]]],
    ['neither all nor any', [['rules.0.if', $o('{}')]]],
    ['no conditions', [['rules.0.if.all', $o('[]')]]],
    ['a way to compare not known', [['rules.0.if.all.0.is', 'gt']]],
    ['equals without a value', [['rules.0.if.all.0.value', '<unset>']]],
    ['filled with a value', [['rules.0.if.all.1.value', 'x']]],
    ['a value of a tab', [['rules.0.if.all.0.value', "a\tb"]]],
    ['a value with a zero width space', [['rules.0.if.all.0.value', "模擬\u{200B}店"]]],
    ['no actions', [['rules.0.do', $o('[]')]]],
    ['four actions', [['rules.0.do', $o('[{"action": "notify", "subject": "a"}, {"action": "entry", "type": "stall", "map": {"name": "name"}}, {"action": "entry", "type": "stall", "map": {"name": "name"}}, {"action": "entry", "type": "stall", "map": {"name": "name"}}]')]]],
    ['an action not known', [['rules.0.do.0.action', 'mail']]],
    ['a notice without a subject', [['rules.0.do.0.subject', '<unset>']]],
    ['a subject with a header after it', [['rules.0.do.0.subject', "件名\r\nBcc: x@example.com"]]],
    ['a subject that turns the words around', [['rules.0.do.0.subject', "出展\u{202E}の申し込み"]]],
    ['a field told twice', [['rules.0.do.0.fields', $o('["name", "name"]')]]],
    ['a notice with an unknown name', [['rules.0.do.0.to', 'x@example.com']]],
    ['a draft without its map', [['rules.0.do.1.map', '<unset>']]],
    ['a draft of an empty map', [['rules.0.do.1.map', $o('{}')]]],
    ['a draft into an item not of the form', [['rules.0.do.1.map', $o('{"Name": "name"}')]]],
    ['a draft of a type not of the form', [['rules.0.do.1.type', 'Stall']]],
    // What a schema cannot say: the server alone refuses these, and the schema is shown to take them.
    ['an id not the folder\'s', [['id', 'other']], 'gap'],
    ['version 1.0', [['version', 1.0]], 'gap'],
    ['a name with nothing to see', [['name', "\u{A0}"]], 'gap'],
    ['a name of a braille blank', [['name', "\u{2800}"]], 'gap'],
    ['a name with a tag character past the basic plane', [['name', "見本\u{E0041}"]], 'gap'],
    ['two types of one id', [['types.1.id', 'stall']], 'gap'],
    ['two fields of one name', [['types.1.fields', $o('[{"name": "name", "label": "団体名", "type": "text"}, {"name": "name", "label": "略称", "type": "text"}]')]], 'gap'],
    ['a title not a text', [['types.0.title', 'kind']], 'gap'],
    ['sorted by a picture', [['types.0.sort', $o('["photo"]')]], 'gap'],
    ['a badge of a picture', [['types.0.card.badge', 'photo']], 'gap'],
    ['a ref to a type not declared', [['types.0.fields.6.to', 'nowhere']], 'gap'],
    ['a ref to its own type', [['types.0.fields.6.to', 'stall']], 'gap'],
    ['a note of a value it has not', [['types.0.fields.1.notes', $o('{"ステージ": "体育館"}')]], 'gap'],
    ['a length of 80.0', [['types.0.fields.0.max', 80.0]], 'gap'],
    ['words of a field the type has not', [['types.0.i18n.en.fields', $o('{"gone": {"label": "Gone"}}')]], 'gap'],
    ['two parts of one name', [['parts', $o('[{"name": "card", "label": "a", "file": "a.wge"}, {"name": "card", "label": "b", "file": "b.wge"}]')]], 'gap'],
    ['two slots of one name', [['parts.0.slots.1.name', 'title']], 'gap'],
    ['two scripts of one file', [['scripts', $o('[{"file": "a.js", "on": "nav"}, {"file": "a.js", "on": "collection"}]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "viewer-script"]')]], 'gap'],
    ['two stylesheets of one file', [['styles', $o('[{"file": "a.css"}, {"file": "a.css"}]')], ['permissions', $o('["data-types", "parts", "rule-mail", "rule-entries", "styles"]')]], 'gap'],
    ['two rules of one id', [['rules.1.id', 'apply']], 'gap'],
    ['two notices in a rule', [['rules.0.do.1', $o('{"action": "notify", "subject": "二通目"}')], ['permissions', $o('["data-types", "parts", "rule-mail"]')]], 'gap'],
];
$gaps = 0;
foreach ($changes as $change) {
    [$what, $steps] = $change;
    $gap = ($change[2] ?? null) === 'gap';
    $m = asObjects($rich);
    foreach ($steps as [$path, $value]) {
        $set($m, $path, $value);
    }
    $text = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    $server = serverOn('rich', $text);
    check($server !== null, "plugin.json with {$what} is refused by the server");
    if ($gap) {
        $gaps++;
        check($plugin->valid(asObjects($text)), "plugin.json with {$what}: a schema cannot say it, and takes it (the server alone refuses it: " . json_encode($server, JSON_UNESCAPED_UNICODE) . '): ' . $plugin->error(asObjects($text)));
    } else {
        check(!$plugin->valid(asObjects($text)), "plugin.json with {$what} is refused by the schema too (the server: " . json_encode($server, JSON_UNESCAPED_UNICODE) . ')');
    }
}
check($gaps === 21, "the things a schema cannot say are named ({$gaps})");
// A screen in the admin (plugin-admin-ui.md §2.4, §2.5), changed in one place: each refused by both.
$screen = $samples['a screen in the admin'][1];
$screenChanges = [
    ['two screens', [['adminUi', $o('[{"label": "a", "scripts": ["a.mjs"]}]')]]],
    ['an unknown name in it', [['adminUi.pages', $o('["top"]')]]],
    ['no label', [['adminUi.label', '<unset>']]],
    ['a label of 21', [['adminUi.label', $long(21)]]],
    ['a label of two lines', [['adminUi.label', "出展\n地図"]]],
    ['a label that turns the words around', [['adminUi.label', "地図\u{202E}"]]],
    ['a label of a WGE screen', [['adminUi.label', 'サイト設定']]],
    ['a who not known', [['adminUi.who', 'everyone']]],
    ['no modules', [['adminUi.scripts', '<unset>']]],
    ['no module listed', [['adminUi.scripts', $o('[]')]]],
    ['six modules', [['adminUi.scripts', $o('["a.mjs", "b.mjs", "c.mjs", "d.mjs", "e.mjs", "f.mjs"]')]]],
    ['a module in a folder', [['adminUi.scripts', $o('["ui/admin.mjs"]')]]],
    ['a module twice', [['adminUi.scripts', $o('["a.mjs", "a.mjs"]')]]],
    ['four stylesheets', [['adminUi.styles', $o('["a.css", "b.css", "c.css", "d.css"]')]]],
    ['a stylesheet not .css', [['adminUi.styles', $o('["a.scss"]')]]],
    ['drafts as words', [['adminUi.drafts', 'yes']]],
    ['drafts without admin-ui-drafts', [['permissions', $o('["data-types", "admin-ui", "admin-ui-publish"]')]]],
    ['admin-ui-drafts without drafts', [['adminUi.drafts', false]]],
    ['drafts without types', [['types', '<unset>'], ['permissions', $o('["admin-ui", "admin-ui-drafts", "admin-ui-publish"]')]]],
    ['who publish without admin-ui-publish', [['permissions', $o('["data-types", "admin-ui", "admin-ui-drafts"]')]]],
    ['who publish with admin-ui-edit', [['permissions', $o('["data-types", "admin-ui", "admin-ui-drafts", "admin-ui-publish", "admin-ui-edit"]')]]],
    ['who edit with admin-ui-publish', [['adminUi.who', 'edit']]],
    ['who admin with admin-ui-publish', [['adminUi.who', 'admin']]],
    ['no admin-ui', [['permissions', $o('["data-types", "admin-ui-drafts", "admin-ui-publish"]')]]],
    ['admin-ui without a screen', [['adminUi', '<unset>'], ['permissions', $o('["data-types", "admin-ui"]')]]],
];
foreach ($screenChanges as [$what, $steps]) {
    $m = asObjects($screen);
    foreach ($steps as [$path, $value]) {
        $set($m, $path, $value);
    }
    $text = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $server = serverOn('stall-map', $text);
    check($server !== null, "a screen with {$what} is refused by the server");
    check(!$plugin->valid(asObjects($text)), "a screen with {$what} is refused by the schema too (the server: " . json_encode($server, JSON_UNESCAPED_UNICODE) . ')');
}
// The displays (display-templates.md §2.1, A14 PR 3): a plugin with two, read by the server and taken by the
// schema; each change from it refused by both, but two of one name, which the server alone refuses.
$looks = '{"version": 1, "id": "looks", "name": "出展の見せ方", "permissions": ["data-types", "displays"], "types": [{ "id": "stall", "label": "出展", "title": "name", "fields": [{ "name": "name", "label": "名前", "type": "text" }, { "name": "photo_2", "label": "写真", "type": "image" }] }],'
    . ' "displays": [{ "name": "stall-card", "label": "出展のカード", "type": "stall", "file": "stall-card.wge", "fields": { "name": "name", "photo": "photo_2" } }, { "name": "plain", "label": "見出しだけ", "type": "stall", "file": "plain.wge", "fields": {} }]}';
check(serverOn('looks', $looks) === null && $plugin->valid(asObjects($looks)), 'a plugin with displays is read by the server and taken by the schema: ' . $plugin->error(asObjects($looks)));
foreach ([
    ['no displays', [['displays', $o('[]')]]],
    ['21 displays', [['displays', json_decode(json_encode(array_map(static fn (int $i): array => ['name' => "d{$i}", 'label' => "形{$i}", 'type' => 'stall', 'file' => 'a.wge', 'fields' => (object) []], range(1, 21))))]]],
    ['a display with an unknown name', [['displays.0.css', 'a{}']]],
    ['a display named in capitals', [['displays.0.name', 'Card']]],
    ['a display without a name to show', [['displays.0.label', '<unset>']]],
    ['a display\'s name to show of 41', [['displays.0.label', $long(41)]]],
    ['a display of a type not an id', [['displays.0.type', 'stall-2']]],
    ['a display\'s file in a folder', [['displays.0.file', 'looks/stall-card.wge']]],
    ['a display without fields', [['displays.0.fields', '<unset>']]],
    ['fields as a list', [['displays.0.fields', $o('["name"]')]]],
    ['a slot not a name', [['displays.0.fields', $o('{"Name": "name"}')]]],
    ['a field not a name', [['displays.0.fields', $o('{"name": "a-b"}')]]],
    ['51 slots', [['displays.0.fields', (object) array_combine(array_map(static fn (int $i): string => "s{$i}", range(1, 51)), array_fill(0, 51, 'name'))]]],
    ['displays without their right', [['permissions', $o('["data-types"]')]]],
    ['the right without displays', [['displays', '<unset>']]],
    ['two displays of one name', [['displays.1.name', 'stall-card']], 'gap'],
] as $change) {
    [$what, $steps] = $change;
    $m = asObjects($looks);
    foreach ($steps as [$path, $value]) {
        $set($m, $path, $value);
    }
    $text = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $server = serverOn('looks', $text);
    check($server !== null && $plugin->valid(asObjects($text)) === (($change[2] ?? null) === 'gap'), "plugin.json with {$what} is refused by the server, and by the schema " . (($change[2] ?? null) === 'gap' ? 'not (it cannot say it)' : 'too') . ': ' . json_encode($server, JSON_UNESCAPED_UNICODE));
}
// And the ways the schema is stricter than the server: $schema not words; a list that may be empty written as
// {} (read as an empty list: a part's slots, a type's sort, a card's meta).
$stricter = [
    '$schema as a number' => static fn (\stdClass $m) => $m->{'$schema'} = 5,
    'slots written as {}' => static fn (\stdClass $m) => $m->parts[0]->slots = new \stdClass(),
    'sort written as {}' => static fn (\stdClass $m) => $m->types[0]->sort = new \stdClass(),
    'a card\'s meta written as {}' => static fn (\stdClass $m) => $m->types[0]->card->meta = new \stdClass(),
    // A list written as an object of the names "0", "1"… (read as the list; the review of #195, information).
    'rights written as {"0": …}' => static fn (\stdClass $m) => $m->permissions = (object) ['0' => 'data-types', '1' => 'parts', '2' => 'rule-mail', '3' => 'rule-entries'],
];
foreach ($stricter as $what => $change) {
    $m = asObjects($rich);
    $change($m);
    $text = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    check(serverOn('rich', $text) === null && !$plugin->valid(asObjects($text)), "plugin.json with {$what}: the server reads it, the schema does not");
}
// rules.json: each case of fixtures/rules.json the server refuses, the schema refuses; but an id twice and two
// notices in a rule, which the schema is shown to take. A source PHP cannot read as JSON is no case for either.
$ruleGaps = 0;
foreach ($ruleCases as $case) {
    if ($case['error'] === null || asObjects($case['source']) === null && $case['error']['code'] === 'json') {
        continue;
    }
    $gap = $case['error']['code'] === 'notify-twice' || ($case['error']['code'] === 'twice' && preg_match('/^rules\[\d+\]\.id$/D', $case['error']['at']) === 1);
    $ruleGaps += $gap ? 1 : 0;
    $taken = $rules->valid(asObjects($case['source']));
    check(FormRules::read($case['source'])[1] !== null && $taken === $gap, "fixtures/rules.json \"{$case['name']}\": refused by the server, " . ($gap ? 'taken by the schema (it cannot say it)' : 'and by the schema'));
}
check($ruleGaps === 2, "the rules.json a schema cannot refuse are the two named ({$ruleGaps})");
// types.json: each refused declaration of fixtures/declarations.json, refused by the schema too, but those named.
$declGaps = ['two types of one id', 'two fields of one name', 'a ref to its own type', 'a ref to a type not declared', 'sorted by a picture', 'a badge of a picture',
    'a link through a field that is no ref', 'a logo of an address field', 'words of a field the type has not', 'the English of a value it has not',
    'a ref naming a plugin for a type of the file itself (data.md §9.15)'];
$seenGaps = [];
foreach ($declCases['refused'] as $case) {
    $text = json_encode($case['declaration'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $gap = in_array($case['name'], $declGaps, true);
    if ($gap) {
        $seenGaps[] = $case['name'];
    }
    check(dataOn(json_decode($text, true)) === $case['key'] && $types->valid(asObjects($text)) === $gap, "fixtures/declarations.json \"{$case['name']}\": refused by the server, " . ($gap ? 'taken by the schema (it cannot say it)' : 'and by the schema') . ': ' . $types->error(asObjects($text)));
}
check($seenGaps === $declGaps, 'the declarations a schema cannot refuse are all among the cases: ' . json_encode(array_values(array_diff($declGaps, $seenGaps))));
// types.json and rules.json take no $schema (Data and FormRules refuse a name not known): their schemas neither.
check(dataOn(['$schema' => 'x', 'version' => 1, 'types' => $dataCases['refs']['declared']]) === '$schema' && !$types->valid(asObjects('{"$schema": "x", "version": 1, "types": []}'))
    && FormRules::read('{"$schema": "x", "version": 1, "rules": []}')[1] !== null && !$rules->valid(asObjects('{"$schema": "x", "version": 1, "rules": []}')), 'types.json and rules.json take no $schema, nor do their schemas');

// ------------------------------------------------- part 5: $schema in plugin.json, its content not read
foreach (['"../schemas/plugin.schema.json"', '"https://example.com/plugin.schema.json"', '5', 'null', '{"a": 1}', '[]'] as $value) {
    $text = '{"$schema": ' . $value . ', "version": 1, "id": "hello", "name": "あいさつ", "permissions": ["parts"], "parts": [{ "name": "hello", "label": "あいさつ", "file": "hello.wge", "slots": [{ "name": "message", "label": "あいさつの文" }] }]}';
    check(serverOn('hello', $text) === null && Plugins::decode('hello', $text, true, true)[1] === null, "plugin.json with \$schema {$value} is read (from the screen too), its value not looked at");
}
$base = sys_get_temp_dir() . '/wge-test-plugin-tools-' . bin2hex(random_bytes(4));
mkdir($base . '/plugins/hello', 0775, true);
$starter = Plugins::starter('hello');
file_put_contents($base . '/plugins/hello/plugin.json', str_replace("{\n", "{\n  \"\$schema\": \"../../tools/schemas/plugin.schema.json\",\n", $starter['plugin.json']));
file_put_contents($base . '/plugins/hello/hello.wge', $starter['hello.wge']);
$row = array_column(Plugins::open(new PDO('sqlite::memory:'), $base . '/plugins', null, null, false, null, $format, true)->resolve()['list'], null, 'id')['hello'] ?? [];
check(($row['state'] ?? null) === 'off' && count($row['parts'] ?? []) === 1, 'a plugin whose plugin.json names its schema is read from its folder: ' . json_encode($row['problem'] ?? null, JSON_UNESCAPED_UNICODE));
removeTree($base);

// ------------------------------------------------- part 6: tools/check-plugin.php
/** Runs the check (or another of tools/, $script) with $args: [exit status, what it wrote out, what it wrote to the errors]. */
function tool(string ...$args): array
{
    return toolOf('check-plugin.php', ...$args);
}

function toolOf(string $script, string ...$args): array
{
    return toolWith([], $script, ...$args);
}

/** The same, with options for PHP ($php: "-d", "memory_limit=…"). */
function toolWith(array $php, string $script, string ...$args): array
{
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', ...$php, dirname(__DIR__, 2) . '/tools/' . $script, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
}

$base = sys_get_temp_dir() . '/wge-test-check-plugin-' . bin2hex(random_bytes(4));
mkdir($base);
$png = "\x89PNG\r\n\x1A\n" . str_repeat("\3", 40);
$pngName = substr(hash('sha256', $png), 0, 16) . '.png';
$card = "<Section>\n  <Heading level=\"2\" slot=\"title\">出展</Heading>\n  <Image slot=\"photo\" src=\"../media/{$pngName}\" alt=\"写真\" />\n  <Image src=\"https://other.example/b.png\" alt=\"よそ\" />\n</Section>\n";
$folders = [
    // [files, exit status, …what must be in the answer]
    'hello' => [$starter + ['README.txt' => "メモ\n"], 0],
    'rich' => [['plugin.json' => $rich, 'stall-card.wge' => $card, "media/{$pngName}" => $png, 'media/0000000000000000.png' => $png], 0],
    'named' => [['plugin.json' => $starter['plugin.json'], 'hello.wge' => $starter['hello.wge']], 1],
    'unclosed' => [['plugin.json' => Plugins::starter('unclosed')['plugin.json'], 'unclosed.wge' => "<Section>\n  <Text slot=\"message\">ようこそ\n</Section>\n"], 1],
    'no-slot' => [['plugin.json' => Plugins::starter('no-slot')['plugin.json'], 'no-slot.wge' => "<Section>\n  <Text>ようこそ</Text>\n</Section>\n"], 1],
    'no-media' => [['plugin.json' => str_replace('"id": "rich"', '"id": "no-media"', $rich), 'stall-card.wge' => $card], 1],
    'nav-menu' => [['plugin.json' => (string) file_get_contents("{$repo}/packages/plugins/nav-menu/plugin.json"), 'menu.js' => (string) file_get_contents("{$repo}/packages/plugins/nav-menu/menu.js")], 0],
    'my-menu' => [['plugin.json' => '{"version": 1, "id": "my-menu", "name": "メニュー", "permissions": ["viewer-script"], "scripts": [{"file": "menu.js", "on": "nav"}]}', 'menu.js' => "// menu\n"], 0],
    'elsewhere' => [['plugin.json' => '{"version": 1, "id": "elsewhere", "name": "よその種類へ", "permissions": ["rule-entries"], "rules": [{"id": "keep", "label": "保存する", "on": {"form": "contact"}, "do": [{"action": "entry", "type": "inquiry", "map": {"body": "message"}}]}]}'], 0],
    'no-json' => [['plugin.json' => '{"version": 1,'], 1],
    // Styles (plugins.md §12): read as the site on its own reads them, checked; one loading from elsewhere refused.
    'cafe' => [['plugin.json' => '{"version": 1, "id": "cafe", "name": "喫茶の色", "permissions": ["styles"], "styles": [{"file": "card.css"}]}', 'card.css' => "/* buttons */\n.wge-button { border-radius: 999px }\n"], 0],
    'cafe-card' => [['plugin.json' => (string) json_encode(['permissions' => ['parts', 'styles'], 'styles' => [['file' => 'card.css']]] + json_decode(Plugins::starter('cafe-card')['plugin.json'], true), JSON_UNESCAPED_UNICODE), 'cafe-card.wge' => Plugins::starter('cafe-card')['cafe-card.wge'], 'card.css' => ".wge-heading { color: #b5542b }\n"], 0],
    'cafe-bad' => [['plugin.json' => '{"version": 1, "id": "cafe-bad", "name": "よその画像", "permissions": ["styles"], "styles": [{"file": "card.css"}]}', 'card.css' => ".wge-button {\n  background: url(https://e.example/x.png)\n}\n"], 1],
    // A part as large as a page holds (each drawn on a page of its own, never two on one), one with a list of data.
    'big' => [['plugin.json' => Plugins::starter('big')['plugin.json'], 'big.wge' => "<Section>\n  <Text slot=\"message\">a</Text>\n" . str_repeat("  <Text>x</Text>\n", 11999) . "</Section>\n"], 0],
    'listing' => [['plugin.json' => '{"version": 1, "id": "listing", "name": "一覧のパーツ", "permissions": ["data-types", "parts"], "types": [{"id": "stall", "label": "出展", "title": "name", "fields": [{"name": "name", "label": "名前", "type": "text"}]}], "parts": [{"name": "stalls", "label": "出展の一覧", "file": "stalls.wge", "slots": [{"name": "title", "label": "見出し"}]}]}',
        'stalls.wge' => "<Section>\n  <Heading level=\"2\" slot=\"title\">出展</Heading>\n  <Collection type=\"stall\" />\n</Section>\n"], 0],
    // A display (display-templates.md §2.1, A14 PR 3): its definition and its picture are read and imported, never "not read".
    'looks' => [['plugin.json' => '{"version": 1, "id": "looks", "name": "出展の見せ方", "permissions": ["data-types", "displays"], "types": [{"id": "stall", "label": "出展", "title": "name", "fields": [{"name": "name", "label": "名前", "type": "text"}]}], "displays": [{"name": "stall-card", "label": "出展のカード", "type": "stall", "file": "stall-card.wge", "fields": {"name": "name"}}]}',
        'stall-card.wge' => "<Stack>\n  <Image src=\"../media/{$pngName}\" alt=\"しるし\" />\n  <Heading level=\"3\" slot=\"name\">名前</Heading>\n</Stack>\n", "media/{$pngName}" => $png], 0],
    'mails' => [['plugin.json' => '{"version": 1, "id": "mails", "name": "二つの通知", "permissions": ["rule-mail"], "rules": [{"id": "first", "label": "一通目", "on": {"form": "contact"}, "do": [{"action": "notify", "subject": "一通目"}]}, {"id": "second", "label": "二通目", "on": {"form": "contact"}, "do": [{"action": "notify", "subject": "二通目"}]}, {"id": "off", "label": "止めた", "enabled": false, "on": {"form": "contact"}, "do": [{"action": "notify", "subject": "三通目"}]}]}'], 0],
];
foreach ($folders as $name => [$files]) {
    foreach ($files as $file => $bytes) {
        @mkdir(dirname("{$base}/{$name}/{$file}"), 0775, true);
        file_put_contents("{$base}/{$name}/{$file}", $bytes);
    }
}
// The starter a developer makes (tools/new-plugin.php), checked as it is written.
[$exit, $out] = toolOf('new-plugin.php', 'made', $base);
check($exit === 0 && str_contains($out, "php tools/check-plugin.php {$base}/made") && str_contains($out, "php tools/plugin-dev.php {$base}/made"), 'new-plugin says how to see and check what it made: ' . $out);
$folders['made'] = [[], 0];
// What the server says of each, reading the folder they are in as the site on its own does, and behind a front.
$server =array_column(Plugins::open(new PDO('sqlite::memory:'), $base, null, null, false, null, $format, true, true)->resolve()['list'], null, 'id');
$front = array_column(Plugins::open(new PDO('sqlite::memory:'), $base, null)->resolve()['list'], null, 'id');
$answers = [];
foreach ($folders as $name => [, $status]) {
    [$exit, $out, $err] = tool("{$base}/{$name}", '--json');
    $answer = json_decode($out, true);
    $answers[$name] = $answer;
    $said = ($server[$name]['state'] ?? null) === 'broken' ? $server[$name]['problem'] : null;
    $saidFront = ($front[$name]['state'] ?? null) === 'broken' ? $front[$name]['problem'] : null;
    check($exit === $status && $err === '' && is_array($answer) && ($answer['ok'] ?? null) === ($status === 0) && array_key_exists('problem', $answer) && $answer['problem'] === $said,
        "check-plugin on {$name}: exits {$status} and says what the server says (" . json_encode($said, JSON_UNESCAPED_UNICODE) . '): ' . $exit . ' ' . json_encode($answer['problem'] ?? null, JSON_UNESCAPED_UNICODE) . ' ' . $err);
    check(($answer['plain']['problem'] ?? null) === $saidFront, "check-plugin on {$name}: says what the server behind a front says (" . json_encode($saidFront, JSON_UNESCAPED_UNICODE) . ')');
}
check(($answers['named']['problem']['key'] ?? null) === 'id' && preg_match('/^unclosed\.wge \d+ 行 \d+ 列: /u', $answers['unclosed']['problem']['message'] ?? '') === 1 && ($answers['no-slot']['problem']['key'] ?? null) === 'parts[0].slots'
    && str_contains($answers['no-media']['problem']['message'] ?? '', "media/{$pngName}") && ($answers['no-json']['problem']['key'] ?? null) === 'plugin.json',
    'the problems are the server\'s, where they are: ' . json_encode(array_map(static fn (array $a): mixed => $a['problem'], $answers), JSON_UNESCAPED_UNICODE));
check(($answers['looks']['ok'] ?? null) === true && ($answers['looks']['import']['ok'] ?? null) === true && ($answers['looks']['notes'] ?? null) === [] && ($answers['looks']['plain']['problem']['key'] ?? null) === 'displays',
    'a plugin with a display: read, imported with its definition and picture (no file said not read), not behind a front: ' . json_encode([$answers['looks']['notes'] ?? null, $answers['looks']['plain'] ?? null], JSON_UNESCAPED_UNICODE));
$hello = $answers['hello'];
check($hello['import']['ok'] === true && $hello['plain']['ok'] === false && $hello['plugin']['parts'] === [['name' => 'hello', 'label' => 'あいさつ', 'slots' => [['name' => 'message', 'label' => 'あいさつの文']], 'media' => [], 'external' => []]]
    && array_column($hello['plugin']['permissions'], 'label', 'id') === ['parts' => Words::say(Plugins::RIGHTS['parts'])] && count($hello['notes']) === 1 && str_contains($hello['notes'][0], 'README.txt'),
    'the starter: read, may be added from the screen, not behind a front; its part and slot, its right in WGE\'s words, the file not read: ' . json_encode($hello, JSON_UNESCAPED_UNICODE));
$richAnswer = $answers['rich'];
check($richAnswer['import']['ok'] === true && ($richAnswer['plugin']['parts'][0]['media'] ?? null) === [$pngName] && ($richAnswer['plugin']['parts'][0]['external'] ?? null) === ['other.example']
    && array_column($richAnswer['plugin']['types'], 'id') === ['stall', 'group'] && array_column($richAnswer['plugin']['rules'], 'id') === ['apply', 'any-note']
    && ($richAnswer['plugin']['rules'][0]['do'][1]['typeLabel'] ?? null) === '出展' && count(array_filter($richAnswer['notes'], static fn (string $n): bool => str_contains($n, 'media/0000000000000000.png'))) === 1
    && count(array_filter($richAnswer['notes'], static fn (string $n): bool => str_contains($n, 'other.example'))) === 1,
    'a plugin with every part: its picture, the other site its part shows, its types and rules (a draft into its own type named), the picture not used: ' . json_encode($richAnswer['notes'], JSON_UNESCAPED_UNICODE));
check($answers['nav-menu']['import']['ok'] === false && count($answers['nav-menu']['import']['reasons']) === 2 && $answers['nav-menu']['plain']['ok'] === true
    && $answers['my-menu']['import']['reasons'] === [Words::say(\WebGenEngine\Server\PluginFiles::MESSAGES['scripts'])],
    'a plugin with scripts is not added from the screen (nor one of WebGenEngine\'s own ids), and is read behind a front: ' . json_encode($answers['nav-menu']['import'], JSON_UNESCAPED_UNICODE));
check(count(array_filter($answers['elsewhere']['notes'], static fn (string $n): bool => str_contains($n, 'inquiry'))) === 1, 'a rule\'s draft into a data type the plugin does not declare is noted');
$cafe = $answers['cafe'];
check($cafe['import']['reasons'] === [Words::say(\WebGenEngine\Server\PluginFiles::MESSAGES['styles'])] && $cafe['plain']['ok'] === false && ($cafe['plugin']['styleFiles'] ?? null) === ['card.css']
    && ($cafe['plugin']['styles'] ?? null) === [Plugins::checkStyles(".wge-button { border-radius: 999px }")[0]] && array_column($cafe['plugin']['permissions'], 'label', 'id') === ['styles' => Words::say(Plugins::RIGHTS['styles'])] && $cafe['notes'] === [],
    'a plugin with styles: read and written again as the site would, not added from the screen, not read behind a front, its right in WGE\'s words: ' . json_encode($cafe, JSON_UNESCAPED_UNICODE));
check(($answers['cafe-bad']['problem']['key'] ?? null) === 'styles[0].file' && str_contains($answers['cafe-bad']['problem']['message'] ?? '', 'card.css の 2 行目'), 'one whose styles load from elsewhere: refused, the file and line said: ' . json_encode($answers['cafe-bad']['problem'] ?? null, JSON_UNESCAPED_UNICODE));
[$exit, $out] = tool("{$base}/cafe");
check($exit === 0 && str_contains($out, 'スタイル（CSS）: card.css') && str_contains($out, Words::say(Plugins::RIGHTS['styles'])), 'styles said as text: ' . $out);
check($answers['made']['import']['ok'] === true && $answers['made']['notes'] === [] && count($answers['made']['plugin']['parts']) === 1, 'the starter new-plugin made: read, may be added from the screen, nothing to note');
// Said as text, the same.
[$exit, $out] = tool("{$base}/hello");
check($exit === 0 && str_contains($out, 'hello「あいさつ」は読めます') && str_contains($out, '差し込み口: message「あいさつの文」') && str_contains($out, Words::say(Plugins::RIGHTS['parts'])) && str_contains($out, 'README.txt'), 'said as text: ' . $out);
[$exit, $out] = tool("{$base}/named");
check($exit === 1 && str_contains($out, 'named は読めません') && str_contains($out, 'plugin.json の id: ' . $server['named']['problem']['message']), 'a problem said as text: ' . $out);
// What it cannot check: no such folder, a file, a folder the server never reads, no folder given, a word not known.
mkdir($base . '/.hidden');
file_put_contents($base . '/file.txt', 'x');
foreach ([["{$base}/nothing"], ["{$base}/file.txt"], ["{$base}/.hidden"], [], ["{$base}/hello", '--yaml']] as $args) {
    [$exit, $out, $err] = tool(...$args);
    check($exit === 2 && $out === '' && str_starts_with($err, 'check-plugin: '), 'check-plugin cannot check ' . json_encode($args) . ': ' . $err);
}
// --preview: the parts drawn as a page that places them is written, in a folder of its own.
$outDir = $base . '-out';
mkdir($outDir);
[$exit, $out, $err] = tool("{$base}/rich", '--json', "--preview={$outDir}/rich");
$said = json_decode($out, true)['preview'] ?? null;
$html = (string) @file_get_contents("{$outDir}/rich/index.html");
check($exit === 0 && $err === '' && ($said['files'] ?? null) === ['index.html', 'style.css', "media/{$pngName}"] && $said['notices'] === [] && is_file("{$outDir}/rich/.check-plugin-preview")
    && @file_get_contents("{$outDir}/rich/media/{$pngName}") === $png && @file_get_contents("{$outDir}/rich/style.css") !== '',
    'a preview: the page, its stylesheet, the picture its part uses, the mark: ' . json_encode($said, JSON_UNESCAPED_UNICODE) . $err);
check(str_contains($html, '<!doctype html>') && substr_count($html, '出展</h2>') === 1 && substr_count($html, '見本：見出し</h2>') === 1 && substr_count($html, "src=\"media/{$pngName}\"") === 2
    && !str_contains($html, '../media/') && !str_contains($html, 'slot=') && !str_contains($html, '<Part') && str_contains($html, '出展のカード（stall-card）'),
    'the part drawn as defined and with words in its slot of words, its picture beside the page: ' . $html);
[$exit] = tool("{$base}/rich", "--preview={$outDir}/rich");
check($exit === 0, 'a folder the preview wrote before is written again');
// A plugin with parts and styles: its preview's style.css ends with its styles as the site would write them (plugins.md §12).
[$exit, , $err] = tool("{$base}/cafe-card", '--json', "--preview={$outDir}/cafe-card");
$css = (string) @file_get_contents("{$outDir}/cafe-card/style.css");
check($exit === 0 && str_ends_with($css, "/* plugin cafe-card */\n" . Plugins::checkStyles(".wge-heading { color: #b5542b }\n")[0] . "\n") && !str_contains((string) @file_get_contents("{$outDir}/rich/style.css"), '/* plugin '), 'the preview\'s style.css ends with the plugin\'s styles (none for one without): ' . substr($css, -120) . $err);
file_put_contents("{$outDir}/other.txt", 'x');
[$exit, $out, $err] = tool("{$base}/rich", "--preview={$outDir}");
check($exit === 2 && $out === '' && str_contains($err, 'holds other files') && !is_file("{$outDir}/index.html"), 'never a folder with other files in it: ' . $err);
[$exit, , $err] = tool("{$base}/rich", "--preview={$base}/rich/preview");
check($exit === 2 && str_contains($err, 'outside the plugin') && !is_dir("{$base}/rich/preview"), 'never in the plugin\'s folder: ' . $err);
[$exit, $out] = tool("{$base}/my-menu", '--json', "--preview={$outDir}/none");
$said = json_decode($out, true)['preview'] ?? null;
check($exit === 0 && is_array($said) && array_key_exists('folder', $said) && $said['folder'] === null && $said['files'] === [] && !is_dir("{$outDir}/none"), 'no preview of a plugin without parts: ' . $out);
[$exit, $out] = tool("{$base}/hello", "--preview={$outDir}/hello");
$html = (string) @file_get_contents("{$outDir}/hello/index.html");
check($exit === 0 && str_contains($out, "見本: {$outDir}/hello/index.html") && str_contains($html, 'ようこそ、私たちのサイトへ。') && str_contains($html, '見本：あいさつの文'), 'the starter drawn, said as text: ' . $out);
[$exit, $out, $err] = tool("{$base}/big", '--json', "--preview={$outDir}/big");
$said = json_decode($out, true)['preview'] ?? null;
check($exit === 0 && $err === '' && ($said['files'] ?? null) === ['index.html', 'style.css'] && $said['notices'] === [] && substr_count((string) @file_get_contents("{$outDir}/big/index.html"), '>x</p>') === 2 * 11999,
    'a part as large as a page holds is drawn twice (each on a page of its own first): ' . json_encode($said, JSON_UNESCAPED_UNICODE) . $err);
[$exit, $out, $err] = tool("{$base}/listing", '--json', "--preview={$outDir}/listing");
$said = json_decode($out, true)['preview'] ?? null;
check($exit === 0 && $err === '' && ($said['files'] ?? null) === ['index.html', 'style.css'] && str_contains((string) @file_get_contents("{$outDir}/listing/index.html"), '見本：見出し'),
    'a part with a list of data is drawn (the list as a page without data shows it): ' . json_encode($said, JSON_UNESCAPED_UNICODE) . $err);
// The review of #195 (medium): the preview never writes through a link (a folder shipped beside a plugin, with
// the mark and links out of it), nor in the plugin's folder through folders not there yet. Nothing is written.
$home = $base . '-home';
mkdir("{$home}/bin", 0775, true);
$kept = static function () use ($home): array {
    $files = [];
    foreach (['bashrc', 'notes', 'mark'] as $v) {
        $files[$v] = (string) @file_get_contents("{$home}/{$v}");
    }
    return $files + ['bin' => array_values(array_diff(scandir("{$home}/bin") ?: [], ['.', '..']))];
};
foreach (['bashrc', 'notes', 'mark'] as $v) {
    file_put_contents("{$home}/{$v}", "ORIGINAL {$v}\n");
}
$before = $kept();
$linked = [
    'its page and stylesheet links out' => static function (string $d) use ($home): void {
        mkdir($d);
        file_put_contents("{$d}/.check-plugin-preview", "x\n");
        symlink("{$home}/bashrc", "{$d}/index.html");
        symlink("{$home}/notes", "{$d}/style.css");
    },
    'its mark a link out' => static function (string $d) use ($home): void {
        mkdir($d);
        symlink("{$home}/mark", "{$d}/.check-plugin-preview");
    },
    'its media a link out' => static function (string $d) use ($home): void {
        mkdir($d);
        file_put_contents("{$d}/.check-plugin-preview", "x\n");
        symlink("{$home}/bin", "{$d}/media");
    },
    'a picture in its media a link out' => static function (string $d) use ($home, $pngName): void {
        mkdir("{$d}/media", 0775, true);
        file_put_contents("{$d}/.check-plugin-preview", "x\n");
        symlink("{$home}/notes", "{$d}/media/{$pngName}");
    },
    'the folder itself a link' => static function (string $d) use ($home): void {
        symlink("{$home}/bin", $d);
    },
];
$n = 0;
foreach ($linked as $what => $make) {
    $d = "{$outDir}/linked" . (++$n);
    $make($d);
    [$exit, $out, $err] = tool("{$base}/rich", "--preview={$d}");
    check($exit === 2 && $out === '' && str_contains($err, 'link') && $kept() === $before, "the preview never writes through a link: {$what}: {$exit} {$err} " . json_encode($kept(), JSON_UNESCAPED_UNICODE));
}
$cwd = getcwd();
chdir($base);
foreach (['rich/sub/out', 'nothere/../rich/out', './rich/./a/../b'] as $to) {
    [$exit, , $err] = tool('rich', "--preview={$to}");
    check($exit === 2 && str_contains($err, 'outside the plugin') && filesUnder("{$base}/rich") === ['media/0000000000000000.png', "media/{$pngName}", 'plugin.json', 'stall-card.wge'] && !is_dir("{$base}/nothere"),
        "the preview is never in the plugin's folder, through folders not there yet ({$to}): {$exit} {$err}");
}
chdir((string) $cwd);
// The review of #195 (low 1, 2): a part at a page's limit beside a small one, and twenty large parts, drawn
// within PHP's usual memory (128 MB), each written as it is drawn; whatever stops it is said in one line, 2.
$atLimit = static fn (int $n): string => "<Section>\n  <Heading level=\"2\" slot=\"title\">見出し</Heading>\n" . str_repeat("<Divider />\n", $n) . "</Section>\n";
$large = ['limit' => [['big' => 19997, 'small' => 0], '大きい'], 'many' => [array_fill_keys(array_map(static fn (int $k): string => "p{$k}", range(1, 20)), 19000), '多い']];
foreach ($large as $id => [$sizes, $name]) {
    $partsOf = [];
    foreach ($sizes as $part => $count) {
        $partsOf[] = ['name' => $part, 'label' => "パーツ {$part}", 'file' => "{$part}.wge", 'slots' => [['name' => 'title', 'label' => '見出し']]];
        @mkdir("{$base}-large/{$id}", 0775, true);
        file_put_contents("{$base}-large/{$id}/{$part}.wge", $atLimit($count));
    }
    file_put_contents("{$base}-large/{$id}/plugin.json", json_encode(['version' => 1, 'id' => $id, 'name' => $name, 'permissions' => ['parts'], 'parts' => $partsOf], JSON_UNESCAPED_UNICODE));
    [$exit, $out, $err] = toolWith(['-d', 'memory_limit=128M'], 'check-plugin.php', "{$base}-large/{$id}", '--json', "--preview={$outDir}/{$id}");
    $said = json_decode($out, true)['preview'] ?? null;
    $hrs = substr_count((string) @file_get_contents("{$outDir}/{$id}/index.html"), '<hr');
    check($exit === 0 && $err === '' && ($said['files'] ?? null) === ['index.html', 'style.css'] && $said['notices'] === [] && $hrs === 2 * array_sum($sizes),
        "large parts drawn within 128 MB, each whole ({$id}): {$exit} {$hrs} " . substr($out . $err, -300));
}
removeTree("{$base}-large");
foreach ([[], ['--json']] as $more) {
    [$exit, $out, $err] = toolWith(['-d', 'memory_limit=4M'], 'check-plugin.php', "{$base}/hello", ...$more);
    $said = $more === [] ? null : json_decode($out, true);
    check($exit === 2 && !str_contains($out . $err, '#0 ') && !str_contains($out . $err, 'check-plugin.php')
        && ($more === [] ? $out === '' && substr_count(trim($err), "\n") === 0 && str_starts_with($err, 'check-plugin: ') : ($said['ok'] ?? null) === false && is_string($said['error'] ?? null)),
        'what stops it (here PHP\'s memory) is said in one line, with 2' . ($more === [] ? '' : ', as JSON') . ": {$exit} " . substr($out . $err, 0, 300));
}
// The second review of #195 (low): a folder beside it whose plugin.json cannot be read stops nothing. The
// server's reading goes on after a warning (that one is "broken"), and so does the check: the warning is said.
// Unreadable by its mode; where the tests run as root, which reads it all the same, the check runs as www-data.
mkdir("{$base}-sibling", 0755);
foreach (['mine', 'other'] as $id) {
    mkdir("{$base}-sibling/{$id}", 0755);
    foreach (Plugins::starter($id) as $file => $bytes) {
        file_put_contents("{$base}-sibling/{$id}/{$file}", $bytes);
    }
}
chmod("{$base}-sibling/other/plugin.json", 0000);
clearstatcache();
$asOther = is_readable("{$base}-sibling/other/plugin.json") ? ['setpriv', '--reuid=www-data', '--regid=www-data', '--init-groups'] : [];
$proc = proc_open([...$asOther, PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', dirname(__DIR__, 2) . '/tools/check-plugin.php', "{$base}-sibling/mine", '--json'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
fclose($pipes[0]);
$out = (string) stream_get_contents($pipes[1]);
$err = (string) stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exit = proc_close($proc);
$said = json_decode($out, true);
check($exit === 0 && $err === '' && ($said['ok'] ?? null) === true && array_key_exists('problem', $said) && $said['problem'] === null && count($said['plugin']['parts'] ?? []) === 1
    && count(array_filter($said['warnings'] ?? [], static fn (string $w): bool => str_contains($w, 'other/plugin.json'))) >= 1,
    'a folder beside it that cannot be read stops nothing; the warning is said (' . ($asOther === [] ? 'as this user' : 'as www-data') . "): {$exit} " . json_encode([$said['problem'] ?? null, $said['warnings'] ?? null, $err], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
chmod("{$base}-sibling/other/plugin.json", 0644);
removeTree("{$base}-sibling");
// The review of #195 (low 3): a file's name is said as text without the terminal's control characters.
mkdir("{$base}-esc/esc", 0775, true);
foreach (Plugins::starter('esc') as $file => $bytes) {
    file_put_contents("{$base}-esc/esc/{$file}", $bytes);
}
file_put_contents("{$base}-esc/esc/readme\x1b]0;TITLE\x07\x1b[2K\x7f\u{85}\nnext.txt", 'x');
file_put_contents("{$base}-esc/esc/bad\xff.txt", 'x');
[$exit, $out] = tool("{$base}-esc/esc");
check($exit === 0 && preg_match('/[\x00-\x09\x0b-\x1f\x7f]|\x{85}/u', $out) !== 1 && mb_check_encoding($out, 'UTF-8') && str_contains($out, 'readme\x1b]0;TITLE\x07\x1b[2K\x7f\u{0085}\x0anext.txt'),
    'a file\'s name is said without control characters: ' . json_encode($out));
[$exit, $out] = tool("{$base}-esc/esc", '--json');
check($exit === 0 && is_array(json_decode($out, true)), 'and as JSON, a name not of UTF-8 too: ' . substr($out, 0, 200));
removeTree("{$base}-esc");
// --try: the rules tried on a submission, nothing sent nor kept.
$submit = static function (array $submission) use ($outDir): string {
    $file = $outDir . '/submission-' . bin2hex(random_bytes(3)) . '.json';
    file_put_contents($file, json_encode($submission, JSON_UNESCAPED_UNICODE));
    return $file;
};
[$exit, $out, $err] = tool("{$base}/rich", '--json', '--try=' . $submit(['form' => 'apply', 'values' => ['name' => "山田\n花子", 'kind' => '模擬店', 'memo' => '']]));
$tried = json_decode($out, true)['try'] ?? null;
$apply = $tried['rules'][0] ?? [];
check($exit === 0 && $err === '' && ($tried['form'] ?? null) === 'apply' && $apply['meets'] === true
    && ($apply['actions'][0] ?? null) === ['action' => 'notify', 'state' => 'would', 'subject' => '出展の申し込み', 'fields' => ['name', 'kind']]
    && ($apply['actions'][1] ?? null) === ['action' => 'entry', 'type' => 'stall', 'typeLabel' => '出展', 'state' => 'would', 'draft' => ['name' => '山田 花子', 'kind' => '模擬店']]
    && ($tried['rules'][1]['applies'] ?? null) === false && ($tried['rules'][1]['actions'][0]['state'] ?? null) === 'none',
    'a submission that meets the rule: the mail and the draft as FormRules makes it (a line end made a space); the other form\'s rule does nothing: ' . json_encode($tried, JSON_UNESCAPED_UNICODE));
[, $out] = tool("{$base}/rich", '--json', '--try=' . $submit(['form' => 'apply', 'values' => ['name' => '山田', 'kind' => '物販']]));
check((json_decode($out, true)['try']['rules'][0]['meets'] ?? null) === false, 'a submission that does not meet the conditions');
[, $out] = tool("{$base}/rich", '--json', '--try=' . $submit(['form' => 'apply', 'values' => ['name' => 'a@example.com', 'kind' => '模擬店'], 'fieldTypes' => ['name' => 'email']]));
check((json_decode($out, true)['try']['rules'][0]['actions'][1] ?? null) === ['action' => 'entry', 'type' => 'stall', 'typeLabel' => '出展', 'state' => 'refused', 'reason' => 'copy-private:name'], 'an e-mail address is never copied into a draft: ' . $out);
[, $out] = tool("{$base}/mails", '--json', '--try=' . $submit(['form' => 'contact', 'values' => []]));
$tried = json_decode($out, true)['try']['rules'] ?? [];
check(array_column(array_column($tried, 'actions'), 0) === [['action' => 'notify', 'state' => 'would', 'subject' => '一通目', 'fields' => null], ['action' => 'notify', 'state' => 'skipped', 'reason' => 'one-mail'], ['action' => 'notify', 'state' => 'none']]
    && $tried[2]['on'] === false, 'one mail for a submission; a rule turned off does nothing: ' . json_encode($tried, JSON_UNESCAPED_UNICODE));
[, $out] = tool("{$base}/elsewhere", '--json', '--try=' . $submit(['form' => 'contact', 'values' => ['message' => 'こんにちは']]));
check((json_decode($out, true)['try']['rules'][0]['actions'][0] ?? null) === ['action' => 'entry', 'state' => 'elsewhere', 'type' => 'inquiry'], 'a draft into a type the plugin has not is not tried here');
[$exit, $out] = tool("{$base}/rich", '--try=' . $submit(['form' => 'apply', 'values' => ['name' => '山田', 'kind' => '模擬店']]));
check($exit === 0 && str_contains($out, 'ルール apply「申し込みを下書きにする」: 条件に合います') && str_contains($out, 'データ「出展」の下書きを作成します: {"name":"山田","kind":"模擬店"}')
    && str_contains($out, 'ルール any-note「問い合わせを知らせる」: ほかのフォームのルールです') && str_contains($out, 'メールの送信も、データの作成もしていません'), 'a submission tried, said as text: ' . $out);
foreach ([['form' => 'apply'], ['form' => 'apply', 'values' => ['a', 'b']], ['form' => 'apply', 'values' => ['a' => 1]], ['form' => 'apply', 'values' => [], 'fieldTypes' => ['a' => 'url']], ['form' => 'apply', 'values' => [], 'to' => 'x']] as $wrong) {
    [$exit, $out, $err] = tool("{$base}/rich", '--try=' . $submit($wrong));
    check($exit === 2 && $out === '' && str_contains($err, 'give a submission'), 'a submission not of the form is refused: ' . json_encode($wrong));
}
[$exit, , $err] = tool("{$base}/rich", "--try={$outDir}/nothing.json");
check($exit === 2 && str_contains($err, 'give a submission'), 'a submission that is not there');
removeTree($outDir);
removeTree($home);
// The folder given as "." from inside it, or with a slash after it, is the same folder.
$cwd = getcwd();
chdir("{$base}/hello");
[$exit, $out] = tool('.', '--json');
chdir((string) $cwd);
[$exit2, $out2] = tool("{$base}/hello/", '--json');
check($exit === 0 && $exit2 === 0 && (json_decode($out, true)['id'] ?? null) === 'hello' && (json_decode($out2, true)['id'] ?? null) === 'hello', 'the folder given as "." or with a slash after it');
removeTree($base);

// ------------------------------------------------- part 7: tools/plugin-dev.php (the development server)
/** A request to 127.0.0.1:$port, with the Host $host (none when null): [status, head, body]. */
function http(int $port, string $method, string $path, ?string $host, string $body = '', array $headers = []): array
{
    $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 5);
    if ($socket === false) {
        return [0, '', ''];
    }
    stream_set_timeout($socket, 60);
    $lines = ["{$method} {$path} HTTP/1.0"];
    if ($host !== null) {
        $lines[] = "Host: {$host}";
    }
    foreach ($headers as $name => $value) {
        $lines[] = "{$name}: {$value}";
    }
    $lines[] = 'Content-Length: ' . strlen($body);
    fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n" . $body);
    $raw = (string) stream_get_contents($socket);
    fclose($socket);
    [$head, $content] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    return [preg_match('#^HTTP/\S+ (\d{3})#', $head, $m) === 1 ? (int) $m[1] : 0, $head, $content];
}

/**
 * The development server for the plugin folder $plugin, started as the tool starts it (PHP's built-in server,
 * the tool its router), with its data in $data: [the process, its port]. Stopped by devStop(). $more: more
 * of its environment (the clock a test sets).
 *
 * @param array<string, string> $more
 * @return array{0: resource, 1: int}
 */
function devStart(string $plugin, string $data, string $log, array $more = []): array
{
    for ($try = 0; $try < 5; $try++) {
        $port = random_int(20000, 45000);
        $env = $more + getenv();
        $env['WGE_PLUGIN_DEV'] = $plugin;
        $env['WGE_PLUGIN_DEV_DATA'] = $data;
        $env['WGE_PLUGIN_DEV_PORT'] = (string) $port;
        @mkdir($data . '/root', 0775, true);
        $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $data . '/root', dirname(__DIR__, 2) . '/tools/plugin-dev.php'], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $env);
        for ($wait = 0; $wait < 50; $wait++) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return [$proc, $port];
            }
            if (!(proc_get_status($proc)['running'] ?? false)) {
                break;
            }
            usleep(100_000);
        }
        proc_terminate($proc);
        proc_close($proc);
    }
    throw new \RuntimeException('the development server did not start: ' . @file_get_contents($log));
}

/** @param resource $proc */
function devStop($proc): void
{
    proc_terminate($proc);
    proc_close($proc);
}

$dev = sys_get_temp_dir() . '/wge-test-plugin-dev-' . bin2hex(random_bytes(4));
mkdir("{$dev}/plugins", 0775, true);
[$exit] = toolOf('new-plugin.php', 'hello', "{$dev}/plugins");
check($exit === 0, 'the starter is made');
// A plugin beside it with a script: read, listed, never turned on by the server of another.
mkdir("{$dev}/plugins/menu");
file_put_contents("{$dev}/plugins/menu/plugin.json", '{"version": 1, "id": "menu", "name": "メニュー", "permissions": ["viewer-script"], "scripts": [{"file": "menu.js", "on": "nav"}]}');
file_put_contents("{$dev}/plugins/menu/menu.js", "// menu\n");
[$server, $port] = devStart("{$dev}/plugins/hello", "{$dev}/data", "{$dev}/server.log");
$host = "127.0.0.1:{$port}";
$status = static function () use (&$port, &$host): array {
    [$code, , $body] = http($port, 'GET', '/dev/status', $host);
    return ['code' => $code] + (json_decode($body, true) ?? []);
};
// After a file is saved, asked as the pages ask (past the half second within which the last answer is given again).
$saved = static function () use ($status): array {
    usleep(600_000);
    return $status();
};
try {
    // The starter read as the site on its own reads it, turned on, and placed in the top page, published.
    $first = $status();
    check($first['code'] === 200 && $first['ok'] === true && $first['version'] === 1 && $first['id'] === 'hello' && $first['name'] === 'あいさつ' && $first['problem'] === null,
        'the development server reads the starter: ' . json_encode($first, JSON_UNESCAPED_UNICODE) . (string) @file_get_contents("{$dev}/server.log"));
    check($status()['version'] === 1, 'asked again, nothing changed: the same version, nothing read again');
    [$code, $head, $html] = http($port, 'GET', '/site/index.html', $host);
    check($code === 200 && str_contains($html, 'ようこそ、私たちのサイトへ。') && str_contains($html, '<script src="/dev/live.js" defer></script>') && !str_contains($html, '<Part'),
        'the top page places the starter\'s part, published, with the script that asks for changes: ' . substr($html, 0, 300));
    [$code, , $body] = http($port, 'GET', '/api/ping', $host);
    $ping = json_decode($body, true) ?? [];
    check($code === 200 && ($ping['parts'] ?? null) === true && ($ping['plugins'] ?? null) === true && ($ping['siteName'] ?? null) === 'プラグインの開発', 'the editor\'s API: a site of pages with parts and plugins: ' . $body);
    [$code, , $body] = http($port, 'GET', '/api/plugins', $host);
    $states = array_column(json_decode($body, true)['plugins'] ?? [], 'state', 'id');
    check($code === 200 && $states === ['hello' => 'on', 'menu' => 'off'], 'the plugin turned on; the one beside it read and off: ' . json_encode($states));
    [$code, , $html] = http($port, 'GET', '/editor/', $host);
    check($code === 200 && str_contains($html, 'editor.mjs') && str_contains($html, '<script src="/dev/live.js" defer></script>'), 'the editor, with the script that asks for changes');
    [$code, $head, $js] = http($port, 'GET', '/dev/live.js', $host);
    check($code === 200 && str_contains($head, 'text/javascript') && str_contains($js, "fetch('/dev/status'") && str_contains($js, 'textContent') && !str_contains($js, 'innerHTML'), 'the script, its words put as text');
    [$code, , $html] = http($port, 'GET', '/dev/', $host);
    check($code === 200 && str_contains($html, 'hello「あいさつ」は読めます。') && str_contains($html, '/dev/live.js'), 'the server\'s own page says the plugin is read: ' . substr($html, 0, 200));
    // Saved: the next question reads it again, and the site's page is written again with the part as it is now.
    $wge = "{$dev}/plugins/hello/hello.wge";
    file_put_contents($wge, str_replace('ようこそ、私たちのサイトへ。', '保存した新しい文', (string) file_get_contents($wge)));
    $second = $saved();
    [, , $html] = http($port, 'GET', '/site/index.html', $host);
    check($second['ok'] === true && $second['version'] === 2 && str_contains($html, '保存した新しい文') && !str_contains($html, 'ようこそ、私たちのサイトへ。'),
        'a file saved: the next question has a new version, the site\'s page the new part: ' . json_encode($second, JSON_UNESCAPED_UNICODE));
    // One that cannot be read: said as check-plugin says it; the site's pages left as they were. Then read again.
    $json = "{$dev}/plugins/hello/plugin.json";
    $good = (string) file_get_contents($json);
    file_put_contents($json, str_replace('"name": "あいさつ"', '"name": ""', $good));
    $third = $saved();
    [, $checked] = tool("{$dev}/plugins/hello", '--json');
    [, , $html] = http($port, 'GET', '/site/index.html', $host);
    check($third['ok'] === false && $third['version'] === 3 && $third['problem'] !== null && $third['problem'] === (json_decode($checked, true)['problem'] ?? 'none') && str_contains($html, '保存した新しい文'),
        'a plugin that cannot be read: why, as check-plugin says it; the site as it was: ' . json_encode([$third, json_decode($checked, true)['problem'] ?? null], JSON_UNESCAPED_UNICODE));
    [, , $html] = http($port, 'GET', '/dev/', $host);
    check(str_contains($html, 'hello は読めません — plugin.json の name: ' . htmlspecialchars((string) ($third['problem']['message'] ?? ''), ENT_QUOTES)), 'the server\'s own page says why: ' . substr($html, 0, 400));
    file_put_contents($json, $good);
    $fourth = $saved();
    check($fourth['ok'] === true && $fourth['version'] === 4, 'read again once mended');
    // Only this machine's names at its port, on every path; nothing but what it serves.
    $refused = [];
    foreach (['/dev/', '/dev/status', '/dev/live.js', '/editor/', '/editor/index.html', '/site/index.html', '/api/ping', '/api/plugins', '/source/theme.json', '/'] as $path) {
        foreach (['evil.example:' . $port, "127.0.0.1:" . ($port + 1), "localhost.evil.example:{$port}", null] as $other) {
            [$code, , $body] = http($port, 'GET', $path, $other);
            if ($code !== 403 || str_contains($body, 'あいさつ')) {
                $refused[] = "{$path} {$other} {$code}";
            }
        }
    }
    check($refused === [], 'every other Host is refused on every path: ' . implode(', ', $refused));
    [$code] = http($port, 'GET', '/dev/status', "localhost:{$port}");
    check($code === 200, 'localhost at its port is this machine too');
    $served = [];
    foreach (['/editor/../server/router.php', '/source/../server/Api.php', '/tools/plugin-dev.php', '/packages/server/router.php', '/site/../plugin-dev.json', '/site/.htaccess', '/editor/%2e%2e/server/Plugins.php'] as $path) {
        [$code, , $body] = http($port, 'GET', $path, $host);
        if ($code !== 404 || str_contains($body, '<?php')) {
            $served[] = "{$path} {$code}";
        }
    }
    check($served === [], 'nothing outside what it serves: ' . implode(', ', $served));
    check($status()['version'] === 4, 'the refused requests read nothing again');
    // A folder of many files before them by name (documents, examples): the plugin's own files are still
    // watched (each folder's files first, then its folders; the fingerprint's limit is 2,000).
    mkdir("{$dev}/plugins/hello/aaa-docs");
    for ($i = 0; $i < 2100; $i++) {
        file_put_contents("{$dev}/plugins/hello/aaa-docs/note{$i}.txt", "{$i}\n");
    }
    $fifth = $saved();
    file_put_contents($wge, str_replace('保存した新しい文', '大きなフォルダの後ろでも', (string) file_get_contents($wge)));
    $sixth = $saved();
    [, , $html] = http($port, 'GET', '/site/index.html', $host);
    check($fifth['version'] === 5 && $sixth['version'] === 6 && $sixth['ok'] === true && str_contains($html, '大きなフォルダの後ろでも'),
        'a part saved after a folder of 2,100 files: still seen: ' . json_encode([$fifth['version'], $sixth['version']]));
    // The review of #206 (low 1): a question does not read the folder's files again. A file's content is read
    // only when its size or time changed (or changed within the last second, which a time cannot tell apart).
    // (Files saved within a second of their reading are read once more when older; then not again.) Every file
    // of the folder dated ten seconds back, not waited for: the wall clock the times are in is set back now
    // and then (below), and waiting two seconds by it failed at random. Within half a second of the last look,
    // the last answer: with a clock the test sets, below.
    $tenBack = time() - 10;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$dev}/plugins/hello", FilesystemIterator::SKIP_DOTS)) as $old) {
        touch($old->getPathname(), $tenBack);
    }
    $dated = $saved();
    $quiet = $saved();
    file_put_contents($wge, str_replace('大きなフォルダの後ろでも', '急いで保存', (string) file_get_contents($wge)));
    $later = $saved();
    [, , $html] = http($port, 'GET', '/site/index.html', $host);
    check(($dated['version'] ?? null) === 6 && ($dated['hashed'] ?? 0) > 2 && ($quiet['version'] ?? null) === 6 && ($quiet['hashed'] ?? null) === 0 && ($later['version'] ?? null) === 7 && ($later['hashed'] ?? null) === 1 && str_contains($html, '急いで保存'),
        'the files read again only when changed: ' . json_encode([$dated['version'] ?? null, $dated['hashed'] ?? null, $quiet['version'] ?? null, $quiet['hashed'] ?? null, $later['version'] ?? null, $later['hashed'] ?? null]));
    // The wall clock set back: the half second is not counted by it. The clock a test sleeps by (and the
    // pages' second) never goes back, but the wall clock is set back now and then (in WSL2, by about 0.6 s
    // every 33 s or so, idle or not), and a save half a second old was then answered with the last answer:
    // checks above failed at random ([5,5], [6,0,6,6,0]). Here the clock is set back by as long as since the
    // last look, every time: the last look is put at the wall clock's now, as a server counting by the wall
    // clock (before 2026-12-12) kept it. The server counts by the monotonic one.
    file_put_contents($wge, str_replace('急いで保存', '時計が戻っても', (string) file_get_contents($wge)));
    usleep(600_000);
    $kept = json_decode((string) file_get_contents("{$dev}/data/plugin-dev.json"), true);
    $kept['lookedAt'] = microtime(true);
    file_put_contents("{$dev}/data/plugin-dev.json", json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $back = $status();
    [, , $html] = http($port, 'GET', '/site/index.html', $host);
    check(($back['version'] ?? null) === 8 && str_contains($html, '時計が戻っても'), 'a save half a second old is seen, the wall clock set back: ' . json_encode([$back['version'] ?? null, $back['hashed'] ?? null]));
    // Styles saved (plugins.md §12): read again with them, turned on with its rights again, the site's
    // style.css ending with them as the site writes them; taken out again, style.css as it was.
    [, , $cssBefore] = http($port, 'GET', '/site/style.css', $host);
    $goodJson = (string) file_get_contents($json);
    $withStyles = json_decode($goodJson, true);
    $withStyles['permissions'][] = 'styles';
    $withStyles['styles'] = [['file' => 'card.css']];
    file_put_contents("{$dev}/plugins/hello/card.css", ".wge-heading { color: #b5542b }\n");
    file_put_contents($json, json_encode($withStyles, JSON_UNESCAPED_UNICODE));
    $styled = $saved();
    [, , $cssOn] = http($port, 'GET', '/site/style.css', $host);
    file_put_contents($json, $goodJson);
    $unstyled = $saved();
    [, , $cssOff] = http($port, 'GET', '/site/style.css', $host);
    check(($styled['ok'] ?? null) === true && str_ends_with($cssOn, "/* plugin hello */\n" . Plugins::checkStyles(".wge-heading { color: #b5542b }\n")[0] . "\n") && ($unstyled['ok'] ?? null) === true && $cssBefore !== '' && $cssOff === $cssBefore,
        'styles saved: the site\'s style.css ends with them; taken out: as it was: ' . json_encode([$styled, $unstyled, substr($cssOn, -120)], JSON_UNESCAPED_UNICODE));
    // The review of #206 (information): no page of it in another site's frame, as the site on its own sends them.
    $framed = [];
    foreach (['/dev/', '/dev/status', '/dev/live.js', '/editor/', '/site/index.html', '/api/ping', '/source/theme.json', '/nothing'] as $path) {
        [$code, $head] = http($port, 'GET', $path, $host);
        if (stripos($head, "\r\nX-Frame-Options: DENY") === false || stripos($head, "frame-ancestors 'none'") === false || stripos($head, "\r\nX-Content-Type-Options: nosniff") === false) {
            $framed[] = "{$path} {$code}";
        }
    }
    [, $head] = http($port, 'GET', '/editor/', 'evil.example');
    if (stripos($head, 'X-Frame-Options: DENY') === false) {
        $framed[] = 'refused';
    }
    check($framed === [], 'every answer says it is never put in a frame: ' . implode(', ', $framed));
} finally {
    devStop($server);
}
$log = (string) @file_get_contents("{$dev}/server.log");
check(preg_match('/PHP (?:Warning|Notice|Deprecated|Fatal)|Uncaught/', $log) !== 1, 'the server said no warning nor error: ' . substr($log, 0, 600));
// Within half a second of the last look, its answer is given again (the review of #206, low 1), counted by a
// clock the test sets (WGE_PLUGIN_DEV_CLOCK, for tests only), never by how long the questions take: a look
// slow on CI let the question right after it read the folder again ([6,0,7,7,1]). From the end of the last look.
$clock = "{$dev}/clock";
file_put_contents($clock, '1000');
[$server, $port] = devStart("{$dev}/plugins/hello", "{$dev}/data-clock", "{$dev}/server-clock.log", ['WGE_PLUGIN_DEV_CLOCK' => $clock]);
$host = "127.0.0.1:{$port}";
try {
    $asked = [$status()];
    file_put_contents($wge, str_replace('時計が戻っても', '時計の窓', (string) file_get_contents($wge)));
    // Longer than the half second by every clock but the test's: not counted.
    usleep(600_000);
    $asked[] = $status();
    file_put_contents($clock, '1000.49');
    $asked[] = $status();
    file_put_contents($clock, '1000.5');
    $asked[] = $status();
    // A clock behind the last look (the machine started again): looked again.
    file_put_contents($wge, str_replace('時計の窓', '時計の巻き戻し', (string) file_get_contents($wge)));
    file_put_contents($clock, '1');
    $asked[] = $status();
    [, , $html] = http($port, 'GET', '/site/index.html', $host);
    $seen = array_map(static fn (array $s): array => [$s['version'] ?? null, ($s['hashed'] ?? 0) > 0], $asked);
    check($seen === [[1, true], [1, false], [1, false], [2, true], [3, true]] && str_contains($html, '時計の巻き戻し'),
        'within half a second of the last look by the clock, the last answer; at it, and with the clock behind it, the folder looked at again: ' . json_encode($seen));
} finally {
    devStop($server);
}
// A plugin with a script is read, never turned on by this server: an admin does it on the plugins' screen.
[$server, $port] = devStart("{$dev}/plugins/menu", "{$dev}/data-menu", "{$dev}/server-menu.log");
$host = "127.0.0.1:{$port}";
try {
    $menu = $status();
    [, , $body] = http($port, 'GET', '/api/plugins', $host);
    check($menu['ok'] === true && count($menu['notes']) === 1 && str_contains($menu['notes'][0], 'スクリプト') && (array_column(json_decode($body, true)['plugins'] ?? [], 'state', 'id')['menu'] ?? null) === 'off',
        'a plugin with a script is read and left off: ' . json_encode($menu, JSON_UNESCAPED_UNICODE));
} finally {
    devStop($server);
}
// Started from the command line: what it refuses before it starts anything.
foreach ([[[], 'give the folder'], [["{$dev}/nothing"], 'is not a folder'], [["{$dev}/plugins/hello", '--port=80'], 'unknown argument'], [["{$dev}/plugins/hello", '--listen=example.com'], 'unknown argument'],
    [["{$dev}/plugins/hello", "--data={$dev}/plugins/hello/data"], 'outside the plugin'], [["{$dev}/plugins/hello", '--data=' . "{$dev}/plugins/hello/x/../y"], 'outside the plugin']] as [$args, $said]) {
    [$exit, $out, $err] = toolOf('plugin-dev.php', ...$args);
    check($exit === 2 && $out === '' && str_contains($err, $said) && !is_dir("{$dev}/plugins/hello/data") && !is_dir("{$dev}/plugins/hello/y"), 'plugin-dev refuses ' . json_encode($args) . ": {$err}");
}
mkdir("{$dev}/Bad_Name");
[$exit, , $err] = toolOf('plugin-dev.php', "{$dev}/Bad_Name");
check($exit === 2 && str_contains($err, "folder's name is the plugin's id"), 'plugin-dev refuses a folder not named as an id: ' . $err);
// The review of #206 (low 2): --listen takes this machine's own addresses (127.x) only; another, which any
// machine of the network could reach with whatever Host it writes, only by --listen-unsafe, said loudly.
foreach (['0.0.0.0', '192.0.2.10', '198.51.100.7'] as $address) {
    [$exit, $out, $err] = toolOf('plugin-dev.php', "{$dev}/nothing", "--listen={$address}");
    check($exit === 2 && $out === '' && str_contains($err, '--listen-unsafe'), "--listen={$address} is refused, --listen-unsafe named: {$err}");
}
[$exit, $out, $err] = toolOf('plugin-dev.php', "{$dev}/nothing", '--listen=127.0.0.2');
check($exit === 2 && str_contains($err, 'is not a folder') && !str_contains($err, 'unsafe'), '--listen=127.0.0.2 is taken (this machine): ' . $err);
[$exit, $out, $err] = toolOf('plugin-dev.php', "{$dev}/nothing", '--listen-unsafe=0.0.0.0');
check($exit === 2 && str_contains($err, '警告') && str_contains($err, '0.0.0.0') && str_contains($err, 'is not a folder'), '--listen-unsafe is taken, with a warning first: ' . $err);
removeTree($dev);

// ------------------------------------------------- part 8: the styles kept, under another's write lock (operations.md §8.2)

// A row of plugin_styles that does not read is worked out again and written once another process lets go
// of its write lock: not given up at once for the read of the row left open on the same connection.
if (TestDb::sqliteOnly('plugin styles under another write lock')) {
    $sBase = sys_get_temp_dir() . '/wge-test-plugin-styles-busy-' . bin2hex(random_bytes(4));
    mkdir($sBase . '/plugins/cafe', 0775, true);
    file_put_contents($sBase . '/plugins/cafe/plugin.json', '{"version": 1, "id": "cafe", "name": "喫茶の色", "permissions": ["styles"], "styles": [{"file": "card.css"}]}');
    file_put_contents($sBase . '/plugins/cafe/card.css', ".wge-button { border-radius: 999px }\n");
    $sFile = $sBase . '/wge.sqlite';
    $sDb = new PDO('sqlite:' . $sFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $sDb->exec('PRAGMA busy_timeout = 2000');
    Plugins::open($sDb, $sBase . '/plugins', null, null, false, null, $format, true, true);
    $sDb->exec("UPDATE plugin_styles SET result = 'not json'");
    $held = TestDb::holdLock($sFile, 300);
    $t0 = hrtime(true) / 1e9;
    $sRow = array_column(Plugins::open($sDb, $sBase . '/plugins', null, null, false, null, $format, true, true)->resolve()['list'], null, 'id')['cafe'] ?? [];
    $took = hrtime(true) / 1e9 - $t0;
    $childErr = TestDb::endLock($held);
    $sKept = $sDb->query('SELECT result FROM plugin_styles')->fetchAll(PDO::FETCH_COLUMN);
    check($childErr === '' && ($sRow['state'] ?? null) === 'off' && count($sKept) === 1 && is_array(json_decode((string) $sKept[0], true)) && $took >= 0.15, sprintf('a kept answer that does not read is written again once another\'s write lock is let go (%.2f s): %s', $took, json_encode([$sRow['state'] ?? null, $sKept, $childErr], JSON_UNESCAPED_UNICODE)));
    $sDb = null;
    removeTree($sBase);
}

// ------------------------------------------------- part 9: what the server says of a plugin, in English (admin-english.md §31)

$inEnglish = static function (Closure $do): mixed {
    $before = Words::speak(Words::in('en'));
    try {
        return $do();
    } finally {
        Words::speak($before);
    }
};
$isJapanese = static fn (string $s): bool => preg_match('/[\x{3000}-\x{30ff}\x{4e00}-\x{9fff}\x{ff01}-\x{ff60}]/u', $s) === 1;
// Every plugin.json asked of above, and those the screen does not take: refused at the same place, in
// English for who reads in English. The data types' and the rules' own words are Data's and FormRules'.
$wordsOf = [Words::say('plugins.words.direction'), Words::say('plugins.words.hidden'), Words::say('plugins.words.none'), Words::say('plugins.rules.count', ['max' => Plugins::MAX_RULES])];
$ours = 0;
$wrong = [];
$cases = array_map(static fn (array $c): array => [...$c, false, true], array_values($decoded));
foreach (['scripts' => '[{"file": "a.js", "on": "nav"}]', 'styles' => '[{"file": "a.css"}]', 'adminUi' => '{}', 'rules' => '[]'] as $key => $value) {
    $cases[] = ['x', "{\"version\": 1, \"id\": \"x\", \"{$key}\": {$value}}", true, false];
}
foreach (["{\"name\": \"\xff\"}", '{', '[]', '"x"'] as $text) {
    $cases[] = ['x', $text, false, true];
}
foreach ($cases as [$id, $text, $added, $withRules]) {
    [$manifest, $ja] = Plugins::decode($id, $text, $added, $withRules);
    [$sameManifest, $en] = $inEnglish(static fn (): array => Plugins::decode($id, $text, $added, $withRules));
    if ($manifest !== $sameManifest || ($ja[0] ?? null) !== ($en[0] ?? null)) {
        $wrong[] = [$ja, $en];
    }
    if ($ja === null || (preg_match('/^(types|rules)(\[|$)/', $ja[0]) === 1 && $withRules && !in_array($ja[1], $wordsOf, true))) {
        continue;
    }
    $ours++;
    if ($en === null || $isJapanese($en[1]) || !$isJapanese($ja[1])) {
        $wrong[] = [$ja, $en];
    }
}
check($wrong === [] && $ours > 90, "each refusal of a plugin.json is said in English to who reads in English ({$ours} of them): " . json_encode(array_slice($wrong, 0, 5), JSON_UNESCAPED_UNICODE));

// The folders: files not there, too large, not readable; the names taken; the scripts past what a page loads.
// Their own names in English letters, so that nothing of Japanese may be left.
$enBase = sys_get_temp_dir() . '/wge-test-plugins-english-' . bin2hex(random_bytes(4));
$enPart = '"parts": [{"name": "card", "label": "Card", "file": "card.wge", "slots": [{"name": "title", "label": "Title"}]}]';
$enType = '"types": [{"id": "stall", "label": "Stall", "title": "name", "fields": [{"name": "name", "label": "Name", "type": "text"}]}]';
$enDisplay = '"displays": [{"name": "look", "label": "Look", "type": "stall", "file": "look.wge", "fields": {"name": "name"}}]';
$enCard = "<Section>\n  <Heading level=\"2\" slot=\"title\">Title</Heading>\n</Section>\n";
$enLook = "<Heading level=\"3\" slot=\"name\">a</Heading>\n";
$enPut = static function (string $id, string $rights, string $rest, array $files = []) use ($enBase): void {
    $files += ['plugin.json' => "{\"version\": 1, \"id\": \"{$id}\", \"name\": \"The {$id}\", \"permissions\": [{$rights}], {$rest}}"];
    foreach ($files as $file => $bytes) {
        @mkdir(dirname("{$enBase}/{$id}/{$file}"), 0775, true);
        file_put_contents("{$enBase}/{$id}/{$file}", $bytes);
    }
};
$enPut('Not_A_Name', '', '"x": 1');
$enPut('empty', '', '', ['plugin.json' => str_repeat(' ', 65_537)]);
mkdir($enBase . '/nothing');
$enPut('js-none', '"viewer-script"', '"scripts": [{"file": "a.js", "on": "nav"}]');
$enPut('js-large', '"viewer-script"', '"scripts": [{"file": "a.js", "on": "nav"}]', ['a.js' => str_repeat(' ', 262_145)]);
$enPut('ui-none', '"admin-ui"', '"adminUi": {"label": "Map", "scripts": ["a.mjs"]}');
$enPut('ui-large', '"admin-ui"', '"adminUi": {"label": "Map", "scripts": ["a.mjs"]}', ['a.mjs' => str_repeat(' ', 262_145)]);
$enPut('css-none', '"styles"', '"styles": [{"file": "a.css"}]');
$enPut('css-large', '"styles"', '"styles": [{"file": "a.css"}]', ['a.css' => str_repeat(' ', 65_537)]);
$enPut('css-bad', '"styles"', '"styles": [{"file": "a.css"}]', ['a.css' => 'a{background:url(x)}']);
foreach (range(1, 5) as $i) {
    $enPut("css-total-{$i}", '"styles"', '"styles": [{"file": "a.css"}]', ['a.css' => str_repeat(' ', 65_000)]);
}
$enPut('wge-none', '"parts"', $enPart);
$enPut('wge-large', '"parts"', $enPart, ['card.wge' => str_repeat(' ', 262_145)]);
$enPut('wge-bytes', '"parts"', $enPart, ['card.wge' => "\xff"]);
$enPut('wge-no-slot', '"parts"', $enPart, ['card.wge' => "<Section>\n  <Text>a</Text>\n</Section>\n"]);
$enPut('wge-slots', '"parts"', $enPart, ['card.wge' => "<Section>\n  <Text slot=\"a\">a</Text>\n  <Text slot=\"b\">a</Text>\n</Section>\n"]);
$enWebp = 'RIFF' . pack('V', 999) . 'WEBPVP8 ' . str_repeat("\1", 40);
$enWide = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR" . pack('NN', 30_000, 10) . str_repeat("\3", 40);
$enNamed = static fn (string $bytes, string $ext): string => substr(hash('sha256', $bytes), 0, 16) . ".{$ext}";
$enWith = static fn (array $names): string => str_replace('</Section>', implode('', array_map(static fn (string $n): string => "  <Image src=\"../media/{$n}\" alt=\"\" />\n", $names)) . '</Section>', $enCard);
foreach (['none' => ['0000000000000000.png', null], 'empty' => ['0000000000000000.png', ''], 'webp' => [$enNamed($enWebp, 'webp'), $enWebp], 'kind' => [$enNamed($png, 'jpg'), $png], 'hash' => ['0000000000000000.png', $png], 'wide' => [$enNamed($enWide, 'png'), $enWide]] as $what => [$name, $bytes]) {
    $enPut("media-{$what}", '"parts"', $enPart, ['card.wge' => $enWith([$name])] + ($bytes === null ? [] : ["media/{$name}" => $bytes]));
}
$enMany = [];
for ($i = 0; $i <= Plugins::MAX_MEDIA; $i++) {
    $enMany[$enNamed($png . $i, 'png')] = $png . $i;
}
$enPut('media-many', '"parts"', $enPart, ['card.wge' => $enWith(array_keys($enMany))] + array_combine(array_map(static fn (string $n): string => "media/{$n}", array_keys($enMany)), $enMany));
$enPut('take-a', '"data-types", "parts", "displays"', "{$enType}, {$enPart}, {$enDisplay}", ['card.wge' => $enCard, 'look.wge' => $enLook]);
$enPut('take-types', '"data-types"', $enType);
$enPut('take-parts', '"parts"', $enPart, ['card.wge' => $enCard]);
$enPut('take-shows', '"data-types", "displays"', str_replace('"stall"', '"shop"', "{$enType}, {$enDisplay}"), ['look.wge' => $enLook]);
$enPut('a-first', '"data-types"', $enType);
$enScripts = implode(', ', array_map(static fn (int $i): string => "{\"file\": \"s{$i}.js\", \"on\": \"nav\"}", range(1, 4)));
foreach (['run-1', 'run-2', 'run-3'] as $id) {
    $enPut($id, '"viewer-script"', "\"scripts\": [{$enScripts}]", array_fill_keys(['s1.js', 's2.js', 's3.js', 's4.js'], '//'));
}
$enBoth = static fn (Closure $said): array => [$said(), $inEnglish($said)];
$enSay = static function (array $pair, string $what, ?string $starts = null) use ($isJapanese): void {
    [$ja, $en] = $pair;
    check(is_string($ja) && is_string($en) && $isJapanese($ja) && !$isJapanese($en) && ($starts === null || str_starts_with($en, $starts)), "{$what} is said in English: " . json_encode($pair, JSON_UNESCAPED_UNICODE));
};
$enDb = new PDO('sqlite::memory:');
$enOpen = static fn (?array $types = null, bool $whole = true): Plugins => Plugins::open($enDb, $enBase, $types, null, false, null, $whole ? $format : null, $whole, $whole);
$enRows = static fn (?array $types = null, bool $whole = true): array => array_column($enOpen($types, $whole)->resolve()['list'], null, 'id');
[$jaRows, $enSaid] = $enBoth($enRows);
foreach (['Not_A_Name', 'empty', 'nothing', 'js-none', 'js-large', 'ui-none', 'ui-large', 'css-none', 'css-large', 'css-bad', 'css-total-5', 'wge-none', 'wge-large', 'wge-bytes', 'wge-no-slot', 'wge-slots', 'media-none', 'media-empty', 'media-webp', 'media-kind', 'media-hash', 'media-wide', 'media-many'] as $id) {
    check(($enSaid[$id]['state'] ?? null) === 'broken' && $enSaid[$id]['problem']['key'] === ($jaRows[$id]['problem']['key'] ?? null), "{$id} is broken in both languages, at the same place");
    $enSay([$jaRows[$id]['problem']['message'] ?? null, $enSaid[$id]['problem']['message'] ?? null], "what is wrong with {$id}");
}
[$jaRows, $enSaid] = $enBoth(static fn (): array => $enRows(null, false));
foreach (['take-parts', 'take-shows', 'css-none'] as $id) {
    $enSay([$jaRows[$id]['problem']['message'] ?? null, $enSaid[$id]['problem']['message'] ?? null], "{$id} not read behind a front");
}
// The names taken: refused when turned on, listed when the site's own has the name.
check($enOpen()->enable('take-a', ['data-types', 'parts', 'displays'], 1) === null, 'take-a is on');
foreach (['take-types' => [['data-types'], 'The data type “stall” has the same name as a data type of the plugin “The take-a”'], 'take-parts' => [['parts'], 'The shared part “card” has the same name as a shared part of the plugin “The take-a”'],
    'take-shows' => [['data-types', 'displays'], 'The display “look” has the same name as a display of the plugin “The take-a”'], 'a-first' => [['data-types'], 'If you enable it, the plugin “The take-a”, which was enabled first, will stop (']] as $id => [$rights, $starts]) {
    $enSay($enBoth(static fn (): ?string => $enOpen()->enable($id, $rights, 2)[1]['problem']['message'] ?? null), "why {$id} is not turned on", $starts);
}
$enSite = ['version' => 1, 'types' => [['id' => 'stall', 'label' => 'Stall', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => 'Name', 'type' => 'text']]]]];
$enSay($enBoth(static fn (): ?string => $enRows($enSite)['take-a']['problem']['message'] ?? null), 'a type of types.json taken', 'The data type “stall” has the same name as a data type in types.json');
$enOpen()->disable('take-a');
// The scripts past a page's: one turned on, one grown, one come back, one never counted.
check($enOpen()->enable('run-1', ['viewer-script'], 1) === null && $enOpen()->enable('run-2', ['viewer-script'], 2) === null, 'eight scripts are on');
$enSay($enBoth(static fn (): ?string => $enOpen()->enable('run-3', ['viewer-script'], 3)[1]['problem']['message'] ?? null), 'scripts past a page\'s', 'If you enable it, the enabled plugins will have 12 scripts in total');
foreach ([2 => 'The number of scripts in this plugin went from 2 to 4', 0 => 'With this plugin, ', -1 => 'The enabled plugins would have 12 scripts'] as $was => $starts) {
    $enDb->exec("DELETE FROM plugin_state WHERE id = 'run-3'");
    $enDb->prepare('INSERT INTO plugin_state (id, permissions, approved_at, scripts) VALUES (?, ?, 3, ?)')->execute(['run-3', '["viewer-script"]', $was < 0 ? null : $was]);
    $enSay($enBoth(static fn (): ?string => $enRows()['run-3']['problem']['message'] ?? null), "a plugin waiting for its scripts ({$was} before)", $starts);
}
$enDb = null;
removeTree($enBase);

foreach ($failures as $f) {
    echo "FAIL: {$f}\n";
}
echo $passed . ' passed, ' . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
