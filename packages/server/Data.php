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
    private const TYPES = ['text', 'longtext', 'choice', 'image', 'url', 'int'];
    private const MAX_TYPES = 20;
    private const MAX_FIELDS = 30;
    private const MAX_VALUES = 50;
    private const MAX_LABEL = 40;
    private const MAX_HINT = 200;
    private const MAX_URL = 2000;
    private const INT_MAX = 1_000_000_000;
    /** Where on a card each field may go, and the kinds of field each place takes (data.md §4.1). */
    private const CARD = [
        'image' => ['image'],
        'badge' => ['choice', 'text'],
        'sub' => ['text', 'choice'],
        'meta' => ['text', 'longtext', 'choice', 'int', 'url'],
        'text' => ['longtext', 'text'],
    ];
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
        foreach ($list as $i => $type) {
            $at = "types[{$i}]";
            if (!self::isMap($type)) {
                throw new DataError($at, 'オブジェクトにしてください');
            }
            self::onlyKeys($type, ['id', 'label', 'title', 'fields', 'sort', 'card'], $at);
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
            $types[$id] = ['id' => $id, 'label' => $type['label'], 'title' => $title, 'fields' => $fields, 'sort' => $sort, 'card' => $card];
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
            self::onlyKeys($f, ['name', 'label', 'type', 'required', 'hint', 'max', 'values'], $here);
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
            $field = ['name' => $name, 'label' => $f['label'], 'type' => $type, 'required' => $f['required'] ?? false];
            if ($type === 'text' || $type === 'longtext') {
                $field['max'] = $f['max'] ?? ($type === 'text' ? 200 : 2000);
            }
            if ($type === 'choice') {
                $field['values'] = $values;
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
     * The declaration for the editor (GET /api/ping): what its forms need, without the card and
     * the order, which only publishing uses.
     *
     * @return list<array<string, mixed>>
     */
    public function forEditor(): array
    {
        return array_values(array_map(static fn (array $t): array => ['id' => $t['id'], 'label' => $t['label'], 'title' => $t['title'], 'fields' => array_values($t['fields'])], $this->types));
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
        }
        return false;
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

    // ------------------------------------------------------------ the list in a page (data.md §4)

    /**
     * The inside of a Collection: its published things as cards, grouped when "group" says so.
     * Lines are indented from $indent; null leaves the Collection empty (a type or a group field
     * that is not declared). $relative makes a picture's address (../media/…) and a link from the
     * site's root (/…) relative to the page (Site::relative).
     *
     * @param array<string, string> $props the Collection's attributes
     * @param list<array{id: string, values: array<string, mixed>}> $things published, in order
     * @param \Closure(string): string $relative
     */
    public function render(array $props, array $things, string $indent, \Closure $relative): ?string
    {
        $type = $this->types[$props['type'] ?? ''] ?? null;
        if ($type === null) {
            return null;
        }
        $group = $props['group'] ?? null;
        if ($group !== null && ($type['fields'][$group]['type'] ?? null) !== 'choice') {
            return null;
        }
        $level = isset($props['level']) ? (int) $props['level'] : 2;
        $in = $indent . '  ';
        if ($things === []) {
            return $in . '<p class="wge-collection-empty">準備中です。</p>' . "\n";
        }
        if ($group === null) {
            return $this->cards($type, $things, $in, $level, null, $relative);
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
        $out = $in . '<nav class="wge-collection-jump" aria-label="' . self::h($type['label'] . 'の' . $type['fields'][$group]['label']) . '">' . "\n";
        foreach ($groups as $name => $list) {
            $out .= $in . '  <a href="#' . $anchors[$name] . '">' . self::h($label((string) $name)) . '（' . count($list) . '）</a>' . "\n";
        }
        $out .= $in . "</nav>\n";
        foreach ($groups as $name => $list) {
            $h = 'h' . $level;
            $out .= $in . '<section class="wge-collection-group">' . "\n";
            $out .= $in . '  <' . $h . ' class="wge-collection-group-title" id="' . $anchors[$name] . '">' . self::h($label((string) $name)) . '</' . $h . '>' . "\n";
            $out .= $this->cards($type, $list, $in . '  ', min(6, $level + 1), $group, $relative);
            $out .= $in . "</section>\n";
        }
        return $out;
    }

    private function cards(array $type, array $things, string $in, int $level, ?string $group, \Closure $relative): string
    {
        $card = $type['card'];
        $fields = $type['fields'];
        $out = $in . '<ul class="wge-cards">' . "\n";
        foreach ($things as $thing) {
            $v = $thing['values'];
            $has = static fn (?string $name): bool => $name !== null && !self::isEmpty($v[$name] ?? '');
            [, $key] = explode('-', substr($thing['id'], strlen(self::PREFIX)), 2);
            $out .= $in . '  <li class="wge-card" id="' . self::h($key) . '">' . "\n";
            if ($has($card['image'] ?? null)) {
                // Right above its title, which says the same: screen readers skip it.
                $out .= $in . '    <img class="wge-card-image" src="' . self::h($relative((string) $v[$card['image']])) . '" alt="" loading="lazy" decoding="async">' . "\n";
            }
            $out .= $in . '    <div class="wge-card-body">' . "\n";
            $badge = $card['badge'] ?? null;
            if ($badge !== $group && $has($badge)) {
                $out .= $in . '      <p class="wge-card-badge">' . self::h((string) $v[$badge]) . '</p>' . "\n";
            }
            $h = 'h' . $level;
            $out .= $in . '      <' . $h . ' class="wge-card-title">' . self::h(self::text($v[$type['title']] ?? '')) . '</' . $h . '>' . "\n";
            if ($has($card['sub'] ?? null)) {
                $out .= $in . '      <p class="wge-card-sub">' . self::h((string) $v[$card['sub']]) . '</p>' . "\n";
            }
            $meta = array_values(array_filter($card['meta'] ?? [], $has));
            if ($meta !== []) {
                $out .= $in . '      <dl class="wge-card-meta">' . "\n";
                foreach ($meta as $name) {
                    $value = $fields[$name]['type'] === 'url' ? self::link((string) $v[$name], $relative) : self::lines(self::text($v[$name]));
                    $out .= $in . '        <div><dt>' . self::h($fields[$name]['label']) . '</dt><dd>' . $value . '</dd></div>' . "\n";
                }
                $out .= $in . "      </dl>\n";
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
