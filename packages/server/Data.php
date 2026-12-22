<?php
// The site's data types (2026-11-30): lists of things of one shape, such as exhibitors or
// sponsors, each thing kept and published one by one like a page. The types are declared by the
// site's operator in WGE_DATA/types.json; a thing's content is a small JSON object of its fields.
// The rules a thing is checked by are the same in packages/editor/data-core.mjs, and both run the
// shared cases in fixtures/data.json. Lists are written here into the pages that hold a
// Collection, with fixed classes and every value escaped. Spec: docs/design/data.md.

declare(strict_types=1);

namespace WebGenEngine\Server;

require_once __DIR__ . '/Words.php';

final class DataError extends \RuntimeException
{
    public function __construct(public readonly string $key, string $message)
    {
        parent::__construct($key . ': ' . $message);
    }
}

final class Data
{
    /** Ids starting so are things of a type, once types are declared (data.md §3). */
    public const PREFIX = 'data-';
    /** A type's id, and a field's name (a plugin's display names them too: Plugins, display-templates.md §2.1). */
    public const TYPE_ID = '/^[a-z][a-z0-9]{0,15}$/D';
    /** A plugin's id, as Plugins::ID (its folder's name), for a ref to its type (data.md §9.15). */
    private const PLUGIN_ID = '/^[a-z][a-z0-9-]{0,31}$/D';
    public const FIELD_NAME = '/^[a-z][a-z0-9_]{0,31}$/D';
    /** A thing's own name: its anchor on the page. No "--", which the groups' anchors use. */
    private const KEY = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    private const MAX_ID = 64;
    /** A picture the editor sent (Api::saveMedia), as written in a page one folder down. */
    private const MEDIA = '#^\.\./media/[0-9a-f]{16}\.(?:jpg|png|gif|webp)$#D';
    private const TYPES = ['text', 'longtext', 'choice', 'image', 'url', 'int', 'ref'];
    /** The types a declaration may have at most (a version of more is listed with no summary: SiteFiles::typesHistory). */
    public const MAX_TYPES = 20;
    private const MAX_FIELDS = 30;
    private const MAX_VALUES = 50;
    private const MAX_LABEL = 40;
    private const MAX_HINT = 200;
    private const MAX_URL = 2000;
    private const INT_MAX = 1_000_000_000;
    /**
     * The longest side an image field may ask its pictures to be made at most before they are sent
     * (data.md §9.14). Only the editor makes them so (media-core.mjs); the server does not check it.
     */
    private const MIN_SIDE = 160;
    private const MAX_SIDE = 4000;
    /**
     * Where on a card each field may go, and the kinds of field each place takes (data.md §4.1, §9.4):
     * the button at its foot goes where an address says, named by the title and the field's label (§9.13).
     */
    private const CARD = [
        'image' => ['image'],
        'badge' => ['choice', 'text'],
        'sub' => ['text', 'choice'],
        'meta' => ['text', 'longtext', 'choice', 'int', 'url', 'ref'],
        'text' => ['longtext', 'text'],
        'button' => ['url'],
    ];
    /** What a link made from an address field gets when its list opens them in a new tab (data.md §9.13). */
    private const NEW_TAB = ' target="_blank" rel="noopener"';
    /** The kinds of field a table may have as its columns, and at most how many (data.md §9.1). */
    private const TABLE = ['text', 'longtext', 'choice', 'int', 'url', 'ref'];
    private const MAX_COLUMNS = 8;
    /** The kinds of field that may be shown as a link to the thing a ref points to (data.md §9.1). */
    private const LINKED = ['text', 'choice'];
    public const EMPTY_GROUP = '未分類';
    /** The kinds of field whose values may be translated, a thing's "tr" (i18n.md §6). */
    private const TRANSLATED = ['text', 'longtext'];
    /** The words the server writes in a list, by the page's language (i18n.md §7). */
    private const WORDS = [
        'ja' => ['empty' => '準備中です。', 'none' => self::EMPTY_GROUP, 'groups' => '%sの%s', 'count' => '%s（%d）'],
        'en' => ['empty' => 'Coming soon.', 'none' => 'Others', 'groups' => '%s: %s', 'count' => '%s (%d)'],
    ];

    /**
     * @param array<string, array<string, mixed>> $types by id, in the declared order
     * @param array<string, string> $owners the plugin each plugin's type is of (types.json's are not in it)
     */
    private function __construct(private readonly array $types, private readonly array $owners = [])
    {
    }

