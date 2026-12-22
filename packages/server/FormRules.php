<?php
// The site's simple rules for its contact forms (docs/design/rules.md, nocode-plugins.md §5): when a
// form is sent, and its values meet a rule's conditions, tell by e-mail in the rule's words and make a
// draft of a data type from what was sent. Admins write them on the screen (rules.html) into the data
// folder's rules.json, with the hash they read (as site.json); the rules are checked as they are read,
// by the same rules as the screen's rules-core.mjs (both run fixtures/rules.json).
//
// A rule runs only after the message is kept (its write committed), with the entry's Outbox once the
// visitor has been answered (mail.md §22), and nothing it does changes the visitor's answer. A
// message is told of by one e-mail at most: a rule's, in place of the built-in notice, to the same
// recipients, under the same hour's limit, with what was typed only when the notices' own setting
// says so (FormNotices::tellRule). A draft is made through Api, checked as one made on the screen,
// never published; a field the visitor typed an e-mail address or a telephone number in is never
// copied into one (data is seen by everyone who edits, kept in versions, backups and the site's zip).
// What a rule made comes back through no way a rule listens on, so a rule never sets off another.
// What each action did is kept in rule_runs (no value typed on the site goes there).

declare(strict_types=1);

namespace WebGenEngine\Server;

require_once __DIR__ . '/Words.php';

use PDO;

final class FormRules
{
    /** Where the rules are, in the data folder. */
    public const FILE = 'rules.json';
    public const MAX_RULES = 20;
    public const MAX_CONDITIONS = 10;
    public const MAX_ACTIONS = 3;
    /** Actions one message runs at most, all its rules together (a notice or a draft each). */
    public const MAX_RUN = 10;
    public const MAX_LABEL = 40;
    public const MAX_SUBJECT = 60;
    public const MAX_VALUE = 100;
    public const MAX_FIELDS = 30;
    /** The ways a field's value is compared. */
    public const OPS = ['equals', 'contains', 'filled', 'empty'];
    /** The kinds of field whose values are never copied into data (nocode-plugins.md §8.1, 9 A). */
    public const PRIVATE = ['email', 'tel'];
    /** The kinds of data field a form's value may be copied into. */
    public const COPIED_TO = ['text', 'longtext', 'choice'];

    /** A rule's, a form's or a field's name (SourceFormat's ident). */
    private const IDENT = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';
    private const MAX_IDENT = 32;
    /** A data type's id and a data field's name (Data.php). */
    private const TYPE_ID = '/^[a-z][a-z0-9]{0,15}$/D';
    private const ITEM = '/^[a-z][a-z0-9_]{0,31}$/D';
    /** How deep rules.json may nest, as json_decode reads it (and rules-core.mjs). */
    private const DEPTH = 64;
    /**
     * Drafts the rules make: in an hour, in a day, and those no one has looked at yet (made by a rule,
     * not published, not in the bin: rule_entries), each with those being made now; and the windows
     * the hour and the day are counted in. A person who publishes or deletes them makes room again;
     * the site's own data is never counted (the independent review's 1, rules.md §11).
     */
    private const LIMITS = ['entriesPerHour' => 60, 'entriesPerDay' => 300, 'entries' => 2000, 'windowMs' => 3_600_000, 'dayMs' => 86_400_000];
    /** Rows of rule_runs kept (and every row of the last hour, which the limit counts). */
    private const KEEP = 1000;
    /** A draft left "pending" this long was cut off before it was made (the request ended). */
    private const STUCK_MS = 120_000;
    /** The longest value the test takes for a field (forms take 4,000 at most). */
    private const TEST_VALUE = 4000;

    /** The words of what is wrong with rules.json, as rules-core.mjs says them (words/<language>/rules.json), by code. */
    private const WORDS = [
        'json' => 'rules.bad-json',
        'shape' => 'rules.shape',
        'top' => 'rules.top',
        'unknown' => 'rules.unknown',
        'version' => 'rules.version',
        'rules' => 'rules.rules',
        'id' => 'rules.id',
        'twice' => 'rules.twice',
        'label' => 'rules.line',
        'bool' => 'rules.bool',
        'form' => 'rules.form',
        'if' => 'rules.if',
        'conditions' => 'rules.conditions',
        'field' => 'rules.field',
        'is' => 'rules.is',
        'value' => 'rules.line',
        'no-value' => 'rules.no-value',
        'do' => 'rules.do',
        'action' => 'rules.action',
        'notify-twice' => 'rules.notify-twice',
        'subject' => 'rules.line',
        'fields' => 'rules.fields',
        'type' => 'rules.type',
        'map' => 'rules.map',
        'item' => 'rules.item',
    ];
    /** The most each of them says, by code. */
    private const MOST = [
        'rules' => self::MAX_RULES, 'id' => self::MAX_IDENT, 'label' => self::MAX_LABEL, 'form' => self::MAX_IDENT, 'conditions' => self::MAX_CONDITIONS,
        'value' => self::MAX_VALUE, 'do' => self::MAX_ACTIONS, 'subject' => self::MAX_SUBJECT, 'fields' => self::MAX_FIELDS, 'map' => self::MAX_FIELDS,
    ];

    /** @var array{entriesPerHour: int, entriesPerDay: int, entries: int, windowMs: int, dayMs: int} */
    private readonly array $limits;
    /** @var \Closure(): int */
    private readonly \Closure $now;
    /** While a message's rules run: one never runs inside another (nocode-plugins.md §5.4). */
    private bool $running = false;
    /** The record's tables made by this one already (makeTable). */
    private bool $tableMade = false;

