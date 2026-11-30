<?php
// The site's data types (2026-11-30): lists of things of one shape, such as exhibitors or
// sponsors, each thing kept and published one by one like a page. The types are declared by the
// site's operator in WGE_DATA/types.json; a thing's content is a small JSON object of its fields.
// The rules a thing is checked by are the same in packages/editor/data-core.mjs, and both run the
// shared cases in fixtures/data.json. Lists are written here into the pages that hold a
// Collection, with fixed classes and every value escaped. Spec: docs/design/data.md.

declare(strict_types=1);

namespace WebGenEngine\Server;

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
    private const TYPE_ID = '/^[a-z][a-z0-9]{0,15}$/D';
    private const FIELD_NAME = '/^[a-z][a-z0-9_]{0,31}$/D';
    /** A thing's own name: its anchor on the page. No "--", which the groups' anchors use. */
    private const KEY = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    private const MAX_ID = 64;
    /** A picture the editor sent (Api::saveMedia), as written in a page one folder down. */
    private const MEDIA = '#^\.\./media/[0-9a-f]{16}\.(?:jpg|png|gif|webp)$#D';
    private const TYPES = ['text', 'longtext', 'choice', 'image', 'url', 'int', 'ref'];
    private const MAX_TYPES = 20;
    private const MAX_FIELDS = 30;
    private const MAX_VALUES = 50;
    private const MAX_LABEL = 40;
    private const MAX_HINT = 200;
    private const MAX_URL = 2000;
    private const INT_MAX = 1_000_000_000;
    /** Where on a card each field may go, and the kinds of field each place takes (data.md §4.1, §9.4). */
    private const CARD = [
        'image' => ['image'],
        'badge' => ['choice', 'text'],
        'sub' => ['text', 'choice'],
        'meta' => ['text', 'longtext', 'choice', 'int', 'url', 'ref'],
        'text' => ['longtext', 'text'],
    ];
    /** The kinds of field a table may have as its columns, and at most how many (data.md §9.1). */
    private const TABLE = ['text', 'longtext', 'choice', 'int', 'url', 'ref'];
    private const MAX_COLUMNS = 8;
    /** The kinds of field that may be shown as a link to the thing a ref points to (data.md §9.1). */
    private const LINKED = ['text', 'choice'];
    public const EMPTY_GROUP = '未分類';

    /** @param array<string, array<string, mixed>> $types by id, in the declared order */
    private function __construct(private readonly array $types)
    {
    }

    /**
     * Reads the declaration (the decoded types.json). Anything not as data.md §2 says is a
     * DataError naming where: unknown names too, so a mistyped one is never silently left out.
     */
    public static function fromDeclaration(mixed $decl): self
    {
        if (!self::isMap($decl)) {
            throw new DataError('types.json', 'JSON のオブジェクトにしてください');
        }
        self::onlyKeys($decl, ['version', 'types'], '');
        if (($decl['version'] ?? null) !== 1) {
            throw new DataError('version', '1 にしてください');
        }
        $list = $decl['types'] ?? null;
        if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > self::MAX_TYPES) {
            throw new DataError('types', '1〜' . self::MAX_TYPES . ' 個の型の並びにしてください');
        }
        $types = [];
        // The types each ref points to, checked once every type is read (one may point to a later one).
        $refs = [];
        foreach ($list as $i => $type) {
            $at = "types[{$i}]";
            if (!self::isMap($type)) {
                throw new DataError($at, 'オブジェクトにしてください');
            }
            self::onlyKeys($type, ['id', 'label', 'title', 'fields', 'sort', 'card', 'page', 'links', 'table', 'logo'], $at);
            $id = $type['id'] ?? null;
            if (!is_string($id) || preg_match(self::TYPE_ID, $id) !== 1) {
                throw new DataError("{$at}.id", '英小文字で始まる英小文字・数字 16 文字までにしてください');
            }
            if (isset($types[$id])) {
                throw new DataError("{$at}.id", "「{$id}」が 2 つあります");
            }
            self::checkLabel($type['label'] ?? null, "{$at}.label", self::MAX_LABEL);
            $fields = self::checkFields($type['fields'] ?? null, "{$at}.fields");
            $title = $type['title'] ?? null;
            if (!is_string($title) || ($fields[$title]['type'] ?? null) !== 'text') {
                throw new DataError("{$at}.title", '題名にする text の項目の名前にしてください');
            }
            $sort = $type['sort'] ?? [];
            if (!is_array($sort) || !array_is_list($sort) || count($sort) > 5) {
                throw new DataError("{$at}.sort", '項目の名前を 5 つまで並べてください');
            }
            foreach ($sort as $j => $name) {
                if (!is_string($name) || !in_array($fields[$name]['type'] ?? null, ['choice', 'int', 'text'], true)) {
                    throw new DataError("{$at}.sort[{$j}]", 'choice・int・text の項目の名前にしてください');
                }
            }
            $card = $type['card'] ?? [];
            if (!self::isMap($card) && $card !== []) {
                throw new DataError("{$at}.card", 'オブジェクトにしてください');
            }
            self::onlyKeys($card, array_keys(self::CARD), "{$at}.card");
            foreach ($card as $place => $names) {
                $many = $place === 'meta';
                if ($many && (!is_array($names) || !array_is_list($names) || count($names) > 10)) {
                    throw new DataError("{$at}.card.meta", '項目の名前を 10 個まで並べてください');
                }
                foreach ($many ? $names : [$names] as $name) {
                    if (!is_string($name) || !in_array($fields[$name]['type'] ?? null, self::CARD[$place], true)) {
                        throw new DataError("{$at}.card.{$place}", implode('・', self::CARD[$place]) . ' の項目の名前にしてください');
                    }
                }
            }
            // Where its things are listed: the other end of a link to one of them (data.md §9.1).
            $page = $type['page'] ?? null;
            if (array_key_exists('page', $type) && !Site::validPath($page)) {
                throw new DataError("{$at}.page", 'この型の件を並べるページの書き出し先（例: exhibitors.html）にしてください');
            }
            $links = $type['links'] ?? [];
            if (!self::isMap($links)) {
                throw new DataError("{$at}.links", 'オブジェクトにしてください');
            }
            foreach ($links as $shown => $via) {
                $shown = (string) $shown;
                if (!in_array($fields[$shown]['type'] ?? null, self::LINKED, true)) {
                    throw new DataError("{$at}.links.{$shown}", 'リンクにする項目は text・choice の項目の名前にしてください');
                }
                if (!is_string($via) || ($fields[$via]['type'] ?? null) !== 'ref') {
                    throw new DataError("{$at}.links.{$shown}", '同じ型の ref の項目の名前にしてください');
                }
            }
            $table = $type['table'] ?? [];
            if (!is_array($table) || !array_is_list($table) || (array_key_exists('table', $type) && ($table === [] || count($table) > self::MAX_COLUMNS))) {
                throw new DataError("{$at}.table", '列にする項目の名前を 1〜' . self::MAX_COLUMNS . ' 個並べてください');
            }
            foreach ($table as $j => $name) {
                if (!is_string($name) || !in_array($fields[$name]['type'] ?? null, self::TABLE, true)) {
                    throw new DataError("{$at}.table[{$j}]", implode('・', self::TABLE) . ' の項目の名前にしてください');
                }
                if (array_search($name, $table, true) !== $j) {
                    throw new DataError("{$at}.table[{$j}]", "「{$name}」が 2 つあります");
                }
            }
            // Its picture and where it goes, when it is shown as a logo (data.md §9.5); named by its title.
            $logo = $type['logo'] ?? null;
            if (array_key_exists('logo', $type)) {
                if (!self::isMap($logo)) {
                    throw new DataError("{$at}.logo", 'オブジェクトにしてください');
                }
                self::onlyKeys($logo, ['image', 'url'], "{$at}.logo");
                if (!is_string($logo['image'] ?? null) || ($fields[$logo['image']]['type'] ?? null) !== 'image') {
                    throw new DataError("{$at}.logo.image", '絵にする image の項目の名前にしてください');
                }
                if (array_key_exists('url', $logo) && (!is_string($logo['url']) || ($fields[$logo['url']]['type'] ?? null) !== 'url')) {
                    throw new DataError("{$at}.logo.url", '行き先にする url の項目の名前にしてください');
                }
            }
            foreach (array_values($fields) as $j => $field) {
                if ($field['type'] === 'ref') {
                    $refs[] = ["{$at}.fields[{$j}].to", $field['to'], $id];
                }
            }
            $types[$id] = ['id' => $id, 'label' => $type['label'], 'title' => $title, 'fields' => $fields, 'sort' => $sort, 'card' => $card, 'page' => $page, 'links' => $links, 'table' => $table, 'logo' => $logo];
        }
        // A ref points to another type of this same declaration only (types.json's to its own, a
        // plugin's to its own: each is read alone first), never to its own type (data.md §9.1).
        foreach ($refs as [$where, $to, $from]) {
            if (!isset($types[$to]) || $to === $from) {
                throw new DataError($where, '同じ宣言の中の、ほかの型の id にしてください');
            }
        }
        return new self($types);
    }

    /** @return array<string, array<string, mixed>> fields by name, in the declared order */
    private static function checkFields(mixed $list, string $at): array
    {
        if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > self::MAX_FIELDS) {
            throw new DataError($at, '1〜' . self::MAX_FIELDS . ' 個の項目の並びにしてください');
        }
        $fields = [];
        foreach ($list as $i => $f) {
            $here = "{$at}[{$i}]";
            if (!self::isMap($f)) {
                throw new DataError($here, 'オブジェクトにしてください');
            }
            self::onlyKeys($f, ['name', 'label', 'type', 'required', 'hint', 'max', 'values', 'to', 'notes'], $here);
            $name = $f['name'] ?? null;
            if (!is_string($name) || preg_match(self::FIELD_NAME, $name) !== 1) {
                throw new DataError("{$here}.name", '英小文字で始まる英小文字・数字・_ 32 文字までにしてください');
            }
            if (isset($fields[$name])) {
                throw new DataError("{$here}.name", "「{$name}」が 2 つあります");
            }
            self::checkLabel($f['label'] ?? null, "{$here}.label", self::MAX_LABEL);
            $type = $f['type'] ?? null;
            if (!is_string($type) || !in_array($type, self::TYPES, true)) {
                throw new DataError("{$here}.type", implode('・', self::TYPES) . ' のどれかにしてください');
            }
            if (array_key_exists('required', $f) && !is_bool($f['required'])) {
                throw new DataError("{$here}.required", 'true か false にしてください');
            }
            if (array_key_exists('hint', $f)) {
                self::checkLabel($f['hint'], "{$here}.hint", self::MAX_HINT);
            }
            $limit = ['text' => 500, 'longtext' => 5000][$type] ?? null;
            if (array_key_exists('max', $f) && ($limit === null || !is_int($f['max']) || $f['max'] < 1 || $f['max'] > $limit)) {
                throw new DataError("{$here}.max", $limit === null ? 'この型には書けません' : "1〜{$limit} の整数にしてください");
            }
            if (array_key_exists('values', $f) !== ($type === 'choice')) {
                throw new DataError("{$here}.values", $type === 'choice' ? 'choice には values が要ります' : 'choice のときだけ書けます');
            }
            $values = $f['values'] ?? [];
            if ($type === 'choice') {
                if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > self::MAX_VALUES) {
                    throw new DataError("{$here}.values", '1〜' . self::MAX_VALUES . ' 個の文字列の並びにしてください');
                }
                foreach ($values as $j => $v) {
                    self::checkLabel($v, "{$here}.values[{$j}]", self::MAX_LABEL);
                }
                if (count(array_unique($values)) !== count($values)) {
                    throw new DataError("{$here}.values", '同じ値が 2 つあります');
                }
            }
            // A note under the heading of a value's group, in a list grouped by it (data.md §9.11).
            $notes = [];
            if (array_key_exists('notes', $f)) {
                if ($type !== 'choice') {
                    throw new DataError("{$here}.notes", 'choice のときだけ書けます');
                }
                if (!self::isMap($f['notes'])) {
                    throw new DataError("{$here}.notes", '値から補足へのオブジェクトにしてください');
                }
                foreach ($f['notes'] as $value => $note) {
                    $value = (string) $value;
                    if (!in_array($value, $values, true)) {
                        throw new DataError("{$here}.notes", "「{$value}」は values にありません");
                    }
                    self::checkLabel($note, "{$here}.notes.{$value}", self::MAX_HINT);
                    $notes[$value] = $note;
                }
            }
            // The type a ref points to; that it is one of the declaration is checked once all are read.
            if (array_key_exists('to', $f) !== ($type === 'ref')) {
                throw new DataError("{$here}.to", $type === 'ref' ? 'ref には指す先の型（to）が要ります' : 'ref のときだけ書けます');
            }
            if ($type === 'ref' && (!is_string($f['to']) || preg_match(self::TYPE_ID, $f['to']) !== 1)) {
                throw new DataError("{$here}.to", '指す先の型の id にしてください');
            }
            $field = ['name' => $name, 'label' => $f['label'], 'type' => $type, 'required' => $f['required'] ?? false];
            if ($type === 'text' || $type === 'longtext') {
                $field['max'] = $f['max'] ?? ($type === 'text' ? 200 : 2000);
            }
            if ($type === 'choice') {
                $field['values'] = $values;
            }
            if ($notes !== []) {
                $field['notes'] = $notes;
            }
            if ($type === 'ref') {
                $field['to'] = $f['to'];
            }
            if (isset($f['hint'])) {
                $field['hint'] = $f['hint'];
            }
            $fields[$name] = $field;
        }
        return $fields;
    }

    private static function checkLabel(mixed $label, string $at, int $max): void
    {
        if (!is_string($label) || trim($label) === '' || !mb_check_encoding($label, 'UTF-8') || mb_strlen($label) > $max || preg_match('/[\x00-\x1f\x7f]/', $label) === 1) {
            throw new DataError($at, "1 行で {$max} 文字までにしてください");
        }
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
                throw new DataError($at === '' ? (string) $k : "{$at}.{$k}", '知らない項目です');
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
     * order and a choice's notes, which only publishing uses.
     *
     * @return list<array<string, mixed>>
     */
    public function forEditor(): array
    {
        $fields = static fn (array $t): array => array_values(array_map(static fn (array $f): array => array_diff_key($f, ['notes' => true]), $t['fields']));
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
     * @return array{code: string, field?: string}|null
     */
    public static function checkEntry(array $type, mixed $source): ?array
    {
        $values = self::decode($source);
        if ($values === null) {
            return ['code' => 'E_DATA_JSON'];
        }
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
        return null;
    }

    /**
     * The fields of a thing's content, or null when it is not {"v": 1, "fields": {…}}. Decoded as
     * objects so that [] (a list) is told from {} (an object); numbers that are whole (1, 1.0) are
     * ints, as JSON.parse reads them in data-core.mjs.
     *
     * @return array<string, mixed>|null
     */
    private static function decode(mixed $source): ?array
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
            if ((string) $k !== 'v' && (string) $k !== 'fields') {
                return null;
            }
        }
        if (!array_key_exists('v', $top) || self::wholeNumber($top['v']) !== 1 || !($top['fields'] ?? null) instanceof \stdClass) {
            return null;
        }
        $values = [];
        foreach (get_object_vars($top['fields']) as $k => $v) {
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
     * @param array<string, string> $props the Collection's attributes
     * @param \Closure(string): list<array{id: string, values: array<string, mixed>}> $published
     * @param \Closure(string): string $relative
     */
    public function render(array $props, \Closure $published, string $indent, \Closure $relative, ?string $here = null): ?string
    {
        $type = $this->types[$props['type'] ?? ''] ?? null;
        if ($type === null) {
            return null;
        }
        $group = $props['group'] ?? null;
        if ($group !== null && ($type['fields'][$group]['type'] ?? null) !== 'choice') {
            return null;
        }
        // A table or logos of a type that does not say how is left empty (data.md §9.5).
        $view = $props['view'] ?? 'cards';
        if (($view === 'table' && $type['table'] === []) || ($view === 'logos' && $type['logo'] === null)) {
            return null;
        }
        $level = isset($props['level']) ? (int) $props['level'] : 2;
        $in = $indent . '  ';
        $things = $published($type['id']);
        if ($things === []) {
            return $in . '<p class="wge-collection-empty">準備中です。</p>' . "\n";
        }
        // The things refs point to, by id, read once for each type they are of.
        $index = [];
        $find = static function (string $typeId, string $key) use ($published, &$index): ?array {
            $index[$typeId] ??= array_column($published($typeId), 'values', 'id');
            return $index[$typeId][self::PREFIX . $typeId . '-' . $key] ?? null;
        };
        $at = ['find' => $find, 'relative' => $relative, 'here' => $here];
        // A table's title, and logos in square frames of the theme's sizes (data.md §9.11).
        $caption = (string) ($props['caption'] ?? '');
        $square = ($props['frame'] ?? null) === 'square';
        // A table's looks, as the Table part's (rendering.md §7.11): the same classes.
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
        $label = static fn (string $name): string => str_ends_with($name, "\0") ? self::EMPTY_GROUP : $name;
        // How the groups are switched (data.md §9.2): a class a script looks for; none for links;
        // no links to the groups at all for none (data.md §9.11).
        $switch = $props['switch'] ?? 'links';
        $mark = ['filter' => ' wge-collection-filter', 'tabs' => ' wge-collection-tabs'][$switch] ?? '';
        $out = '';
        if ($switch !== 'none') {
            $out .= $in . '<nav class="wge-collection-jump' . $mark . '" aria-label="' . self::h($type['label'] . 'の' . $type['fields'][$group]['label']) . '">' . "\n";
            foreach ($groups as $name => $things) {
                $out .= $in . '  <a href="#' . $anchors[$name] . '">' . self::h($label((string) $name)) . '（' . count($things) . '）</a>' . "\n";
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
            $note = str_ends_with((string) $name, "\0") ? null : ($notes[$name] ?? null);
            if ($note !== null) {
                $out .= $in . '  <p class="wge-collection-note">' . self::h($note) . '</p>' . "\n";
            }
            $out .= $list($things, $in . '  ', str_ends_with((string) $name, "\0") ? null : (string) $name);
            $out .= $in . "</section>\n";
        }
        return $out;
    }

    /** @param array{find: \Closure, relative: \Closure, here: ?string} $at */
    private function cards(array $type, array $things, string $in, int $level, ?string $group, array $at): string
    {
        $card = $type['card'];
        $fields = $type['fields'];
        $out = $in . '<ul class="wge-cards">' . "\n";
        foreach ($things as $thing) {
            $v = $thing['values'];
            $has = static fn (?string $name): bool => $name !== null && !self::isEmpty($v[$name] ?? '');
            $out .= $in . '  <li class="wge-card" id="' . self::h(self::keyOf($thing['id'])) . '">' . "\n";
            if ($has($card['image'] ?? null)) {
                // Right above its title, which says the same: screen readers skip it.
                $out .= $in . '    <img class="wge-card-image" src="' . self::h(($at['relative'])((string) $v[$card['image']])) . '" alt="" loading="lazy" decoding="async">' . "\n";
            }
            $out .= $in . '    <div class="wge-card-body">' . "\n";
            $badge = $card['badge'] ?? null;
            if ($badge !== $group && $has($badge)) {
                $out .= $in . '      <p class="wge-card-badge">' . self::h((string) $v[$badge]) . '</p>' . "\n";
            }
            $h = 'h' . $level;
            $out .= $in . '      <' . $h . ' class="wge-card-title">' . $this->value($type, $type['title'], $v, $at, true) . '</' . $h . '>' . "\n";
            if ($has($card['sub'] ?? null)) {
                $out .= $in . '      <p class="wge-card-sub">' . self::h((string) $v[$card['sub']]) . '</p>' . "\n";
            }
            // A ref to a thing not published is as empty: no heading without its value (§4.1).
            $meta = [];
            foreach ($card['meta'] ?? [] as $name) {
                $value = $this->value($type, $name, $v, $at, false);
                if ($value !== '') {
                    $meta[] = $in . '        <div><dt>' . self::h($fields[$name]['label']) . '</dt><dd>' . $value . '</dd></div>' . "\n";
                }
            }
            if ($meta !== []) {
                $out .= $in . '      <dl class="wge-card-meta">' . "\n" . implode('', $meta) . $in . "      </dl>\n";
            }
            if ($has($card['text'] ?? null)) {
                foreach (preg_split('/\n[ \t]*\n+/', trim(self::text($v[$card['text']]))) ?: [] as $paragraph) {
                    $out .= $in . '      <p class="wge-card-text">' . self::lines($paragraph) . '</p>' . "\n";
                }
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
        foreach ($type['table'] as $name) {
            $head .= '<th scope="col">' . self::h($type['fields'][$name]['label']) . '</th>';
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
                $cells .= '<td>' . $this->value($type, $name, $thing['values'], $at, true) . '</td>';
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
            $name = self::h(self::text($v[$type['title']] ?? ''));
            $url = isset($logo['url']) && !self::isEmpty($v[$logo['url']] ?? '') ? ($at['relative'])((string) $v[$logo['url']]) : null;
            $image = self::isEmpty($v[$logo['image']] ?? '') ? null : ($at['relative'])((string) $v[$logo['image']]);
            $inside = $image === null ? $name : '<img class="wge-logo-image" src="' . self::h($image) . '" alt="' . ($url === null ? '' : $name) . '" loading="lazy" decoding="async">';
            $frame = $url === null ? '<span class="wge-logo-link">' . $inside . '</span>' : '<a class="wge-logo-link" href="' . self::h($url) . '">' . $inside . '</a>';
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
     * @param array{find: \Closure, relative: \Closure, here: ?string} $at
     */
    private function value(array $type, string $name, array $values, array $at, bool $linked): string
    {
        $field = $type['fields'][$name];
        $v = $values[$name] ?? '';
        if (self::isEmpty($v)) {
            return '';
        }
        if ($field['type'] === 'ref') {
            $target = $this->target($field, $v, $at);
            return $target === null ? '' : self::anchor($target['href'], self::h($target['title']));
        }
        if ($field['type'] === 'url') {
            return self::link((string) $v, $at['relative']);
        }
        $html = self::lines(self::text($v));
        $via = $linked ? ($type['links'][$name] ?? null) : null;
        if ($via === null) {
            return $html;
        }
        return self::anchor($this->target($type['fields'][$via], $values[$via] ?? '', $at)['href'] ?? null, $html);
    }

    /**
     * The thing a ref's value points to, when it is published (data.md §9.4): its title, and its
     * address when its type says on which page it is listed (its anchor alone on that page itself).
     *
     * @param array{find: \Closure, relative: \Closure, here: ?string} $at
     * @return array{title: string, href: ?string}|null
     */
    private function target(array $field, mixed $value, array $at): ?array
    {
        $to = $this->types[$field['to']] ?? null;
        if ($to === null || !is_string($value) || $value === '') {
            return null;
        }
        $values = ($at['find'])($to['id'], $value);
        if ($values === null) {
            return null;
        }
        $href = null;
        if ($to['page'] !== null) {
            $href = ($to['page'] === $at['here'] ? '' : ($at['relative'])('/' . $to['page'])) . '#' . $value;
        }
        return ['title' => self::text($values[$to['title']] ?? ''), 'href' => $href];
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

    // A link shown as its address; one from the site's root is made relative to the page.
    private static function link(string $url, \Closure $relative): string
    {
        return '<a href="' . self::h($relative($url)) . '">' . self::h($url) . '</a>';
    }

    private static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