    /**
     * Reads the declaration (the decoded types.json). Anything not as data.md §2 says is a
     * DataError naming where: unknown names too, so a mistyped one is never silently left out.
     *
     * $owners: when the declaration is types.json's types with the plugins' that are on (Plugins::
     * resolve), the plugin of each plugin's type, by its id. A ref points to another type of its own
     * declaration (types.json's to types.json's, a plugin's to its own plugin's); a ref of types.json
     * that names a plugin ("plugin", data.md §9.15) points to that plugin's type: never checked to be
     * there, since a plugin may be off or gone, and the site is served all the same (the ref then
     * points to nothing). $ofPlugin: a plugin's own declaration, read alone (its refs name no plugin).
     *
     * @param array<string, string> $owners
     */
    public static function fromDeclaration(mixed $decl, array $owners = [], bool $ofPlugin = false): self
    {
        if (!self::isMap($decl)) {
            throw new DataError('types.json', Words::say('data.root'));
        }
        self::onlyKeys($decl, ['version', 'types'], '');
        if (($decl['version'] ?? null) !== 1) {
            throw new DataError('version', Words::say('data.version'));
        }
        $list = $decl['types'] ?? null;
        if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > self::MAX_TYPES) {
            throw new DataError('types', Words::say('data.types', ['max' => self::MAX_TYPES]));
        }
        $types = [];
        // The types each ref points to, checked once every type is read (one may point to a later one).
        $refs = [];
        foreach ($list as $i => $type) {
            $at = "types[{$i}]";
            if (!self::isMap($type)) {
                throw new DataError($at, Words::say('data.object'));
            }
            self::onlyKeys($type, ['id', 'label', 'title', 'fields', 'sort', 'card', 'page', 'links', 'table', 'logo', 'i18n'], $at);
            $id = $type['id'] ?? null;
            if (!is_string($id) || preg_match(self::TYPE_ID, $id) !== 1) {
                throw new DataError("{$at}.id", Words::say('data.type-id'));
            }
            if (isset($types[$id])) {
                throw new DataError("{$at}.id", Words::say('data.twice', ['name' => $id]));
            }
            self::checkLabel($type['label'] ?? null, "{$at}.label", self::MAX_LABEL);
            // A plugin's type (read alone, or with types.json's by Plugins::resolve): its refs name no plugin.
            $fields = self::checkFields($type['fields'] ?? null, "{$at}.fields", $ofPlugin || isset($owners[$id]));
            $title = $type['title'] ?? null;
            if (!is_string($title) || ($fields[$title]['type'] ?? null) !== 'text') {
                throw new DataError("{$at}.title", Words::say('data.title'));
            }
            $sort = $type['sort'] ?? [];
            if (!is_array($sort) || !array_is_list($sort) || count($sort) > 5) {
                throw new DataError("{$at}.sort", Words::say('data.sort'));
            }
            foreach ($sort as $j => $name) {
                if (!is_string($name) || !in_array($fields[$name]['type'] ?? null, ['choice', 'int', 'text'], true)) {
                    throw new DataError("{$at}.sort[{$j}]", Words::say('data.sort-kind'));
                }
            }
            $card = $type['card'] ?? [];
            if (!self::isMap($card) && $card !== []) {
                throw new DataError("{$at}.card", Words::say('data.object'));
            }
            self::onlyKeys($card, array_keys(self::CARD), "{$at}.card");
            foreach ($card as $place => $names) {
                $many = $place === 'meta';
                if ($many && (!is_array($names) || !array_is_list($names) || count($names) > 10)) {
                    throw new DataError("{$at}.card.meta", Words::say('data.card-meta'));
                }
                foreach ($many ? $names : [$names] as $name) {
                    if (!is_string($name) || !in_array($fields[$name]['type'] ?? null, self::CARD[$place], true)) {
                        throw new DataError("{$at}.card.{$place}", Words::say('data.of-kind', ['kinds' => self::listed(self::CARD[$place])]));
                    }
                }
            }
            // Where its things are listed: the other end of a link to one of them (data.md §9.1).
            $page = $type['page'] ?? null;
            if (array_key_exists('page', $type) && !Site::validPath($page)) {
                throw new DataError("{$at}.page", Words::say('data.page'));
            }
            $links = $type['links'] ?? [];
            if (!self::isMap($links)) {
                throw new DataError("{$at}.links", Words::say('data.object'));
            }
            foreach ($links as $shown => $via) {
                $shown = (string) $shown;
                if (!in_array($fields[$shown]['type'] ?? null, self::LINKED, true)) {
                    throw new DataError("{$at}.links.{$shown}", Words::say('data.link-shown'));
                }
                if (!is_string($via) || ($fields[$via]['type'] ?? null) !== 'ref') {
                    throw new DataError("{$at}.links.{$shown}", Words::say('data.link-ref'));
                }
            }
            $table = $type['table'] ?? [];
            if (!is_array($table) || !array_is_list($table) || (array_key_exists('table', $type) && ($table === [] || count($table) > self::MAX_COLUMNS))) {
                throw new DataError("{$at}.table", Words::say('data.table', ['max' => self::MAX_COLUMNS]));
            }
            foreach ($table as $j => $name) {
                if (!is_string($name) || !in_array($fields[$name]['type'] ?? null, self::TABLE, true)) {
                    throw new DataError("{$at}.table[{$j}]", Words::say('data.of-kind', ['kinds' => self::listed(self::TABLE)]));
                }
                if (array_search($name, $table, true) !== $j) {
                    throw new DataError("{$at}.table[{$j}]", Words::say('data.twice', ['name' => $name]));
                }
            }
            // Its picture and where it goes, when it is shown as a logo (data.md §9.5); named by its title.
            $logo = $type['logo'] ?? null;
            if (array_key_exists('logo', $type)) {
                if (!self::isMap($logo)) {
                    throw new DataError("{$at}.logo", Words::say('data.object'));
                }
                self::onlyKeys($logo, ['image', 'url'], "{$at}.logo");
                if (!is_string($logo['image'] ?? null) || ($fields[$logo['image']]['type'] ?? null) !== 'image') {
                    throw new DataError("{$at}.logo.image", Words::say('data.logo-image'));
                }
                if (array_key_exists('url', $logo) && (!is_string($logo['url']) || ($fields[$logo['url']]['type'] ?? null) !== 'url')) {
                    throw new DataError("{$at}.logo.url", Words::say('data.logo-url'));
                }
            }
            foreach (array_values($fields) as $j => $field) {
                if ($field['type'] === 'ref') {
                    $refs[] = ["{$at}.fields[{$j}].to", $field['to'], $id, $field['plugin'] ?? null];
                }
            }
            $i18n = self::checkI18n($type, $fields, $at);
            $types[$id] = ['id' => $id, 'label' => $type['label'], 'title' => $title, 'fields' => $fields, 'sort' => $sort, 'card' => $card, 'page' => $page, 'links' => $links, 'table' => $table, 'logo' => $logo, 'i18n' => $i18n];
        }
        // A ref points to another type of this same declaration only (types.json's to its own, a
        // plugin's to its own: each is read alone first), never to its own type (data.md §9.1). One of
        // types.json naming a plugin points to that plugin's type, which may not be there (§9.15); never
        // to a type of types.json's own (then it names no plugin).
        foreach ($refs as [$where, $to, $from, $plugin]) {
            if ($plugin !== null) {
                if (isset($types[$to]) && !isset($owners[$to])) {
                    throw new DataError(substr($where, 0, -3) . '.plugin', Words::say('data.ref-plugin', ['type' => $to]));
                }
                continue;
            }
            if (!isset($types[$to]) || $to === $from || ($owners[$to] ?? null) !== ($owners[$from] ?? null)) {
                throw new DataError($where, Words::say('data.ref-other'));
            }
        }
        return new self($types, array_intersect_key($owners, $types));
    }

    /**
     * The type a ref points to as the site has it now (data.md §9.1, §9.15): one of its own
     * declaration; for a ref of types.json naming a plugin, that plugin's type when the plugin is on
     * and has it (another's of the same id never). Null: none (the ref is then shown as nothing).
     *
     * @return array<string, mixed>|null
     */
    private function refType(array $field): ?array
    {
        $to = $field['to'];
        if (isset($field['plugin']) && ($this->owners[$to] ?? null) !== $field['plugin']) {
            return null;
        }
        return $this->types[$to] ?? null;
    }

    /** @return array<string, array<string, mixed>> fields by name, in the declared order ($ofPlugin: a plugin's types, whose refs say no plugin) */
    private static function checkFields(mixed $list, string $at, bool $ofPlugin = false): array
    {
        if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > self::MAX_FIELDS) {
            throw new DataError($at, Words::say('data.fields', ['max' => self::MAX_FIELDS]));
        }
        $fields = [];
        foreach ($list as $i => $f) {
            $here = "{$at}[{$i}]";
            if (!self::isMap($f)) {
                throw new DataError($here, Words::say('data.object'));
            }
            self::onlyKeys($f, ['name', 'label', 'type', 'required', 'hint', 'max', 'maxSide', 'values', 'to', 'plugin', 'notes', 'translate'], $here);
            $name = $f['name'] ?? null;
            if (!is_string($name) || preg_match(self::FIELD_NAME, $name) !== 1) {
                throw new DataError("{$here}.name", Words::say('data.field-name'));
            }
            if (isset($fields[$name])) {
                throw new DataError("{$here}.name", Words::say('data.twice', ['name' => $name]));
            }
            self::checkLabel($f['label'] ?? null, "{$here}.label", self::MAX_LABEL);
            $type = $f['type'] ?? null;
            if (!is_string($type) || !in_array($type, self::TYPES, true)) {
                throw new DataError("{$here}.type", Words::say('data.one-of', ['values' => self::listed(self::TYPES)]));
            }
            if (array_key_exists('required', $f) && !is_bool($f['required'])) {
                throw new DataError("{$here}.required", Words::say('data.bool'));
            }
            if (array_key_exists('hint', $f)) {
                self::checkLabel($f['hint'], "{$here}.hint", self::MAX_HINT);
            }
            $limit = ['text' => 500, 'longtext' => 5000][$type] ?? null;
            if (array_key_exists('max', $f) && ($limit === null || !is_int($f['max']) || $f['max'] < 1 || $f['max'] > $limit)) {
                throw new DataError("{$here}.max", $limit === null ? Words::say('data.no-max') : Words::say('data.range', ['min' => 1, 'max' => $limit]));
            }
            if (array_key_exists('maxSide', $f) && ($type !== 'image' || !is_int($f['maxSide']) || $f['maxSide'] < self::MIN_SIDE || $f['maxSide'] > self::MAX_SIDE)) {
                throw new DataError("{$here}.maxSide", $type !== 'image' ? Words::say('data.only-image') : Words::say('data.range', ['min' => self::MIN_SIDE, 'max' => self::MAX_SIDE]));
            }
            if (array_key_exists('values', $f) !== ($type === 'choice')) {
                throw new DataError("{$here}.values", $type === 'choice' ? Words::say('data.values-needed') : Words::say('data.only-choice'));
            }
            $values = $f['values'] ?? [];
            if ($type === 'choice') {
                if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > self::MAX_VALUES) {
                    throw new DataError("{$here}.values", Words::say('data.values', ['max' => self::MAX_VALUES]));
                }
                foreach ($values as $j => $v) {
                    self::checkLabel($v, "{$here}.values[{$j}]", self::MAX_LABEL);
                }
                if (count(array_unique($values)) !== count($values)) {
                    throw new DataError("{$here}.values", Words::say('data.values-twice'));
                }
            }
            // A note under the heading of a value's group, in a list grouped by it (data.md §9.11).
            $notes = [];
            if (array_key_exists('notes', $f)) {
                if ($type !== 'choice') {
                    throw new DataError("{$here}.notes", Words::say('data.only-choice'));
                }
                if (!self::isMap($f['notes'])) {
                    throw new DataError("{$here}.notes", Words::say('data.notes'));
                }
                foreach ($f['notes'] as $value => $note) {
                    $value = (string) $value;
                    if (!in_array($value, $values, true)) {
                        throw new DataError("{$here}.notes", Words::say('data.no-value-named', ['value' => $value]));
                    }
                    self::checkLabel($note, "{$here}.notes.{$value}", self::MAX_HINT);
                    $notes[$value] = $note;
                }
            }
            // The type a ref points to; that it is one of the declaration is checked once all are read.
            if (array_key_exists('to', $f) !== ($type === 'ref')) {
                throw new DataError("{$here}.to", $type === 'ref' ? Words::say('data.to-needed') : Words::say('data.only-ref'));
            }
            if ($type === 'ref' && (!is_string($f['to']) || preg_match(self::TYPE_ID, $f['to']) !== 1)) {
                throw new DataError("{$here}.to", Words::say('data.to-id'));
            }
            // A ref of types.json to a plugin's type (data.md §9.15): the plugin named, whose type it is.
            // A plugin's own types point to its own only (its declaration is another site's words).
            if (array_key_exists('plugin', $f)) {
                if ($type !== 'ref') {
                    throw new DataError("{$here}.plugin", Words::say('data.only-ref'));
                }
                if ($ofPlugin) {
                    throw new DataError("{$here}.plugin", Words::say('data.plugin-refs'));
                }
                if (!is_string($f['plugin']) || preg_match(self::PLUGIN_ID, $f['plugin']) !== 1) {
                    throw new DataError("{$here}.plugin", Words::say('data.plugin-id'));
                }
            }
            $field = ['name' => $name, 'label' => $f['label'], 'type' => $type, 'required' => $f['required'] ?? false];
            if ($type === 'text' || $type === 'longtext') {
                $field['max'] = $f['max'] ?? ($type === 'text' ? 200 : 2000);
            }
            // Given to the editor only where it is written: without it, the editor's 1600.
            if (isset($f['maxSide'])) {
                $field['maxSide'] = $f['maxSide'];
            }
            if ($type === 'choice') {
                $field['values'] = $values;
            }
            if ($notes !== []) {
                $field['notes'] = $notes;
            }
            if ($type === 'ref') {
                $field['to'] = $f['to'];
                if (isset($f['plugin'])) {
                    $field['plugin'] = $f['plugin'];
                }
            }
            if (isset($f['hint'])) {
                $field['hint'] = $f['hint'];
            }
            // Its value may have a translation in a thing's "tr" (i18n.md §6); said only when it may.
            if (array_key_exists('translate', $f) && (!is_bool($f['translate']) || !in_array($type, self::TRANSLATED, true))) {
                throw new DataError("{$here}.translate", in_array($type, self::TRANSLATED, true) ? Words::say('data.bool') : Words::say('data.only-text'));
            }
            if (($f['translate'] ?? false) === true) {
                $field['translate'] = true;
            }
            $fields[$name] = $field;
        }
        return $fields;
    }

    /**
     * A type's words in other languages (i18n.md §6): by language, its label, and for each field
     * its label and, for a choice, its values and their notes (data.md §9.11). Each is optional;
     * what is not said stays as declared.
     *
     * @param array<string, array<string, mixed>> $fields
     * @return array<string, array{label?: string, fields: array<string, array{label?: string, values: array<string, string>, notes: array<string, string>}>}>
     */
    private static function checkI18n(array $type, array $fields, string $at): array
    {
        if (!array_key_exists('i18n', $type)) {
            return [];
        }
        if (!self::isMap($type['i18n'])) {
            throw new DataError("{$at}.i18n", Words::say('data.i18n'));
        }
        $i18n = [];
        foreach ($type['i18n'] as $lang => $words) {
            $lang = (string) $lang;
            $here = "{$at}.i18n.{$lang}";
            if (!array_key_exists($lang, Site::LANG_NAMES)) {
                throw new DataError($here, Words::say('data.one-of', ['values' => self::listed(array_keys(Site::LANG_NAMES))]));
            }
            if (!self::isMap($words)) {
                throw new DataError($here, Words::say('data.object'));
            }
            self::onlyKeys($words, ['label', 'fields'], $here);
            $out = ['fields' => []];
            if (array_key_exists('label', $words)) {
                self::checkLabel($words['label'], "{$here}.label", self::MAX_LABEL);
                $out['label'] = $words['label'];
            }
            $fieldWords = $words['fields'] ?? [];
            if (!self::isMap($fieldWords)) {
                throw new DataError("{$here}.fields", Words::say('data.i18n-fields'));
            }
            foreach ($fieldWords as $name => $w) {
                $name = (string) $name;
                $where = "{$here}.fields.{$name}";
                if (!isset($fields[$name])) {
                    throw new DataError($where, Words::say('data.no-field'));
                }
                if (!self::isMap($w)) {
                    throw new DataError($where, Words::say('data.object'));
                }
                self::onlyKeys($w, ['label', 'values', 'notes'], $where);
                $field = ['values' => [], 'notes' => []];
                if (array_key_exists('label', $w)) {
                    self::checkLabel($w['label'], "{$where}.label", self::MAX_LABEL);
                    $field['label'] = $w['label'];
                }
                if (array_key_exists('values', $w)) {
                    if ($fields[$name]['type'] !== 'choice') {
                        throw new DataError("{$where}.values", Words::say('data.only-choice'));
                    }
                    if (!self::isMap($w['values'])) {
                        throw new DataError("{$where}.values", Words::say('data.i18n-values'));
                    }
                    foreach ($w['values'] as $value => $word) {
                        $value = (string) $value;
                        if (!in_array($value, $fields[$name]['values'], true)) {
                            throw new DataError("{$where}.values.{$value}", Words::say('data.no-value'));
                        }
                        self::checkLabel($word, "{$where}.values.{$value}", self::MAX_LABEL);
                        $field['values'][$value] = $word;
                    }
                }
                // A value's note under its group's heading (data.md §9.11), as the declared notes.
                if (array_key_exists('notes', $w)) {
                    if ($fields[$name]['type'] !== 'choice') {
                        throw new DataError("{$where}.notes", Words::say('data.only-choice'));
                    }
                    if (!self::isMap($w['notes'])) {
                        throw new DataError("{$where}.notes", Words::say('data.notes'));
                    }
                    foreach ($w['notes'] as $value => $note) {
                        $value = (string) $value;
                        if (!in_array($value, $fields[$name]['values'], true)) {
                            throw new DataError("{$where}.notes.{$value}", Words::say('data.no-value'));
                        }
                        self::checkLabel($note, "{$where}.notes.{$value}", self::MAX_HINT);
                        $field['notes'][$value] = $note;
                    }
                }
                $out['fields'][$name] = $field;
            }
            $i18n[$lang] = $out;
        }
        return $i18n;
    }

    private static function checkLabel(mixed $label, string $at, int $max): void
    {
        if (!is_string($label) || trim($label) === '' || !mb_check_encoding($label, 'UTF-8') || mb_strlen($label) > $max || preg_match('/[\x00-\x1f\x7f]/', $label) === 1) {
            throw new DataError($at, Words::say('data.one-line', ['max' => $max]));
        }
    }

    /** @param list<string> $names */
    private static function listed(array $names): string
    {
        return implode(Words::say('data.one-of.separator'), $names);
    }

    // A JSON object (decoded as an array): an empty one decodes as [] and passes too.
    private static function isMap(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    private static function onlyKeys(array $map, array $known, string $at): void
    {
        foreach (array_keys($map) as $k) {
            if (!in_array((string) $k, $known, true)) {
                throw new DataError($at === '' ? (string) $k : "{$at}.{$k}", Words::say('data.unknown'));
            }
        }
    }

    // ------------------------------------------------------------ the types

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    /** @return array<string, mixed>|null */
    public function type(string $type): ?array
    {
        return $this->types[$type] ?? null;
    }

    /** @return list<string> */
    public function typeIds(): array
    {
        return array_keys($this->types);
    }

    /**
     * The declaration for the editor (GET /api/ping): what its forms need, without the card, the
     * order and a choice's notes, which only publishing uses. A ref of types.json to a plugin's type
     * that the site does not have now (the plugin off or gone) says so ("absent", data.md §9.15): the
     * editor then offers no thing of another type of that id.
     *
     * @return list<array<string, mixed>>
     */
    public function forEditor(): array
    {
        $fields = fn (array $t): array => array_values(array_map(fn (array $f): array => array_diff_key($f, ['notes' => true]) + (isset($f['plugin']) && $this->refType($f) === null ? ['absent' => true] : []), $t['fields']));
        return array_values(array_map(static fn (array $t): array => ['id' => $t['id'], 'label' => $t['label'], 'title' => $t['title'], 'fields' => $fields($t)], $this->types));
    }

    /** Whether $pageId is in the ids kept for things (declared types or not). */
    public static function reserved(string $pageId): bool
    {
        return str_starts_with($pageId, self::PREFIX);
    }

    /** @return array{0: string, 1: string}|null [type, key] for a thing of a declared type */
    public function entryOf(string $pageId): ?array
    {
        if (!self::reserved($pageId) || strlen($pageId) > self::MAX_ID) {
            return null;
        }
        $rest = substr($pageId, strlen(self::PREFIX));
        $dash = strpos($rest, '-');
        if ($dash === false) {
            return null;
        }
        $type = substr($rest, 0, $dash);
        $key = substr($rest, $dash + 1);
        return isset($this->types[$type]) && preg_match(self::KEY, $key) === 1 ? [$type, $key] : null;
    }

    // ------------------------------------------------------------ one thing (data.md §3)

    /**
     * Checks a thing's content against its type: null when it may be saved, else the problem as
     * {code, field?}. The same rules as data-core.mjs's checkEntry (fixtures/data.json).
     *
     * $langs are the languages a translation may be in (the site's but its main one, i18n.md §6).
     * Without them a thing has no "tr", as before languages.
     *
     * @param list<string> $langs
     * @return array{code: string, field?: string}|null
     */
    public static function checkEntry(array $type, mixed $source, array $langs = []): ?array
    {
        $doc = self::parse($source);
        if ($doc === null || ($doc['tr'] !== null && $langs === [])) {
            return ['code' => 'E_DATA_JSON'];
        }
        $values = $doc['fields'];
        // Names it should not have first, the first by code point (as data-core.mjs).
        $unknown = array_values(array_filter(array_map('strval', array_keys($values)), static fn (string $k): bool => !isset($type['fields'][$k])));
        if ($unknown !== []) {
            sort($unknown, SORT_STRING);
            return ['code' => 'E_DATA_FIELD', 'field' => $unknown[0]];
        }
        foreach ($type['fields'] as $name => $field) {
            if (array_key_exists($name, $values) && !self::validValue($field, $values[$name])) {
                return ['code' => 'E_DATA_VALUE', 'field' => $name];
            }
        }
        // The translations (i18n.md §6), named tr.<lang>.<field>: a language the site has but its
        // main one, then fields that are translated, then their values; each in code point order.
        $tr = $doc['tr'] ?? [];
        $codes = self::sortedKeys($tr);
        foreach ($codes as $lang) {
            if (!in_array($lang, $langs, true)) {
                return ['code' => 'E_DATA_VALUE', 'field' => "tr.{$lang}"];
            }
        }
        foreach ($codes as $lang) {
            foreach (self::sortedKeys($tr[$lang]) as $name) {
                if (($type['fields'][$name]['translate'] ?? false) !== true) {
                    return ['code' => 'E_DATA_VALUE', 'field' => "tr.{$lang}.{$name}"];
                }
            }
            foreach ($type['fields'] as $name => $field) {
                if (array_key_exists($name, $tr[$lang]) && !self::validValue($field, $tr[$lang][$name])) {
                    return ['code' => 'E_DATA_VALUE', 'field' => "tr.{$lang}.{$name}"];
                }
            }
        }
        return null;
    }

    /** @return list<string> an object's names, in code point order (PHP's byte order of UTF-8) */
    private static function sortedKeys(array $map): array
    {
        $keys = array_map('strval', array_keys($map));
        sort($keys, SORT_STRING);
        return $keys;
    }

    /** The fields of a thing's content, or null when it is not {"v": 1, "fields": {…}[, "tr": {…}]}. */
    private static function decode(mixed $source): ?array
    {
        return self::parse($source)['fields'] ?? null;
    }

    /**
     * A thing's content read: its fields, and its translations ("tr", i18n.md §6: by language, an
     * object of fields) or null when it has none; null for content not of that shape. Decoded as
     * objects so that [] (a list) is told from {} (an object); numbers that are whole (1, 1.0) are
     * ints, as JSON.parse reads them in data-core.mjs.
     *
     * @return array{fields: array<string, mixed>, tr: array<string, array<string, mixed>>|null}|null
     */
    private static function parse(mixed $source): ?array
    {
        if (!is_string($source)) {
            return null;
        }
        try {
            $doc = json_decode($source, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!$doc instanceof \stdClass) {
            return null;
        }
        $top = get_object_vars($doc);
        foreach (array_keys($top) as $k) {
            if (!in_array((string) $k, ['v', 'fields', 'tr'], true)) {
                return null;
            }
        }
        if (!array_key_exists('v', $top) || self::wholeNumber($top['v']) !== 1 || !($top['fields'] ?? null) instanceof \stdClass) {
            return null;
        }
        $tr = null;
        if (array_key_exists('tr', $top)) {
            if (!$top['tr'] instanceof \stdClass) {
                return null;
            }
            $tr = [];
            foreach (get_object_vars($top['tr']) as $lang => $fields) {
                if (!$fields instanceof \stdClass) {
                    return null;
                }
                $tr[(string) $lang] = self::objectVars($fields);
            }
        }
        return ['fields' => self::objectVars($top['fields']), 'tr' => $tr];
    }

    /** @return array<string, mixed> an object's names and values, the names as strings */
    private static function objectVars(\stdClass $o): array
    {
        $values = [];
        foreach (get_object_vars($o) as $k => $v) {
            $values[(string) $k] = $v;
        }
        return $values;
    }

    private static function wholeNumber(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= 2 ** 53) {
            return (int) $v;
        }
        return null;
    }

    // "" is empty for every kind; anything else must be the field's kind of value.
    private static function validValue(array $field, mixed $value): bool
    {
        if ($value === '') {
            return true;
        }
        if ($field['type'] === 'int') {
            $n = self::wholeNumber($value);
            return $n !== null && $n >= -self::INT_MAX && $n <= self::INT_MAX;
        }
        if (!is_string($value)) {
            return false;
        }
        switch ($field['type']) {
            case 'text':
                return preg_match('/[\x00-\x1f\x7f]/', $value) !== 1 && mb_strlen($value) <= $field['max'];
            case 'longtext':
                return preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $value) !== 1 && mb_strlen($value) <= $field['max'];
            case 'choice':
                return in_array($value, $field['values'], true);
            case 'image':
                return preg_match(self::MEDIA, $value) === 1;
            case 'url':
                // Spaces as bytes (no \s: JS's would match more than PCRE's), as data-core.mjs.
                return mb_strlen($value) <= self::MAX_URL && preg_match('#^(?:https?://[^ "<>\\\\\x00-\x1f\x7f]+|/(?!/)[^ "<>\\\\\x00-\x1f\x7f]*)$#D', $value) === 1;
            case 'ref':
                // The name of a thing the type it points to could have (data.md §9.1): the length
                // first, so a long value never reaches the pattern. Whether it is there is not asked.
                return self::isKeyOf($field['to'], $value);
        }
        return false;
    }

    /** Whether $key may name a thing of $type: data-<type>-<key> in MAX_ID, the key in KEY's form. */
    private static function isKeyOf(string $type, string $key): bool
    {
        return strlen($key) <= self::MAX_ID - strlen(self::PREFIX) - strlen($type) - 1 && preg_match(self::KEY, $key) === 1;
    }

    /**
     * The names of the values a thing's content has that its type does not declare (a type changed since
     * it was saved, site-settings.md §6.2.2): of its fields and its translations, each once, in code point
     * order; [] for content that cannot be read. The same as data-core.mjs's unknownFields (fixtures/data.json).
     *
     * @return list<string>
     */
    public static function unknownFields(array $type, mixed $source): array
    {
        $doc = self::parse($source);
        if ($doc === null) {
            return [];
        }
        $names = array_map('strval', array_keys($doc['fields']));
        foreach ($doc['tr'] ?? [] as $of) {
            array_push($names, ...array_map('strval', array_keys($of)));
        }
        $unknown = array_values(array_unique(array_filter($names, static fn (string $k): bool => !isset($type['fields'][$k]))));
        sort($unknown, SORT_STRING);
        return $unknown;
    }

    /** The first required field that is empty, in the declared order (publishing needs them, data.md §3). */
    public static function firstMissing(array $type, string $source): ?string
    {
        $values = self::decode($source) ?? [];
        foreach ($type['fields'] as $name => $field) {
            if (($field['required'] || $name === $type['title']) && self::isEmpty($values[$name] ?? '')) {
                return $name;
            }
        }
        return null;
    }

    /** The thing's title: its title field, or "" when that is empty. */
    public static function titleOf(array $type, string $source): string
    {
        $title = (self::decode($source) ?? [])[$type['title']] ?? '';
        return is_string($title) ? $title : '';
    }

    private static function isEmpty(mixed $v): bool
    {
        return $v === '' || $v === null;
    }

    /** @return array<string, mixed> the fields of a saved content (checked when saved) */
    public static function valuesOf(string $source): array
    {
        return self::decode($source) ?? [];
    }

    /** @return array<string, array<string, mixed>> the translations of a saved content, by language (i18n.md §6) */
    public static function translationsOf(string $source): array
    {
        return self::parse($source)['tr'] ?? [];
    }

    /**
     * The languages of $langs a thing lacks a translation in (i18n.md §6, the list's 英訳なし): one
     * of its translated fields has a value, and none in that language.
     *
     * @param list<string> $langs
     * @return list<string>
     */
    public static function untranslated(array $type, string $source, array $langs): array
    {
        $doc = self::parse($source) ?? ['fields' => [], 'tr' => null];
        $missing = [];
        foreach ($langs as $lang) {
            foreach ($type['fields'] as $name => $field) {
                $mine = $doc['fields'][$name] ?? '';
                $theirs = $doc['tr'][$lang][$name] ?? '';
                if (($field['translate'] ?? false) === true && !self::isEmpty($mine) && self::isEmpty($theirs)) {
                    $missing[] = $lang;
                    break;
                }
            }
        }
        return $missing;
    }

    /**
     * The things in the type's order (data.md §2): each sort field in turn (a choice by its
     * declared values, an int as a number, text by code point; empty ones after), then the title,
     * then the id.
     *
     * @param list<array{id: string, values: array<string, mixed>}> $things
     * @return list<array{id: string, values: array<string, mixed>}>
     */
    public function sorted(string $typeId, array $things): array
    {
        $type = $this->types[$typeId];
        $keyOf = function (array $thing) use ($type): array {
            $key = [];
            foreach ([...$type['sort'], $type['title']] as $name) {
                $field = $type['fields'][$name];
                $v = $thing['values'][$name] ?? '';
                if (self::isEmpty($v)) {
                    $key[] = [1, 0];
                    continue;
                }
                $key[] = [0, match ($field['type']) {
                    'choice' => (int) array_search($v, $field['values'], true),
                    'int' => (int) self::wholeNumber($v),
                    default => (string) $v,
                }];
            }
            $key[] = [0, $thing['id']];
            return $key;
        };
        usort($things, static function (array $a, array $b) use ($keyOf): int {
            foreach (array_map(null, $keyOf($a), $keyOf($b)) as [$x, $y]) {
                $c = $x[0] <=> $y[0];
                if ($c === 0) {
                    $c = is_string($x[1]) ? strcmp($x[1], (string) $y[1]) : $x[1] <=> $y[1];
                }
                if ($c !== 0) {
                    return $c;
                }
            }
            return 0;
        });
        return $things;
    }

    // ------------------------------------------------------------ the list in a page (data.md §4, §9)

    /**
     * The inside of a Collection: its published things as cards, a table or logos ("view"), grouped
     * when "group" says so, the groups' links marked for a script when "switch" says so. Lines are
     * indented from $indent; null leaves the Collection empty (a type, a group field, a table or a
     * logo that is not declared). $published gives the published things of a type in its order: those
     * of the list, and those its refs point to. $relative makes a picture's address (../media/…)
     * and a link from the site's root (/…) relative to the page (Site::relative). $here is the
     * page's own path, so that a link to a thing listed on it is the thing's anchor alone.
     *
     * In a site with languages (i18n.md §6, §7), $lang is the page's language, which the words the
     * server writes are in; $translate is the language the values and the type's words are taken
     * in where they have a translation (null on a page in the main language); $pageIn gives, for the
     * path of the page a type is listed on, the path to link to from this page (its translation's).
     *
     * With $display (a plugin's display the list names, display-templates.md §3, that can be used: the
     * server checked it), each thing is written by it instead (its values as shown, its title and the
     * level of the things' titles given; what it writes is put at the indent given), in the cards' grid,
     * whatever "view" says; grouped and switched as ever. Without, as before, to the byte.
     *
     * @param array<string, string> $props the Collection's attributes
     * @param \Closure(string): list<array{id: string, values: array<string, mixed>, tr?: array<string, array<string, mixed>>}> $published
     * @param \Closure(string): string $relative
     * @param (\Closure(string): string)|null $pageIn
     * @param (\Closure(array<string, mixed>, string, int, string): string)|null $display
     */
    public function render(array $props, \Closure $published, string $indent, \Closure $relative, ?string $here = null, string $lang = 'ja', ?string $translate = null, ?\Closure $pageIn = null, ?\Closure $display = null): ?string
    {
        $words = self::WORDS[$lang] ?? self::WORDS['ja'];
        if ($this->emptyListWhy($props, $display !== null) !== null) {
            return null;
        }
        $type = $this->types[$props['type']];
        $group = $props['group'] ?? null;
        // A display writes the things itself: "view" is not its.
        $view = $display === null ? $props['view'] ?? 'cards' : 'display';
        $level = isset($props['level']) ? (int) $props['level'] : 2;
        $in = $indent . '  ';
        $things = $published($type['id']);
        if ($things === []) {
            return $in . '<p class="wge-collection-empty">' . self::h($words['empty']) . '</p>' . "\n";
        }
        // The things refs point to, by id, read once for each type they are of.
        $index = [];
        $find = static function (string $typeId, string $key) use ($published, &$index): ?array {
            $index[$typeId] ??= array_column($published($typeId), null, 'id');
            return $index[$typeId][self::PREFIX . $typeId . '-' . $key] ?? null;
        };
        // The links made from its address fields open in a new tab when the list says so (data.md §9.13):
        // the logos', the cards' and the tables'. The links within the site (refs, groups) do not.
        $tab = ($props['target'] ?? null) === '_blank' ? self::NEW_TAB : '';
        $at = ['find' => $find, 'relative' => $relative, 'here' => $here, 'tr' => $translate, 'pageIn' => $pageIn, 'tab' => $tab];
        // A table's title, and logos in square frames of the theme's sizes (data.md §9.11).
        $caption = (string) ($props['caption'] ?? '');
        $square = ($props['frame'] ?? null) === 'square';
        // A table's looks, as the Table part's (rendering.md §7.12): the same classes.
        $looks = '';
        foreach (['narrow' => 'stack', 'head' => 'primary', 'stripes' => 'true'] as $attr => $value) {
            if (($props[$attr] ?? null) === $value) {
                $looks .= ' wge-table-' . $attr . '-' . $value;
            }
        }
        // $value is the group's own value: null without groups, and for the things with none.
        $list = fn (array $things, string $in, ?string $value): string => match ($view) {
            'table' => $this->table($type, $things, $in, $at, $caption, $looks),
            'logos' => $this->logos($type, $things, $in, self::logoSize($type, $group, $value), $at, $square),
            'display' => $this->displayed($type, $things, $in, $group === null ? $level : min(6, $level + 1), $at, $display),
            default => $this->cards($type, $things, $in, $group === null ? $level : min(6, $level + 1), $group, $at),
        };
        if ($group === null) {
            return $list($things, $in, null);
        }
        // The groups in the declared order of their values; things with none last.
        $groups = [];
        foreach ($type['fields'][$group]['values'] as $value) {
            $groups[$value] = [];
        }
        $groups[self::EMPTY_GROUP . "\0"] = [];
        foreach ($things as $thing) {
            $v = $thing['values'][$group] ?? '';
            $groups[self::isEmpty($v) ? self::EMPTY_GROUP . "\0" : (string) $v][] = $thing;
        }
        $groups = array_filter($groups, static fn (array $g): bool => $g !== []);
        $n = 0;
        $anchors = [];
        foreach (array_keys($groups) as $name) {
            $anchors[$name] = $type['id'] . '--' . ++$n;
        }
        // The groups are kept and ordered by the main language's values; shown in the page's.
        $label = fn (string $name): string => str_ends_with($name, "\0") ? $words['none'] : $this->choiceWord($type, $group, $name, $translate);
        // How the groups are switched (data.md §9.2): a class a script looks for; none for links;
        // no links to the groups at all for none (data.md §9.11).
        $switch = $props['switch'] ?? 'links';
        $mark = ['filter' => ' wge-collection-filter', 'tabs' => ' wge-collection-tabs'][$switch] ?? '';
        $out = '';
        if ($switch !== 'none') {
            $out .= $in . '<nav class="wge-collection-jump' . $mark . '" aria-label="' . self::h(sprintf($words['groups'], $this->typeWord($type, $translate), $this->fieldWord($type, $group, $translate))) . '">' . "\n";
            foreach ($groups as $name => $things) {
                $out .= $in . '  <a href="#' . $anchors[$name] . '">' . self::h(sprintf($words['count'], $label((string) $name), count($things))) . '</a>' . "\n";
            }
            $out .= $in . "</nav>\n";
        }
        // A heading the page does not show is still read, and still the group's anchor (data.md §9.11).
        $titleClass = ($props['titles'] ?? null) === 'hidden' ? 'wge-collection-group-title wge-visually-hidden' : 'wge-collection-group-title';
        $notes = $type['fields'][$group]['notes'] ?? [];
        foreach ($groups as $name => $things) {
            $h = 'h' . $level;
            $out .= $in . '<section class="wge-collection-group">' . "\n";
            $out .= $in . '  <' . $h . ' class="' . $titleClass . '" id="' . $anchors[$name] . '">' . self::h($label((string) $name)) . '</' . $h . '>' . "\n";
            $note = str_ends_with((string) $name, "\0") ? null : ($this->noteWord($type, $group, (string) $name, $translate) ?? $notes[$name] ?? null);
            if ($note !== null) {
                $out .= $in . '  <p class="wge-collection-note">' . self::h($note) . '</p>' . "\n";
            }
            $out .= $list($things, $in . '  ', str_ends_with((string) $name, "\0") ? null : (string) $name);
            $out .= $in . "</section>\n";
        }
        return $out;
    }

    /**
     * Why a list (a Collection's attributes) is written as an empty frame with these types (render()
     * gives null), or null when it is not: "type" (no such type), "group" (its group is not a choice
     * field of it), "table" or "logos" (the type does not say how, data.md §9.5; not with a display that
     * can be used, $display, which writes the things itself). Asked by the look of putting types back
     * too (site-settings.md §6.2.3).
     */
    public function emptyListWhy(array $props, bool $display = false): ?string
    {
        $type = $this->types[$props['type'] ?? ''] ?? null;
        if ($type === null) {
            return 'type';
        }
        $group = $props['group'] ?? null;
        if ($group !== null && ($type['fields'][$group]['type'] ?? null) !== 'choice') {
            return 'group';
        }
        $view = $display ? 'display' : $props['view'] ?? 'cards';
        if ($view === 'table' && $type['table'] === []) {
            return 'table';
        }
        if ($view === 'logos' && $type['logo'] === null) {
            return 'logos';
        }
        return null;
    }

    /**
     * The things written by a plugin's display (display-templates.md §3), in the cards' grid: each in a
     * list item with its anchor as a card's (an empty one too, so the anchors and the counts of the
     * groups' links are the cards'), marked for the scripts that count things (wge-collection-item).
     * $display is given each thing's values as shown (a translation where there is one), its title as
     * a card's button says it, and the level of the things' titles (2–6), as a card's heading.
     *
     * @param array{find: \Closure, relative: \Closure, here: ?string, tr: ?string} $at
     * @param \Closure(array<string, mixed>, string, int, string): string $display
     */
    private function displayed(array $type, array $things, string $in, int $level, array $at, \Closure $display): string
    {
        $out = $in . '<ul class="wge-cards wge-cards-display">' . "\n";
        foreach ($things as $thing) {
            $values = [];
            foreach (array_keys($type['fields']) as $name) {
                $values[(string) $name] = $this->shown($type, (string) $name, $thing, $at['tr']);
            }
            $out .= $in . '  <li class="wge-collection-item" id="' . self::h(self::keyOf($thing['id'])) . '">' . "\n";
            $out .= $display($values, self::text($values[$type['title']] ?? ''), $level, $in . '    ');
            $out .= $in . "  </li>\n";
        }
        return $out . $in . "</ul>\n";
    }

    /** @param array{find: \Closure, relative: \Closure, here: ?string} $at */
    private function cards(array $type, array $things, string $in, int $level, ?string $group, array $at): string
    {
        $card = $type['card'];
        $out = $in . '<ul class="wge-cards">' . "\n";
        foreach ($things as $thing) {
            // What is shown: a translation where there is one (i18n.md §6), else as written.
            $v = fn (string $name): mixed => $this->shown($type, $name, $thing, $at['tr']);
            $has = static fn (?string $name): bool => $name !== null && !self::isEmpty($v($name));
            $out .= $in . '  <li class="wge-card" id="' . self::h(self::keyOf($thing['id'])) . '">' . "\n";
            $src = $has($card['image'] ?? null) ? self::safe(($at['relative'])((string) $v($card['image'])), 'src') : null;
            if ($src !== null) {
                // Right above its title, which says the same: screen readers skip it.
                $out .= $in . '    <img class="wge-card-image" src="' . self::h($src) . '" alt="" loading="lazy" decoding="async">' . "\n";
            }
            $out .= $in . '    <div class="wge-card-body">' . "\n";
            $badge = $card['badge'] ?? null;
            if ($badge !== $group && $has($badge)) {
                $out .= $in . '      <p class="wge-card-badge">' . self::h((string) $v($badge)) . '</p>' . "\n";
            }
            $h = 'h' . $level;
            $out .= $in . '      <' . $h . ' class="wge-card-title">' . $this->value($type, $type['title'], $thing, $at, true) . '</' . $h . '>' . "\n";
            if ($has($card['sub'] ?? null)) {
                $out .= $in . '      <p class="wge-card-sub">' . self::h((string) $v($card['sub'])) . '</p>' . "\n";
            }
            // A ref to a thing not published is as empty: no heading without its value (§4.1).
            $meta = [];
            foreach ($card['meta'] ?? [] as $name) {
                $value = $this->value($type, $name, $thing, $at, false);
                if ($value !== '') {
                    $meta[] = $in . '        <div><dt>' . self::h($this->fieldWord($type, $name, $at['tr'])) . '</dt><dd>' . $value . '</dd></div>' . "\n";
                }
            }
            if ($meta !== []) {
                $out .= $in . '      <dl class="wge-card-meta">' . "\n" . implode('', $meta) . $in . "      </dl>\n";
            }
            if ($has($card['text'] ?? null)) {
                foreach (preg_split('/\n[ \t]*\n+/', trim(self::text($v($card['text'])))) ?: [] as $paragraph) {
                    $out .= $in . '      <p class="wge-card-text">' . self::lines($paragraph) . '</p>' . "\n";
                }
            }
            // A button at its foot to where its address says (data.md §9.13), named by the thing's
            // title and the field's label, so that no two buttons of a list read the same.
            $href = $has($card['button'] ?? null) ? self::safe(($at['relative'])((string) $v($card['button'])), 'href') : null;
            if ($href !== null) {
                $words = self::text($v($type['title'])) . ' ' . $this->fieldWord($type, $card['button'], $at['tr']);
                $out .= $in . '      <p class="wge-card-action"><a class="wge-button wge-variant-secondary wge-button-width-full" href="' . self::h($href) . '"' . $at['tab'] . '>' . self::h($words) . "</a></p>\n";
            }
            $out .= $in . "    </div>\n";
            $out .= $in . "  </li>\n";
        }
        return $out . $in . "</ul>\n";
    }

    /**
     * The things as the rows of a table (data.md §9.3): its columns as the type's "table" says,
     * headed by their labels; each row has the thing's name as its id, as a card does.
     *
     * @param array{find: \Closure, relative: \Closure, here: ?string} $at
     */
    private function table(array $type, array $things, string $in, array $at, string $caption = '', string $looks = ''): string
    {
        $head = '';
        // Stacked on a narrow screen, each cell says its column's heading, as a Table does (rendering.md §7.22).
        $labels = [];
        foreach ($type['table'] as $name) {
            $word = self::h($this->fieldWord($type, $name, $at['tr']));
            $head .= '<th scope="col">' . $word . '</th>';
            $labels[$name] = str_contains(' ' . $looks . ' ', ' wge-table-narrow-stack ') && trim($word) !== '' ? '<span class="wge-table-label" aria-hidden="true">' . $word . '</span>' : '';
        }
        $out = $in . '<div class="wge-table-scroll">' . "\n";
        $out .= $in . '  <table class="wge-table wge-data-table' . $looks . '">' . "\n";
        if (trim($caption) !== '') {
            $out .= $in . '    <caption class="wge-data-caption">' . self::h($caption) . "</caption>\n";
        }
        $out .= $in . '    <thead><tr>' . $head . "</tr></thead>\n";
        $out .= $in . "    <tbody>\n";
        foreach ($things as $thing) {
            $cells = '';
            foreach ($type['table'] as $name) {
                $cells .= '<td>' . $labels[$name] . $this->value($type, $name, $thing, $at, true) . '</td>';
            }
            $out .= $in . '      <tr class="wge-data-row" id="' . self::h(self::keyOf($thing['id'])) . '">' . $cells . "</tr>\n";
        }
        $out .= $in . "    </tbody>\n";
        $out .= $in . "  </table>\n";
        return $out . $in . "</div>\n";
    }

    /**
     * The things as a grid of logos (data.md §9.5): each its picture, named by its title (the
     * picture's alt, as it is the link's name), linking where the type's logo says; its name
     * under it, never a link (one place, one link). Without an address the frame is a <span> and
     * the picture says nothing (alt=""), as the name under it says it: read once, not twice.
     * Without a picture the frame holds the name alone, and there is no line for it under.
     *
     * @param array{find: \Closure, relative: \Closure, here: ?string} $at
     */
    private function logos(array $type, array $things, string $in, string $size, array $at, bool $square = false): string
    {
        $logo = $type['logo'];
        $out = $in . '<ul class="wge-logos wge-logos-' . $size . ($square ? ' wge-logos-square' : '') . '">' . "\n";
        foreach ($things as $thing) {
            $v = $thing['values'];
            $name = self::h(self::text($this->shown($type, $type['title'], $thing, $at['tr'])));
            $url = isset($logo['url']) && !self::isEmpty($v[$logo['url']] ?? '') ? self::safe(($at['relative'])((string) $v[$logo['url']]), 'href') : null;
            $image = self::isEmpty($v[$logo['image']] ?? '') ? null : self::safe(($at['relative'])((string) $v[$logo['image']]), 'src');
            $inside = $image === null ? $name : '<img class="wge-logo-image" src="' . self::h($image) . '" alt="' . ($url === null ? '' : $name) . '" loading="lazy" decoding="async">';
            $frame = $url === null ? '<span class="wge-logo-link">' . $inside . '</span>' : '<a class="wge-logo-link" href="' . self::h($url) . '"' . $at['tab'] . '>' . $inside . '</a>';
            $under = $image === null ? '' : '<p class="wge-logo-name">' . $name . '</p>';
            $out .= $in . '  <li class="wge-logo" id="' . self::h(self::keyOf($thing['id'])) . '">' . $frame . $under . "</li>\n";
        }
        return $out . $in . "</ul>\n";
    }

    /**
     * How large a group's logos are (data.md §9.5): by where its value is declared, never by how
     * many there are or which groups are shown. The first value lg, the second md, the others sm;
     * those with none, and a list without groups, md.
     */
    private static function logoSize(array $type, ?string $group, ?string $value): string
    {
        $at = $group === null || $value === null ? false : array_search($value, $type['fields'][$group]['values'], true);
        return match ($at) {
            false, 1 => 'md',
            0 => 'lg',
            default => 'sm',
        };
    }

    /**
     * A field's value as HTML, every character escaped; "" when it is empty. A ref is the title of
     * the thing it points to, or "" when that is not published. $linked (a card's title, a table's
     * cell) makes a field the type's "links" names a link to the thing its ref points to.
     *
     * @param array{id: string, values: array<string, mixed>, tr?: array<string, array<string, mixed>>} $thing
     * @param array{find: \Closure, relative: \Closure, here: ?string, tr: ?string, pageIn: ?\Closure, tab: string} $at
     */
    private function value(array $type, string $name, array $thing, array $at, bool $linked): string
    {
        $field = $type['fields'][$name];
        $v = $this->shown($type, $name, $thing, $at['tr']);
        if (self::isEmpty($v)) {
            return '';
        }
        if ($field['type'] === 'ref') {
            $target = $this->target($field, $v, $at);
            return $target === null ? '' : self::anchor($target['href'], self::h($target['title']));
        }
        if ($field['type'] === 'url') {
            return self::link((string) $v, $at['relative'], $at['tab']);
        }
        $html = self::lines(self::text($v));
        $via = $linked ? ($type['links'][$name] ?? null) : null;
        if ($via === null) {
            return $html;
        }
        return self::anchor($this->target($type['fields'][$via], $thing['values'][$via] ?? '', $at)['href'] ?? null, $html);
    }

    /**
     * The thing a ref's value points to, when it is published (data.md §9.4): its title, and its
     * address when its type says on which page it is listed (its anchor alone on that page itself).
     * On a page in another language, the title is the thing's translation when it has one, and the
     * page is that page's translation when it is on the site (i18n.md §6).
     *
     * @param array{find: \Closure, relative: \Closure, here: ?string, tr: ?string, pageIn: ?\Closure} $at
     * @return array{title: string, href: ?string}|null
     */
    private function target(array $field, mixed $value, array $at): ?array
    {
        $to = $this->refType($field);
        if ($to === null || !is_string($value) || $value === '') {
            return null;
        }
        $thing = ($at['find'])($to['id'], $value);
        if ($thing === null) {
            return null;
        }
        $href = null;
        if ($to['page'] !== null) {
            $page = $at['pageIn'] !== null ? ($at['pageIn'])($to['page']) : $to['page'];
            $href = ($page === $at['here'] ? '' : ($at['relative'])('/' . $page)) . '#' . $value;
        }
        return ['title' => self::text($this->shown($to, $to['title'], $thing, $at['tr'])), 'href' => $href];
    }

    /**
     * A field's value as a page in $tr shows it (i18n.md §6): a translated field's translation in
     * that language when it has one, a choice's value in its words; else the value as written.
     * $tr null (a page in the main language) is the value as written.
     */
    private function shown(array $type, string $name, array $thing, ?string $tr): mixed
    {
        $v = $thing['values'][$name] ?? '';
        if ($tr === null) {
            return $v;
        }
        $field = $type['fields'][$name];
        $translation = $thing['tr'][$tr][$name] ?? '';
        if (($field['translate'] ?? false) === true && is_string($translation) && $translation !== '') {
            return $translation;
        }
        if ($field['type'] === 'choice' && is_string($v) && $v !== '') {
            return $this->choiceWord($type, $name, $v, $tr);
        }
        return $v;
    }

    /** A type's label in $tr, as its i18n says (i18n.md §6), else as declared. */
    private function typeWord(array $type, ?string $tr): string
    {
        return $tr === null ? $type['label'] : ($type['i18n'][$tr]['label'] ?? $type['label']);
    }

    /** A field's label in $tr, as its type's i18n says, else as declared. */
    private function fieldWord(array $type, string $name, ?string $tr): string
    {
        return $tr === null ? $type['fields'][$name]['label'] : ($type['i18n'][$tr]['fields'][$name]['label'] ?? $type['fields'][$name]['label']);
    }

    /** One of a choice's values in $tr, as its type's i18n says, else as declared. */
    private function choiceWord(array $type, string $name, string $value, ?string $tr): string
    {
        return $tr === null ? $value : (string) ($type['i18n'][$tr]['fields'][$name]['values'][$value] ?? $value);
    }

    /** A choice value's note in $tr, as its i18n says (data.md §9.11), or null to keep the declared one. */
    private function noteWord(array $type, string $name, string $value, ?string $tr): ?string
    {
        return $tr === null ? null : $type['i18n'][$tr]['fields'][$name]['notes'][$value] ?? null;
    }

    // $html as a link to $href, or as it is when there is no address to go to.
    private static function anchor(?string $href, string $html): string
    {
        return $href === null ? $html : '<a href="' . self::h($href) . '">' . $html . '</a>';
    }

    // A thing's own name, from its id (data-<type>-<key>).
    private static function keyOf(string $id): string
    {
        return explode('-', substr($id, strlen(self::PREFIX)), 2)[1] ?? '';
    }

    private static function text(mixed $v): string
    {
        return is_float($v) ? (string) (int) $v : (string) $v;
    }

    // Escaped, with each line break as <br>.
    private static function lines(string $s): string
    {
        return implode('<br>', array_map(self::h(...), explode("\n", $s)));
    }

    // A link shown as its address; one from the site's root is made relative to the page. $tab is
    // what opens it in a new tab (NEW_TAB), or "".
    private static function link(string $url, \Closure $relative, string $tab = ''): string
    {
        $href = self::safe($relative($url), 'href');
        return $href === null ? self::h($url) : '<a href="' . self::h($href) . '"' . $tab . '>' . self::h($url) . '</a>';
    }

    /**
     * An address or a picture a list writes, checked again as it is written (site.md §3.1; the review of
     * #150): its value was checked when it was saved, by the type as it was then, and a type changed
     * since may take a text as an address. Null where a browser would not be given it
     * (Renderer::safeUrl: http, https, a path; a link's mailto and tel too): not written.
     */
    private static function safe(string $value, string $kind): ?string
    {
        return \WebGenEngine\Source\Renderer::safeUrl($value, $kind) ? $value : null;
    }

    private static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