    public function __construct(
        private readonly PDO $db,
        /** The data folder: rules.json, history/, .admin.lock */
        private readonly string $dataDir,
        /** The e-mail notices (mail.md §4): the rules' notices go with them; null: none */
        private readonly ?FormNotices $notices,
        /**
         * The site as opened: the Api that makes the drafts, and the data types. Given late, as the
         * entry makes Forms (and these rules) before the Api.
         *
         * @var \Closure(): array{api: ?Api, data: ?Data}
         */
        private readonly \Closure $site,
        ?\Closure $now = null,
        array $limits = [],
        /** Where a message's rules wait for the visitor's answer to be out (mail.md §22); null: run at once */
        private readonly ?Outbox $outbox = null,
        /** For the tests only: called with a point ("entry") as a draft is about to be made. Null: nothing. */
        private readonly ?\Closure $testHook = null,
    ) {
        $this->limits = $limits + self::LIMITS;
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    // ------------------------------------------------------------ what is wrong with rules (rules-core.mjs's checkRules)

    /**
     * rules.json's bytes read: the rules as objects (stdClass, so {} is told from []), or what is
     * wrong. The same as rules-core.mjs's readRules (fixtures/rules.json).
     *
     * @return array{0: \stdClass|null, 1: array{at: string, code: string, message: string}|null}
     */
    public static function read(string $bytes): array
    {
        try {
            $doc = json_decode($bytes, false, self::DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [null, self::wrong('', 'json')];
        }
        $problem = self::check($doc);
        return $problem === null ? [$doc, null] : [null, $problem];
    }

    /**
     * What is wrong with rules decoded as objects, or null: the first thing, in the order
     * rules-core.mjs looks too. Names not known are refused, so a mistyped one is never left out.
     *
     * @return array{at: string, code: string, message: string}|null
     */
    public static function check(mixed $doc): ?array
    {
        if (!$doc instanceof \stdClass) {
            return self::wrong('', 'top');
        }
        if (($bad = self::unknown($doc, ['version', 'rules'], '')) !== null) {
            return $bad;
        }
        if (self::whole($doc->version ?? null) !== 1) {
            return self::wrong('version', 'version');
        }
        $rules = $doc->rules ?? null;
        if (!is_array($rules) || count($rules) > self::MAX_RULES) {
            return self::wrong('rules', 'rules');
        }
        return self::checkEach($rules, 'rules');
    }

    /**
     * What is wrong with each rule of a list (decoded as objects), or null: the rules of rules.json and
     * those a plugin.json declares (Plugins::check, nocode-plugins.md §4.2), by the same rules, each
     * named as "<$at>[<n>]…". How many there may be is the caller's.
     *
     * @param list<mixed> $rules
     * @return array{at: string, code: string, message: string}|null
     */
    public static function checkEach(array $rules, string $at): ?array
    {
        $ids = [];
        foreach ($rules as $i => $rule) {
            if (($bad = self::checkRule($rule, "{$at}[{$i}]", $ids)) !== null) {
                return $bad;
            }
        }
        return null;
    }

    /** @param array<string, true> $ids the rules' ids so far */
    private static function checkRule(mixed $rule, string $at, array &$ids): ?array
    {
        if (!$rule instanceof \stdClass) {
            return self::wrong($at, 'shape');
        }
        if (($bad = self::unknown($rule, ['id', 'label', 'enabled', 'on', 'if', 'do'], $at)) !== null) {
            return $bad;
        }
        $id = $rule->id ?? null;
        if (!self::ident($id)) {
            return self::wrong("{$at}.id", 'id');
        }
        if (isset($ids[$id])) {
            return self::wrong("{$at}.id", 'twice', $id);
        }
        $ids[$id] = true;
        if (!self::line($rule->label ?? null, self::MAX_LABEL)) {
            return self::wrong("{$at}.label", 'label');
        }
        if (property_exists($rule, 'enabled') && !is_bool($rule->enabled)) {
            return self::wrong("{$at}.enabled", 'bool');
        }
        $on = $rule->on ?? null;
        if (!$on instanceof \stdClass) {
            return self::wrong("{$at}.on", 'shape');
        }
        if (($bad = self::unknown($on, ['form'], "{$at}.on")) !== null) {
            return $bad;
        }
        if (!self::ident($on->form ?? null)) {
            return self::wrong("{$at}.on.form", 'form');
        }
        if (property_exists($rule, 'if') && ($bad = self::checkIf($rule->if, "{$at}.if")) !== null) {
            return $bad;
        }
        $do = $rule->do ?? null;
        if (!is_array($do) || $do === [] || count($do) > self::MAX_ACTIONS) {
            return self::wrong("{$at}.do", 'do');
        }
        $notify = false;
        foreach ($do as $k => $action) {
            $here = "{$at}.do[{$k}]";
            if (!$action instanceof \stdClass) {
                return self::wrong($here, 'shape');
            }
            $kind = $action->action ?? null;
            if ($kind !== 'notify' && $kind !== 'entry') {
                return self::wrong("{$here}.action", 'action');
            }
            if (($bad = self::unknown($action, $kind === 'notify' ? ['action', 'subject', 'fields'] : ['action', 'type', 'map'], $here)) !== null) {
                return $bad;
            }
            $bad = $kind === 'notify' ? self::checkNotify($action, $here, $notify) : self::checkEntry($action, $here);
            if ($bad !== null) {
                return $bad;
            }
        }
        return null;
    }

    private static function checkIf(mixed $if, string $at): ?array
    {
        if (!$if instanceof \stdClass) {
            return self::wrong($at, 'if');
        }
        if (($bad = self::unknown($if, ['all', 'any'], $at)) !== null) {
            return $bad;
        }
        if (property_exists($if, 'all') === property_exists($if, 'any')) {
            return self::wrong($at, 'if');
        }
        $how = property_exists($if, 'all') ? 'all' : 'any';
        $rows = $if->{$how};
        if (!is_array($rows) || $rows === [] || count($rows) > self::MAX_CONDITIONS) {
            return self::wrong("{$at}.{$how}", 'conditions');
        }
        foreach ($rows as $j => $c) {
            $here = "{$at}.{$how}[{$j}]";
            if (!$c instanceof \stdClass) {
                return self::wrong($here, 'shape');
            }
            if (($bad = self::unknown($c, ['field', 'is', 'value'], $here)) !== null) {
                return $bad;
            }
            if (!self::ident($c->field ?? null)) {
                return self::wrong("{$here}.field", 'field');
            }
            $is = $c->is ?? null;
            if (!is_string($is) || !in_array($is, self::OPS, true)) {
                return self::wrong("{$here}.is", 'is');
            }
            $compares = $is === 'equals' || $is === 'contains';
            if ($compares && !self::line($c->value ?? null, self::MAX_VALUE)) {
                return self::wrong("{$here}.value", 'value');
            }
            if (!$compares && property_exists($c, 'value')) {
                return self::wrong("{$here}.value", 'no-value');
            }
        }
        return null;
    }

    private static function checkNotify(\stdClass $action, string $at, bool &$notify): ?array
    {
        if ($notify) {
            return self::wrong($at, 'notify-twice');
        }
        $notify = true;
        if (!self::line($action->subject ?? null, self::MAX_SUBJECT)) {
            return self::wrong("{$at}.subject", 'subject');
        }
        if (property_exists($action, 'fields')) {
            $fields = $action->fields;
            if (!is_array($fields) || count($fields) > self::MAX_FIELDS) {
                return self::wrong("{$at}.fields", 'fields');
            }
            $seen = [];
            foreach ($fields as $n => $field) {
                if (!self::ident($field)) {
                    return self::wrong("{$at}.fields[{$n}]", 'field');
                }
                if (isset($seen[$field])) {
                    return self::wrong("{$at}.fields[{$n}]", 'twice', $field);
                }
                $seen[$field] = true;
            }
        }
        return null;
    }

    private static function checkEntry(\stdClass $action, string $at): ?array
    {
        $type = $action->type ?? null;
        if (!is_string($type) || preg_match(self::TYPE_ID, $type) !== 1) {
            return self::wrong("{$at}.type", 'type');
        }
        $map = $action->map ?? null;
        if (!$map instanceof \stdClass) {
            return self::wrong("{$at}.map", 'map');
        }
        $pairs = self::vars($map);
        if ($pairs === [] || count($pairs) > self::MAX_FIELDS) {
            return self::wrong("{$at}.map", 'map');
        }
        foreach (self::sortedKeys($pairs) as $item) {
            if (preg_match(self::ITEM, $item) !== 1) {
                return self::wrong("{$at}.map.{$item}", 'item');
            }
            if (!self::ident($pairs[$item])) {
                return self::wrong("{$at}.map.{$item}", 'field');
            }
        }
        return null;
    }

    /** The first name of $object not in $known, in code point order, as a problem; null when there is none. */
    private static function unknown(\stdClass $object, array $known, string $at): ?array
    {
        $extra = array_values(array_filter(self::sortedKeys(self::vars($object)), static fn (string $k): bool => !in_array($k, $known, true)));
        return $extra === [] ? null : self::wrong(($at === '' ? '' : $at . '.') . $extra[0], 'unknown', $extra[0]);
    }

    /** @return array{at: string, code: string, message: string} */
    private static function wrong(string $at, string $code, string $name = ''): array
    {
        return ['at' => $at, 'code' => $code, 'message' => Words::say(self::WORDS[$code], ['name' => $name, 'max' => self::MOST[$code] ?? ''])];
    }

    private static function ident(mixed $v): bool
    {
        return is_string($v) && strlen($v) <= self::MAX_IDENT && preg_match(self::IDENT, $v) === 1;
    }

    /** A line of text: no control character, not only spaces, at most $max characters. */
    private static function line(mixed $v, int $max): bool
    {
        return is_string($v) && preg_match('/[\x00-\x1f\x7f]/', $v) !== 1 && self::strip($v) !== '' && mb_strlen($v, 'UTF-8') <= $max;
    }

    private static function whole(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        return is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= 2 ** 53 ? (int) $v : null;
    }

    /** @return array<string, mixed> an object's names (as strings) and values */
    private static function vars(\stdClass $o): array
    {
        $out = [];
        foreach (get_object_vars($o) as $k => $v) {
            $out[(string) $k] = $v;
        }
        return $out;
    }

    /** @return list<string> */
    private static function sortedKeys(array $map): array
    {
        $keys = array_map('strval', array_keys($map));
        sort($keys, SORT_STRING);
        return $keys;
    }

    // Spaces at either end, the wide one too (as Forms::strip).
    private static function strip(string $s): string
    {
        return (string) preg_replace('/^[ \t\n\r\x{3000}]+|[ \t\n\r\x{3000}]+$/uD', '', $s);
    }

    // ------------------------------------------------------------ what the rules name (rules-core.mjs's checkRefs)

    /**
     * What the rules name that the site does not have, or must not do (rules-core.mjs's checkRefs,
     * fixtures/rules.json): the forms published now, by name, each field as it is on each page with
     * that form (a name may come twice); and the data types as the editor has them. Each problem
     * names its rule; "blocking" ones refuse saving (a field of an e-mail address or a telephone
     * number copied into data), the others are said beside the rule.
     *
     * @param array<string, list<array{name: string, label: string, type: string, options?: list<string>}>> $forms
     * @param list<array{id: string, label: string, fields: list<array<string, mixed>>}> $types
     * @return list<array{rule: int, at: string, code: string, message: string, blocking: bool}>
     */
    public static function refs(array $rules, array $forms, array $types): array
    {
        $out = [];
        $byType = array_column($types, null, 'id');
        foreach ($rules as $i => $rule) {
            $at = "rules[{$i}]";
            $form = (string) $rule['on']['form'];
            $fields = $forms[$form] ?? null;
            $say = static function (string $where, string $code, string $message, bool $blocking = false) use (&$out, $i): void {
                $out[] = ['rule' => $i, 'at' => $where, 'code' => $code, 'message' => $message, 'blocking' => $blocking];
            };
            if ($fields === null) {
                $say("{$at}.on.form", 'no-form', Words::say('rules.ref.no-form', ['form' => $form]));
            }
            $of = static fn (string $name): array => $fields === null ? [] : array_values(array_filter($fields, static fn (array $f): bool => $f['name'] === $name));
            $missing = static function (string $where, string $name) use ($fields, $form, $say, $of): bool {
                if ($fields !== null && $of($name) === []) {
                    $say($where, 'no-field', Words::say('rules.ref.no-field', ['form' => $form, 'name' => $name]));
                    return true;
                }
                return false;
            };
            if (isset($rule['if'])) {
                $how = isset($rule['if']['all']) ? 'all' : 'any';
                foreach ($rule['if'][$how] as $j => $c) {
                    $where = "{$at}.if.{$how}[{$j}]";
                    if ($missing("{$where}.field", $c['field']) || $fields === null) {
                        continue;
                    }
                    $f = $of($c['field'])[0];
                    if ($f['type'] === 'checkbox' && ($c['is'] === 'equals' || $c['is'] === 'contains')) {
                        $say("{$where}.is", 'op-kind', Words::say('rules.ref.op-checkbox', ['label' => $f['label']]));
                    } elseif ($f['type'] === 'checkboxes' && $c['is'] === 'equals') {
                        // A group's choices checked are any number of them: one of them is "contains" (forms.md §2.2).
                        $say("{$where}.is", 'op-kind', Words::say('rules.ref.op-checkboxes', ['label' => $f['label']]));
                    } elseif (self::picksChoice($f['type'], $c['is']) && !in_array(self::strip($c['value']), $f['options'] ?? [], true)) {
                        $say("{$where}.value", 'no-choice', Words::say('rules.ref.no-choice', ['value' => $c['value'], 'label' => $f['label']]));
                    }
                }
            }
            foreach ($rule['do'] as $k => $action) {
                $where = "{$at}.do[{$k}]";
                if ($action['action'] === 'notify') {
                    foreach ($action['fields'] ?? [] as $n => $name) {
                        $missing("{$where}.fields[{$n}]", $name);
                    }
                    continue;
                }
                $type = $byType[$action['type']] ?? null;
                if ($type === null) {
                    $say("{$where}.type", 'no-type', Words::say('rules.ref.no-type', ['type' => $action['type']]));
                }
                $items = $type === null ? [] : array_column($type['fields'], null, 'name');
                $map = $action['map'];
                foreach (self::sortedKeys($map) as $item) {
                    $name = $map[$item];
                    $here = "{$where}.map.{$item}";
                    if ($type !== null && !isset($items[$item])) {
                        $say($here, 'no-item', Words::say('rules.ref.no-item', ['type' => $type['label'], 'item' => $item]));
                    } elseif ($type !== null && !in_array($items[$item]['type'], self::COPIED_TO, true)) {
                        $say($here, 'item-kind', Words::say('rules.ref.item-kind', ['label' => $items[$item]['label']]));
                    }
                    if ($missing($here, $name) || $fields === null) {
                        continue;
                    }
                    $private = array_values(array_filter($of($name), static fn (array $f): bool => in_array($f['type'], self::PRIVATE, true)));
                    if ($private !== []) {
                        $values = ['label' => $private[0]['label']];
                        $say($here, 'copy-private', $private[0]['type'] === 'email' ? Words::say('rules.ref.copy-email', $values) : Words::say('rules.ref.copy-tel', $values), true);
                    } elseif (array_filter($of($name), static fn (array $f): bool => $f['type'] === 'checkbox') !== []) {
                        $label = $of($name)[0]['label'];
                        $say($here, 'map-kind', Words::say('rules.ref.copy-checkbox', ['label' => $label]));
                    } elseif (array_filter($of($name), static fn (array $f): bool => $f['type'] === 'checkboxes') !== []) {
                        $label = $of($name)[0]['label'];
                        $say($here, 'map-kind', Words::say('rules.ref.copy-checkboxes', ['label' => $label]));
                    }
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ reading the site's rules

    /**
     * The site's rules.json: the rules as arrays (null without the file, or when it is not right),
     * the file's hash, and what is wrong with it.
     *
     * @return array{rules: list<array<string, mixed>>|null, raw: \stdClass|null, hash: string|null, problem: array{at: string, code: string, message: string}|null}
     */
    public function current(): array
    {
        $file = $this->dataDir . '/' . self::FILE;
        if (!is_file($file)) {
            return ['rules' => null, 'raw' => null, 'hash' => null, 'problem' => null];
        }
        $bytes = (string) file_get_contents($file);
        [$doc, $problem] = self::read($bytes);
        return ['rules' => $doc === null ? null : self::arrays($doc)['rules'], 'raw' => $doc, 'hash' => hash('sha256', $bytes), 'problem' => $problem];
    }

    /**
     * The rules a message of the form $form runs, in their order: those on, for that form. [] where
     * there are none (no rules.json, or one that is not right: then the message is told of as
     * without rules, and the screen says what is wrong). Reads, and writes nothing.
     *
     * @return list<array<string, mixed>>
     */
    public function for(string $form): array
    {
        $now = $this->current();
        if ($now['problem'] !== null) {
            error_log('wge: rules.json is not right; the forms\' rules do not run');
        }
        // The site's own first, then the plugins' (nocode-plugins.md §5.9): a plugin's never comes before them.
        return array_values(array_filter([...$now['rules'] ?? [], ...$this->pluginRules()], static fn (array $r): bool => ($r['enabled'] ?? true) === true && $r['on']['form'] === $form));
    }

    /**
     * The rules of the plugins that are on (Plugins::resolve, nocode-plugins.md §5.9), in the order the
     * plugins take names: each as a rule of rules.json, recorded as "<plugin>:<rule>" (a site rule's id
     * has no ":", so the two never meet in rule_runs), with the plugin it is of and its own id. None
     * where no plugin read has rules (resolve() is not asked then), or when they cannot be read.
     *
     * @return list<array<string, mixed>>
     */
    private function pluginRules(): array
    {
        $plugins = ($this->site)()['plugins'] ?? null;
        if (!$plugins instanceof Plugins || !$plugins->hasRules()) {
            return [];
        }
        try {
            $out = [];
            // Those an admin turned off one by one (A9): "enabled" is whether it runs, the one value every
            // reader looks at; "off" says an admin turned it off, "pluginEnabled" what the plugin says.
            $offs = $plugins->ruleOffs();
            foreach ($plugins->resolve()['rules'] as $r) {
                $own = ($r['rule']['enabled'] ?? true) === true;
                $off = isset($offs[$r['plugin']][$r['rule']['id']]);
                $out[] = array_replace($r['rule'], ['id' => $r['plugin'] . ':' . $r['rule']['id'], 'enabled' => $own && !$off])
                    + ['plugin' => ['id' => $r['plugin'], 'name' => $r['pluginName']], 'ruleId' => $r['rule']['id'], 'pluginEnabled' => $own, 'off' => $off];
            }
            return $out;
        } catch (\Throwable) {
            error_log('wge: the plugins\' rules could not be read; they do not run');
            return [];
        }
    }

    /**
     * $rules (as for() gave them) without the plugins' rules an admin has turned off by now, read again just
     * before they run (afterKept may run them once the visitor is answered). The site's own as they are.
     *
     * @param list<array<string, mixed>> $rules
     * @return list<array<string, mixed>>
     */
    private function notTurnedOff(array $rules): array
    {
        if (array_filter($rules, static fn (array $r): bool => isset($r['plugin'])) === []) {
            return $rules;
        }
        try {
            $plugins = ($this->site)()['plugins'] ?? null;
            $offs = $plugins instanceof Plugins ? $plugins->ruleOffs() : [];
        } catch (\Throwable) {
            // Not known which are off: none of the plugins' runs (the site's own do).
            error_log('wge: the plugins\' rules turned off could not be read; the plugins\' rules do not run');
            return array_values(array_filter($rules, static fn (array $r): bool => !isset($r['plugin'])));
        }
        return array_values(array_filter($rules, static fn (array $r): bool => !isset($r['plugin']) || !isset($offs[$r['plugin']['id']][$r['ruleId']])));
    }

    /** What the plugins' rules are as the screen was shown them (pluginRules()), as a hash: what a change is asked against. */
    private static function pluginHash(array $rules): string
    {
        return hash('sha256', json_encode($rules, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * POST /api/rules/plugin ({"plugin", "rule", "enabled", "expectedHash"}; nocode-plugins.md §5.9, A9): an
     * admin turns one rule of a plugin that is on off (it does not run, whatever it is on its form), or back
     * on (as the plugin has it: one the plugin turned off stays off). Only a rule the plugins that are on
     * declare; judged with the folders read again, holding the plugins' lock and the rules' (an import, an
     * update, a plugin turned on or off come one at a time with it), against the plugins' rules as the
     * screen showed them (pluginHash: who turned which off, and what each rule is, so a rule a new version
     * changed is never turned on unseen). Said as GET says it.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function turnPluginRule(array $input, array $forms): array
    {
        $plugins = ($this->site)()['plugins'] ?? null;
        if (array_diff(array_keys($input), ['plugin', 'rule', 'enabled', 'expectedHash']) !== [] || !is_string($input['plugin'] ?? null) || preg_match('/^' . Plugins::ID . '$/D', $input['plugin']) !== 1
            || !self::ident($input['rule'] ?? null) || !is_bool($input['enabled'] ?? null) || !is_string($input['expectedHash'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $input['expectedHash']) !== 1) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('rules.plugin.bad-request')]];
        }
        if (!$plugins instanceof Plugins) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        return $this->locked(fn (): array => $plugins->locked(function () use ($plugins, $input, $forms): array {
            $now = $this->pluginRules();
            if (!hash_equals(self::pluginHash($now), $input['expectedHash'])) {
                return [409, ['ok' => false, 'reason' => 'plugin-rules-changed', 'message' => Words::say('rules.plugin.changed')]];
            }
            if (array_filter($now, static fn (array $r): bool => $r['plugin']['id'] === $input['plugin'] && $r['ruleId'] === $input['rule']) === []) {
                return [404, ['ok' => false, 'reason' => 'not-found', 'message' => Words::say('rules.plugin.missing')]];
            }
            $plugins->setRuleOff($input['plugin'], $input['rule'], !$input['enabled'], ($this->now)());
            return [200, ['ok' => true] + $this->shown($forms)];
        }, [500, ['ok' => false, 'reason' => 'storage']]));
    }

    /**
     * What a plugin's rules name that this site has not, or must not do (refs()), by rule (its index
     * in $rules): each code and words. A copy refused (an e-mail address or a telephone number) blocks
     * no saving here, as the site's own rules do: it is said that the draft is not made on this site,
     * as it runs (draft()).
     *
     * @param list<array<string, mixed>> $rules
     * @return array<int, list<array{code: string, message: string}>>
     */
    public static function pluginRefs(array $rules, array $forms, array $types): array
    {
        $out = [];
        foreach (self::refs($rules, $forms, $types) as $p) {
            $out[$p['rule']][] = ['code' => $p['code'], 'message' => $p['blocking'] ? Words::say('rules.ref.not-made', ['problem' => $p['message']]) : $p['message']];
        }
        return $out;
    }

    /** Objects decoded as arrays, once checked: what the rules hold is read as arrays from here on. */
    private static function arrays(\stdClass $doc): array
    {
        return json_decode(json_encode($doc, JSON_THROW_ON_ERROR), true, self::DEPTH, JSON_THROW_ON_ERROR);
    }

    // ------------------------------------------------------------ running them (nocode-plugins.md §5.4)

    /**
     * After the message $id is kept (its write committed): its rules, once the visitor is answered.
     * Never throws; whatever becomes of a rule, the message stays and is told of as without rules
     * when none of them sends the notice.
     *
     * @param list<array{name: string, label: string, type: string, value: string}> $values the message's fields as kept
     * @param list<array<string, mixed>> $rules as for() gave them
     */
    public function afterKept(int $id, array $values, array $rules): void
    {
        $job = function () use ($id, $values, $rules): void {
            $this->run($id, $values, $rules);
        };
        if ($this->outbox === null) {
            $job();
        } else {
            $this->outbox->add($job);
        }
    }

    /** A message's rules, in order: the drafts first, then the one notice (the first rule's that meets, or the built-in). */
    private function run(int $id, array $values, array $rules): void
    {
        // A rule never runs inside another: nothing a rule makes sets off a rule (§5.4). Such a
        // message is told of as without rules.
        if ($this->running) {
            error_log('wge: a form rule was set off inside another; not run');
            $this->notices?->tell();
            return;
        }
        $this->running = true;
        $mail = null;
        $made = [];
        try {
            // A plugin's rule an admin turned off since the message's rules were chosen (for()): not run (A9).
            $rules = $this->notTurnedOff($rules);
            $count = 0;
            // What was not run is one row a message for each reason, of the first rule it was of (the review
            // of ⑤b, 6: 1,500 rows a message with 500 rules of plugins that meet, before).
            $oneMail = false;
            foreach ($rules as $rule) {
                if (!self::meets($rule, $values)) {
                    continue;
                }
                // Each action on its own (nocode-plugins.md §5.4): one that fails leaves the rest to run.
                foreach ($rule['do'] as $action) {
                    try {
                        if ($action['action'] === 'notify' && $mail !== null) {
                            if (!$oneMail) {
                                $oneMail = true;
                                $this->record($id, $rule['id'], 'notify', 'skipped', 'one-mail');
                            }
                            continue;
                        }
                        if ($count >= self::MAX_RUN) {
                            // Ten have run: no more can, so nothing more is looked at.
                            $this->record($id, $rule['id'], $action['action'], 'skipped', 'too-many');
                            break 2;
                        }
                        $count++;
                        if ($action['action'] === 'notify') {
                            $mail = ['rule' => $rule, 'action' => $action];
                            continue;
                        }
                        $label = $this->entry($id, $rule, $action, $values);
                        if ($label !== null) {
                            $made[] = $label;
                        }
                    } catch (\Throwable) {
                        error_log('wge: a form rule could not run');
                    }
                }
            }
        } finally {
            $this->running = false;
        }
        // The one notice of the message (mail.md §4, nocode-plugins.md §5.2).
        try {
            if ($mail === null) {
                $this->notices?->tell();
                return;
            }
            $rule = $mail['rule'];
            if ($this->notices === null) {
                $this->record($id, $rule['id'], 'notify', 'failed', 'no-notices');
                return;
            }
            [$state, $reason] = $this->notices->tellRule($id, ['label' => (string) $rule['label'], 'subject' => (string) $mail['action']['subject'], 'fields' => $mail['action']['fields'] ?? null, 'made' => $made] + (isset($rule['plugin']['name']) ? ['plugin' => (string) $rule['plugin']['name']] : []));
            $this->record($id, $rule['id'], 'notify', $state, $reason);
        } catch (\Throwable) {
            error_log('wge: a contact form notice could not be sent');
        }
    }

    /**
     * Whether the message's values meet the rule's conditions: all of them, or any; with none, every
     * message does. A field the message has not (the form changed) is empty; a check box is "on" or empty.
     *
     * @param list<array{name: string, value: string}> $values
     */
    public static function meets(array $rule, array $values): bool
    {
        return self::rows($rule, $values)[0];
    }

    /** @return array{0: bool, 1: list<bool>} whether it meets, and each condition's answer */
    private static function rows(array $rule, array $values): array
    {
        $if = $rule['if'] ?? null;
        if ($if === null) {
            return [true, []];
        }
        $all = isset($if['all']);
        $each = array_map(static function (array $c) use ($values): bool {
            $f = self::fieldOf($values, $c['field']);
            return self::holds($c, (string) ($f['value'] ?? ''), (string) ($f['type'] ?? ''));
        }, $if[$all ? 'all' : 'any']);
        return [$all ? !in_array(false, $each, true) : in_array(true, $each, true), $each];
    }

    /** Whether a condition's value is one of the field's choices: a select's or radio buttons' "equals", a group of check boxes' "contains" (rules-core.mjs's picksChoice). */
    public static function picksChoice(string $type, string $is): bool
    {
        return (($type === 'select' || $type === 'radio') && $is === 'equals') || ($type === 'checkboxes' && $is === 'contains');
    }

    private static function holds(array $c, string $value, string $type = ''): bool
    {
        return match ($c['is']) {
            'equals' => $value === self::strip((string) $c['value']),
            // A group of check boxes keeps its choices one to a line: "contains" is one of them, whole
            // ("東京" is not in "東京都"), never part of one.
            'contains' => $type === 'checkboxes' ? in_array(self::strip((string) $c['value']), explode("\n", $value), true) : str_contains($value, self::strip((string) $c['value'])),
            'filled' => $value !== '',
            'empty' => $value === '',
            default => false,
        };
    }

    /** @return array{name: string, label: string, type: string, value: string}|null the message's field $name */
    private static function fieldOf(array $values, string $name): ?array
    {
        foreach ($values as $f) {
            if (($f['name'] ?? null) === $name) {
                return $f;
            }
        }
        return null;
    }

    /**
     * A draft made from the message by a rule's "entry": the data type's label when it was made, else
     * null. Each step's failure is recorded (no value typed goes there).
     */
    private function entry(int $id, array $rule, array $action, array $values): ?string
    {
        $site = ($this->site)();
        $type = ($site['data'] ?? null)?->type((string) $action['type']);
        $api = $site['api'] ?? null;
        if ($type === null || $api === null) {
            $this->record($id, $rule['id'], 'entry', 'failed', 'no-type');
            return null;
        }
        [$source, $refused] = self::draft($type, $action['map'], $values);
        if ($refused !== null) {
            $this->record($id, $rule['id'], 'entry', 'failed', $refused);
            return null;
        }
        // The hour's drafts and the data there is, counted and the draft's row written under one
        // write lock, so messages at once are all counted; the draft is made after, outside it.
        $row = $this->reserve($id, $rule['id']);
        if (is_string($row)) {
            $this->record($id, $rule['id'], 'entry', 'failed', $row);
            return null;
        }
        // Whatever stops it from here (not the database alone), the row is settled: never left pending,
        // holding a place in the hour (the independent review's 6).
        $settled = false;
        try {
            if ($this->testHook !== null) {
                ($this->testHook)('entry');
            }
            $reason = 'storage';
            for ($try = 0; $try < 20; $try++) {
                $key = bin2hex(random_bytes(2));
                [$status, $reply] = $api->createEntry($type['id'], $key, $source);
                if ($status === 200) {
                    $this->made($row, $rule['id'], Data::PREFIX . $type['id'] . '-' . $key);
                    $settled = true;
                    return (string) $type['label'];
                }
                // A name taken (the bin's too): another one.
                if ($status === 409 && ($reply['reason'] ?? null) === 'exists') {
                    continue;
                }
                $reason = $status === 422 ? 'invalid' . (isset($reply['field']) ? ':' . $reply['field'] : '') : (string) ($reply['reason'] ?? 'storage');
                break;
            }
            $this->settle($row, 'failed', $reason, null);
            $settled = true;
            return null;
        } finally {
            if (!$settled) {
                $this->settle($row, 'failed', 'error', null);
            }
        }
    }

    /**
     * A thing's content made from the message (nocode-plugins.md §5.2): each data field from the
     * form's field the map names, in the type's order, empty ones left out; a one-line field's lines
     * and tabs made spaces. Never a field of an e-mail address or a telephone number (any field of
     * that name), nor a check box: these are told by the field's kind as the message kept it,
     * whatever the rule says. Nor into an item other than words or a choice (an address, a picture,
     * a ref, a number): what a visitor typed is never a link or a picture of the site's (the
     * independent review's 2). [content, null] when it is a thing of the type (Data::checkEntry), else
     * [null, why].
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function draft(array $type, array $map, array $values): array
    {
        $fields = [];
        foreach ($map as $item => $name) {
            $item = (string) $item;
            $all = array_values(array_filter($values, static fn (mixed $f): bool => is_array($f) && ($f['name'] ?? null) === (string) $name));
            if ($all === []) {
                continue;
            }
            foreach ($all as $f) {
                if (in_array($f['type'] ?? '', self::PRIVATE, true)) {
                    return [null, 'copy-private:' . $name];
                }
            }
            $kind = $type['fields'][$item]['type'] ?? null;
            if ($kind !== null && !in_array($kind, self::COPIED_TO, true)) {
                return [null, 'item-kind:' . $item];
            }
            $f = $all[0];
            $value = (string) ($f['value'] ?? '');
            // A check box and a group of them are never copied (the rule's check says so, §2.1).
            if (($f['type'] ?? '') === 'checkbox' || ($f['type'] ?? '') === 'checkboxes' || $value === '') {
                continue;
            }
            if ($kind === 'text') {
                $value = str_replace("\t", ' ', (string) preg_replace('/[ \t]*\n[ \t]*/', ' ', $value));
            }
            $fields[$item] = $value;
        }
        $ordered = [];
        foreach (array_keys($type['fields']) as $item) {
            if (array_key_exists($item, $fields)) {
                $ordered[$item] = $fields[$item];
            }
        }
        $source = self::encodeEntry($ordered + $fields);
        $problem = Data::checkEntry($type, $source);
        return $problem === null ? [$source, null] : [null, 'invalid' . (isset($problem['field']) ? ':' . $problem['field'] : '')];
    }

    /** A thing's content as the editor writes it (data-core.mjs's encode: two spaces, a line end after). */
    public static function encodeEntry(array $fields): string
    {
        $json = json_encode(['v' => 1, 'fields' => (object) $fields], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        // PHP indents by four; the strings never hold a line end, so each line's spaces are its depth.
        return preg_replace_callback('/^( +)/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[1]), 2)), $json) . "\n";
    }

    // ------------------------------------------------------------ the record (rule_runs)

    // A row an action: when, which message (by number) and rule, what it did. Made with the first
    // rule that runs, so a site that never has one keeps the database it had; once a request (the review
    // of ⑤b, 6: not at each row).
    private function makeTable(): void
    {
        if ($this->tableMade) {
            return;
        }
        $this->tableMade = true;
        $this->db->exec('CREATE TABLE IF NOT EXISTS rule_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            at INTEGER NOT NULL,
            message INTEGER NOT NULL,
            rule TEXT NOT NULL,
            action TEXT NOT NULL,
            state TEXT NOT NULL,
            reason TEXT,
            entry TEXT
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS rule_runs_at ON rule_runs (at)');
        // The drafts the rules made, never let go (rule_runs is cut short): which page, by which rule,
        // when. With the pages, the drafts no one has looked at yet are counted (reserve).
        $this->db->exec('CREATE TABLE IF NOT EXISTS rule_entries (
            page TEXT PRIMARY KEY,
            rule TEXT NOT NULL,
            at INTEGER NOT NULL
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS rule_entries_at ON rule_entries (at)');
    }

    private function hasTable(): bool
    {
        return $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'rule_runs'")->fetchColumn() !== false;
    }

    private function record(int $message, string $rule, string $action, string $state, ?string $reason, ?string $entry = null): void
    {
        $this->makeTable();
        $this->db->prepare('INSERT INTO rule_runs (at, message, rule, action, state, reason, entry) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([($this->now)(), $message, $rule, $action, $state, $reason, $entry]);
        $this->trim();
    }

    /**
     * A draft's row, "pending" until it is made: its number, or why none may be made now. Counted
     * with those being made (pending, the hour's) so that drafts at once never pass a limit together
     * (the independent review's 3).
     */
    private function reserve(int $message, string $rule): int|string
    {
        $this->makeTable();
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            [$all, $plugins] = $this->counted($now);
            $over = self::over($all, $this->limits);
            // A plugin's rule ("<plugin>:<rule>") may take half of each limit at most, the plugins' rules
            // together, so they never leave the site's own rules none (the review of ⑤b, 低-3).
            if ($over === null && str_contains($rule, ':')) {
                $over = self::over($plugins, self::pluginShare($this->limits));
            }
            if ($over !== null) {
                $this->db->exec('ROLLBACK');
                return $over;
            }
            $this->db->prepare("INSERT INTO rule_runs (at, message, rule, action, state, reason, entry) VALUES (?, ?, ?, 'entry', 'pending', NULL, NULL)")->execute([$now, $message, $rule]);
            $row = (int) $this->db->lastInsertId();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return $row;
    }

    /**
     * The drafts of the hour, of the day, and those not looked at yet, each with those being made now
     * (pending, the hour's): of all the rules, and of the plugins' rules alone ("<plugin>:<rule>"), read
     * together (each table once; the second review of ⑤b, 情報).
     *
     * @return array{0: array{0: int, 1: int, 2: int}, 1: array{0: int, 1: int, 2: int}}
     */
    private function counted(int $now): array
    {
        $both = "COUNT(*), COALESCE(SUM(rule LIKE '%:%'), 0)";
        $pending = $this->two("SELECT {$both} FROM rule_runs WHERE action = 'entry' AND state = 'pending' AND at > ?", [$now - $this->limits['windowMs']]);
        $hour = $this->two("SELECT {$both} FROM rule_entries WHERE at > ?", [$now - $this->limits['windowMs']]);
        $day = $this->two("SELECT {$both} FROM rule_entries WHERE at > ?", [$now - $this->limits['dayMs']]);
        // Not looked at: read up to the limit they are held to, no further.
        $unseen = $this->unseenBoth($this->limits['entries']);
        return [[$pending[0] + $hour[0], $pending[0] + $day[0], $pending[0] + $unseen[0]], [$pending[1] + $hour[1], $pending[1] + $day[1], $pending[1] + $unseen[1]]];
    }

    /** @return array{0: int, 1: int} the first two columns of a query's row */
    private function two(string $sql, array $args): array
    {
        $q = $this->db->prepare($sql);
        $q->execute($args);
        $row = $q->fetch(PDO::FETCH_NUM) ?: [0, 0];
        return [(int) $row[0], (int) $row[1]];
    }

    /** Which limit the counts reach (the hour's, the day's, all not looked at), or null. @param array{0: int, 1: int, 2: int} $counts */
    private static function over(array $counts, array $limits): ?string
    {
        return $counts[0] >= $limits['entriesPerHour'] ? 'limit-hour'
            : ($counts[1] >= $limits['entriesPerDay'] ? 'limit-day' : ($counts[2] >= $limits['entries'] ? 'limit-all' : null));
    }

    /** The plugins' rules' share of the limits: half of each, one at least. */
    private static function pluginShare(array $limits): array
    {
        foreach (['entriesPerHour', 'entriesPerDay', 'entries'] as $k) {
            $limits[$k] = max(1, intdiv($limits[$k], 2));
        }
        return $limits;
    }

    /**
     * The drafts the rules made that no one has looked at yet: not published, not in the bin, and of a
     * data type the site has now. One of a type that is gone (its plugin turned off or deleted) can be
     * neither seen nor deleted, so it is not counted (the review of ⑤b, 中-1); with its type back, it is
     * seen and counted again.
     */
    private function unseen(): int
    {
        return $this->unseenBoth(PHP_INT_MAX)[0];
    }

    /**
     * The drafts not looked at yet (unseen()), and of them those the plugins' rules made, read once and
     * up to $cap of them (the limit they are held to: past it, how many more need not be read; below it,
     * both counts are whole).
     *
     * @return array{0: int, 1: int}
     */
    private function unseenBoth(int $cap): array
    {
        [$where, $args] = self::ofTypes(($this->site)()['data']?->typeIds() ?? []);
        if ($where === null) {
            return [0, 0];
        }
        return $this->two("SELECT COUNT(*), COALESCE(SUM(rule LIKE '%:%'), 0) FROM (SELECT e.rule FROM rule_entries e JOIN pages p ON p.id = e.page
            WHERE ({$where}) AND p.published IS NULL AND e.page NOT IN (SELECT id FROM deleted_pages) LIMIT ?) AS drafts", [...$args, $cap]);
    }

    /**
     * The drafts of the types $types among rule_entries, as ranges of their page ids (data-<type>-…, up to
     * data-<type>.: "." comes after "-"), so that the key's index reads only theirs (the second review of
     * ⑤b, 情報: an expression on each id read all of the table). [null, []] without types.
     *
     * @param list<string> $types
     * @return array{0: ?string, 1: list<string>}
     */
    public static function ofTypes(array $types, string $column = 'e.page'): array
    {
        if ($types === []) {
            return [null, []];
        }
        $args = [];
        foreach ($types as $t) {
            $args[] = Data::PREFIX . $t . '-';
            $args[] = Data::PREFIX . $t . '.';
        }
        return [implode(' OR ', array_fill(0, count($types), "({$column} >= ? AND {$column} < ?)")), $args];
    }

    /** A draft made: its row settled and the draft marked as the rules', in one write. */
    private function made(int $row, string $rule, string $page): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->db->prepare("UPDATE rule_runs SET state = 'ok', reason = NULL, entry = ? WHERE id = ?")->execute([$page, $row]);
            $this->db->prepare('INSERT OR REPLACE INTO rule_entries (page, rule, at) VALUES (?, ?, ?)')->execute([$page, $rule, ($this->now)()]);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        $this->trim();
    }

    private function settle(int $row, string $state, ?string $reason, ?string $entry): void
    {
        $this->db->prepare('UPDATE rule_runs SET state = ?, reason = ?, entry = ? WHERE id = ?')->execute([$state, $reason, $entry, $row]);
        $this->trim();
    }

    // The newest KEEP rows, and every row of the hour the drafts' limit is counted in.
    private function trim(): void
    {
        $this->db->prepare('DELETE FROM rule_runs WHERE id <= (SELECT m FROM (SELECT MAX(id) - ' . self::KEEP . ' AS m FROM rule_runs) AS x) AND at <= ?')->execute([($this->now)() - $this->limits['windowMs']]);
    }

    private function one(string $sql, array $args): mixed
    {
        $q = $this->db->prepare($sql);
        $q->execute($args);
        return $q->fetchColumn();
    }

    /**
     * For each rule (by id): when one of its actions last ran, and the actions whose newest run did
     * not go (a draft not made, a notice not sent), with when and why.
     *
     * @return array<string, array{at: int, failed: list<array{action: string, at: int, reason: string}>}>
     */
    public function runs(): array
    {
        if (!$this->hasTable()) {
            return [];
        }
        $rows = $this->db->query("SELECT r.rule, r.action, r.at, r.state, r.reason FROM rule_runs r
            JOIN (SELECT rule, action, MAX(id) AS id FROM rule_runs WHERE state != 'skipped' GROUP BY rule, action) n ON n.id = r.id ORDER BY r.id")->fetchAll(PDO::FETCH_ASSOC);
        $now = ($this->now)();
        $out = [];
        foreach ($rows as $r) {
            $rule = (string) $r['rule'];
            $out[$rule]['at'] = max($out[$rule]['at'] ?? 0, (int) $r['at']);
            $out[$rule]['failed'] ??= [];
            $stuck = $r['state'] === 'pending' && $now - (int) $r['at'] > self::STUCK_MS;
            if ($r['state'] === 'failed' || $stuck) {
                $out[$rule]['failed'][] = ['action' => (string) $r['action'], 'at' => (int) $r['at'], 'reason' => $stuck ? 'stopped' : (string) $r['reason']];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ the screen's ways (admins only, Standalone::ROUTES)

    /**
     * GET /api/rules (the rules, their hash, what they name that is not there, the forms published,
     * the data types, the notices' settings, the last runs), POST /api/rules ({"rules": {…}|null,
     * "expectedHash"}) and POST /api/rules/test ({"form", "values", "rules"?}: nothing sent, nothing made).
     *
     * @param array<string, array{pages: list<array{id: string, title: string}>, fields: list<array<string, mixed>>}> $published Forms::publishedForms()
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function manage(string $method, string $target, string $body, array $published): array
    {
        $forms = array_map(static fn (array $f): array => $f['fields'], $published);
        if ($method === 'GET' && $target === '/api/rules') {
            return [200, ['ok' => true] + $this->shown($forms) + ['forms' => self::formsShown($published)]];
        }
        if ($method !== 'POST') {
            return [405, ['ok' => false, 'reason' => 'method']];
        }
        $input = json_decode($body, true);
        $raw = json_decode($body, false, self::DEPTH);
        if (!is_array($input) || ($input !== [] && array_is_list($input)) || !($raw instanceof \stdClass || $raw === [])) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $raw = $raw === [] ? new \stdClass() : $raw;
        if ($target === '/api/rules/test') {
            return $this->test($input, $raw, $published);
        }
        if ($target === '/api/rules/plugin') {
            [$status, $reply] = $this->turnPluginRule($input, $forms);
            return [$status, $status === 200 ? $reply + ['forms' => self::formsShown($published)] : $reply];
        }
        // Saved: said as GET says it, so the screen goes on from the answer.
        [$status, $reply] = $this->save($input, $raw, $forms);
        return [$status, $status === 200 ? $reply + ['forms' => self::formsShown($published)] : $reply];
    }

    /** @return array<string, mixed> */
    private function shown(array $forms): array
    {
        $now = $this->current();
        $types = $this->types();
        $notify = $this->notices?->preview();
        // The plugins' rules that run after the site's (nocode-plugins.md §5.9), only when there are any.
        // The screen changes none of what they are (a plugin's rules change with a new version of it, and
        // stop when it is turned off); an admin may turn one off, or back on (A9), against pluginHash.
        $plugin = $this->pluginRules();
        $refs = $plugin === [] ? [] : self::pluginRefs($plugin, $forms, $types);
        $pluginShown = array_map(static fn (int $i, array $r): array => $r + ['problems' => $refs[$i] ?? []], array_keys($plugin), $plugin);
        return ($pluginShown === [] ? [] : ['pluginRules' => $pluginShown, 'pluginHash' => self::pluginHash($plugin)]) + [
            'rules' => $now['raw'],
            'hash' => $now['hash'],
            'problems' => $now['rules'] === null ? [] : self::refs($now['rules'], $forms, $types),
            'types' => $types,
            'notify' => $notify === null ? null : array_intersect_key($notify, ['on' => 1, 'to' => 1, 'content' => 1, 'perHour' => 1, 'ready' => 1]),
            // An object by the rules' ids, {} with none (never [], whose "constructor" a screen would find: the review's 7).
            'runs' => (object) $this->runs(),
            // How many drafts the rules have left that no one has looked at, for the screen to say.
            'unseen' => $this->hasTable() ? $this->unseen() : 0,
            'limits' => ['rules' => self::MAX_RULES, 'conditions' => self::MAX_CONDITIONS, 'actions' => self::MAX_ACTIONS, 'run' => self::MAX_RUN, 'entriesPerHour' => $this->limits['entriesPerHour'], 'entriesPerDay' => $this->limits['entriesPerDay'], 'entries' => $this->limits['entries']],
        ] + ($now['problem'] === null ? [] : ['problem' => $now['problem']]);
    }

    /** @return list<array<string, mixed>> the forms for the screen: name, the pages they are on, their fields (each name once) */
    private static function formsShown(array $published): array
    {
        $out = [];
        foreach ($published as $name => $f) {
            $once = [];
            foreach ($f['fields'] as $field) {
                $once[$field['name']] ??= $field;
            }
            $out[] = ['name' => (string) $name, 'pages' => $f['pages'], 'fields' => array_values($once)];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> the site's data types as the editor has them; [] without any */
    private function types(): array
    {
        return ($this->site)()['data']?->forEditor() ?? [];
    }

    private function save(array $input, \stdClass $raw, array $forms): array
    {
        if (!array_key_exists('rules', $input) || !array_key_exists('expectedHash', $input) || !SiteFiles::hashOrNull($input['expectedHash']) || array_diff(array_keys($input), ['rules', 'expectedHash']) !== []) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('rules.save.bad-request')]];
        }
        $rules = null;
        if ($input['rules'] !== null) {
            $problem = self::check($raw->rules);
            if ($problem !== null) {
                return [422, ['ok' => false, 'reason' => 'rules-invalid'] + $problem];
            }
            $rules = self::arrays($raw->rules)['rules'];
            foreach (self::refs($rules, $forms, $this->types()) as $p) {
                if ($p['blocking']) {
                    // Named, as it may be another rule than the one changed (a field changed since it was saved).
                    return [422, ['ok' => false, 'reason' => 'rules-invalid', 'rule' => $p['rule'], 'at' => $p['at'], 'code' => $p['code'], 'message' => Words::say('rules.save.blocking', ['label' => $rules[$p['rule']]['label'], 'problem' => $p['message']])]];
                }
            }
        }
        return $this->locked(function () use ($input, $raw, $forms): array {
            $file = $this->dataDir . '/' . self::FILE;
            $hash = is_file($file) ? hash_file('sha256', $file) : null;
            if ($hash !== $input['expectedHash']) {
                return [409, ['ok' => false, 'reason' => 'rules-changed', 'hash' => $hash, 'message' => Words::say('rules.save.changed')]];
            }
            $bytes = $input['rules'] === null ? null : SiteFiles::encode($raw->rules);
            // The rules before that cannot be kept (the data folder full): nothing changed, said as storage
            // (the review of #196; before, the request ended in an exception).
            if (is_file($file)) {
                try {
                    SiteFiles::keep($this->dataDir, 'rules', (string) file_get_contents($file));
                } catch (\RuntimeException $e) {
                    error_log('wge: ' . $e->getMessage() . '; rules.json is left as it was');
                    return [500, ['ok' => false, 'reason' => 'storage']];
                }
            }
            if ($bytes === null) {
                if (is_file($file) && !unlink($file)) {
                    return [500, ['ok' => false, 'reason' => 'storage']];
                }
            } else {
                // Written whole, or not at all (the folder full: rules.json stays as it was).
                $tmp = $this->dataDir . '/.' . self::FILE . '.' . bin2hex(random_bytes(4));
                if (@file_put_contents($tmp, $bytes) !== strlen($bytes) || !@rename($tmp, $file)) {
                    @unlink($tmp);
                    return [500, ['ok' => false, 'reason' => 'storage']];
                }
            }
            return [200, ['ok' => true] + $this->shown($forms)];
        });
    }

    /**
     * "テストを実行" (nocode-plugins.md §5.1): what the rules would do with a message of these values
     * sent by the form $form now, from the rules on the screen (or those saved). Nothing is sent,
     * made or written.
     */
    private function test(array $input, \stdClass $raw, array $published): array
    {
        $form = $input['form'] ?? null;
        $values = $input['values'] ?? [];
        if (!is_string($form) || !is_array($values) || ($values !== [] && array_is_list($values)) || array_diff(array_keys($input), ['form', 'values', 'rules']) !== []) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        foreach ($values as $v) {
            if (!is_string($v) || mb_strlen($v, 'UTF-8') > self::TEST_VALUE) {
                return [400, ['ok' => false, 'reason' => 'bad-request']];
            }
        }
        if (array_key_exists('rules', $input)) {
            $problem = self::check($raw->rules);
            if ($problem !== null) {
                return [422, ['ok' => false, 'reason' => 'rules-invalid'] + $problem];
            }
            $rules = self::arrays($raw->rules)['rules'];
        } else {
            $rules = $this->current()['rules'] ?? [];
        }
        // The plugins' rules run after the site's, as they would (nocode-plugins.md §5.9).
        $rules = [...$rules, ...$this->pluginRules()];
        $shown = self::formsShown($published);
        $fields = array_column($shown, 'fields', 'name')[$form] ?? null;
        if ($fields === null) {
            return [404, ['ok' => false, 'reason' => 'no-form', 'message' => Words::say('rules.test.no-form', ['form' => $form])]];
        }
        $message = array_map(static fn (array $f): array => ['name' => $f['name'], 'label' => $f['label'], 'type' => $f['type'], 'value' => (string) ($values[$f['name']] ?? '')], $fields);
        $site = ($this->site)();
        $count = 0;
        $chosen = null;
        $results = [];
        $made = [];
        // The drafts' limits as reserve() counts them, nothing written.
        // And the plugins' rules' own, against their share (reserve()).
        [$counts, $pluginCounts] = $this->hasTable() ? $this->counted(($this->now)()) : [[0, 0, 0], [0, 0, 0]];
        $pluginMade = 0;
        foreach ($rules as $rule) {
            $applies = ($rule['enabled'] ?? true) === true && $rule['on']['form'] === $form;
            [$meets, $each] = self::rows($rule, $message);
            $actions = [];
            foreach ($rule['do'] as $action) {
                $a = ['action' => $action['action']];
                if (!$applies || !$meets) {
                    $actions[] = $a + ['state' => 'none'];
                    continue;
                }
                if ($action['action'] === 'notify' && $chosen !== null) {
                    $actions[] = $a + ['state' => 'skipped', 'reason' => 'one-mail'];
                    continue;
                }
                if ($count >= self::MAX_RUN) {
                    $actions[] = $a + ['state' => 'skipped', 'reason' => 'too-many'];
                    continue;
                }
                $count++;
                if ($action['action'] === 'notify') {
                    $chosen = ['rule' => $rule, 'action' => $action];
                    $actions[] = $a + ['state' => 'would', 'subject' => $action['subject']];
                    continue;
                }
                $type = ($site['data'] ?? null)?->type((string) $action['type']);
                $a += ['type' => $action['type'], 'typeLabel' => $type['label'] ?? null];
                if ($type === null) {
                    $actions[] = $a + ['state' => 'refused', 'reason' => 'no-type'];
                    continue;
                }
                [$source, $refused] = self::draft($type, $action['map'], $message);
                if ($refused !== null) {
                    $actions[] = $a + ['state' => 'refused', 'reason' => $refused];
                    continue;
                }
                $n = count($made);
                $over = self::over(array_map(static fn (int $c): int => $c + $n, $counts), $this->limits);
                if ($over === null && isset($rule['plugin'])) {
                    $over = self::over(array_map(static fn (int $c): int => $c + $pluginMade, $pluginCounts), self::pluginShare($this->limits));
                }
                if ($over !== null) {
                    $actions[] = $a + ['state' => 'refused', 'reason' => $over];
                    continue;
                }
                $made[] = $type['label'];
                $pluginMade += isset($rule['plugin']) ? 1 : 0;
                $shownValues = [];
                foreach (Data::valuesOf((string) $source) as $item => $value) {
                    $shownValues[] = ['name' => (string) $item, 'label' => (string) ($type['fields'][$item]['label'] ?? $item), 'value' => $value];
                }
                $actions[] = $a + ['state' => 'would', 'values' => $shownValues];
            }
            $results[] = ['id' => $rule['id'], 'label' => $rule['label'], 'enabled' => ($rule['enabled'] ?? true) === true, 'applies' => $applies, 'meets' => $applies && $meets, 'conditions' => $each, 'actions' => $actions] + (isset($rule['plugin']) ? ['plugin' => $rule['plugin']] : []);
        }
        $notify = $this->notices?->preview();
        if ($notify === null) {
            $mail = ['by' => 'none'];
        } elseif ($chosen === null) {
            $mail = ['by' => 'built-in', 'on' => $notify['on'], 'to' => $notify['to'], 'content' => $notify['content'], 'state' => !$notify['on'] || $notify['to'] === [] ? 'off' : ($notify['used'] >= $notify['perHour'] ? 'held' : ($notify['waiting'] > 0 ? 'together' : 'would'))];
        } else {
            $names = $chosen['action']['fields'] ?? null;
            $labels = array_values(array_map(static fn (array $f): string => $f['label'], array_filter($fields, static fn (array $f): bool => $names === null || in_array($f['name'], $names, true))));
            $state = $notify['to'] === [] ? 'no-recipients'
                : ($notify['used'] >= $notify['perHour'] ? ($notify['on'] ? 'held' : 'limit') : ($notify['on'] && $notify['waiting'] > 0 ? 'together' : 'would'));
            $mail = ['by' => 'rule', 'rule' => $chosen['rule']['label'], 'subject' => $notify['prefix'] . $chosen['action']['subject'], 'on' => $notify['on'], 'to' => $notify['to'], 'content' => $notify['content'], 'fields' => $notify['content'] ? $labels : [], 'state' => $state]
                + (isset($chosen['rule']['plugin']['name']) ? ['plugin' => $chosen['rule']['plugin']['name']] : []);
        }
        return [200, ['ok' => true, 'form' => $form, 'rules' => $results, 'mail' => $mail]];
    }

    /**
     * Runs $change holding the site's own lock (the data folder's .admin.lock, as SiteAdmin): one
     * change of its files at a time; a second waits, then finds the hash changed.
     */
    private function locked(\Closure $change): array
    {
        $own = @fopen($this->dataDir . '/.admin.lock', 'c');
        if ($own === false || !flock($own, LOCK_EX)) {
            throw new \RuntimeException('cannot hold the site\'s lock');
        }
        try {
            return $change();
        } finally {
            flock($own, LOCK_UN);
            fclose($own);
        }
    }
}
