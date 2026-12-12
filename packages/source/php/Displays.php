<?php
// Display templates (表示の形 in the screens; docs/design/display-templates.md): how a plugin writes each
// thing of a data type in a list. A display's definition is source like a part's (nocode-plugins.md
// §2.4), whose slots a thing's fields fill: a heading or a paragraph takes a field's words, a picture an
// image, a button an address. Filling copies the definition, puts each field in its slot with the edit
// operations (so what may stand where and the attributes' types are checked as for an edit), takes out
// the slots whose field is empty, moves the headings to the list's level and takes the slot attributes
// off; the renderer then writes it as any source (its escaping and its check of addresses).
// Behaviour must match js/displays.mjs; both are checked against ../fixtures/displays.json.

declare(strict_types=1);

namespace WebGenEngine\Source;

require_once __DIR__ . '/SourceFormat.php';

final class DisplayError extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly ?int $sourceLine,
        public readonly ?int $sourceColumn,
        string $message,
    ) {
        parent::__construct($errorCode . ($sourceLine === null ? '' : " ({$sourceLine}:{$sourceColumn})") . ' ' . $message);
    }
}

final class Displays
{
    private const SLOT = 'slot';
    /**
     * The parts a display may hold (display-templates.md §6.1), named one by one: a part the schema
     * gains later may not stand in one until it is named here.
     */
    private const ALLOWED = ['Stack', 'Grid', 'Heading', 'Text', 'Button', 'Image', 'Divider', 'Quote', 'List', 'ListItem', 'Link', 'Strong', 'Em', 'Small', 'Color', 'Mark', 'Underline', 'Br'];
    /** The fields each kind of slot takes (§2.2). */
    private const TAKES = [
        'Heading' => ['text', 'choice', 'int', 'longtext'],
        'Text' => ['text', 'choice', 'int', 'longtext'],
        'Image' => ['image'],
        'Button' => ['url'],
    ];
    /** At most this many parts in a definition: it is written once for each thing (§6.4). */
    public const DISPLAY_PARTS = 50;
    /** A picture the editor sent, as a page one folder down names it (data.md §2): a plugin's own and a thing's. */
    private const MEDIA = '#^\.\./media/[0-9a-f]{16}\.(?:jpg|png|gif|webp)$#D';
    /** A stand-in picture (patterns.md §4), only where a thing's picture replaces it. */
    private const SAMPLE = '#^sample/[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$#D';
    private const ADDRESS = '#^https?://[^\s"<>]+$#Di';
    /** Spaces at the ends, ASCII's only (as the JS trims them). */
    private const SPACES = " \t\n\r\f\v";
    private const WORDS = [
        'Section' => 'セクション', 'Embed' => '埋め込み', 'Html' => 'HTML', 'Collection' => 'データの一覧', 'Part' => '共通パーツ', 'Fill' => '共通パーツの差し込み', 'Form' => 'フォーム', 'Field' => 'フォームの欄', 'Submit' => '送信ボタン',
        'Details' => '折りたたみ', 'Table' => '表', 'Row' => '表の行', 'HeaderCell' => '表の見出し', 'Cell' => '表のセル', 'Nav' => 'メニュー', 'NavLink' => 'メニューのリンク', 'LangSwitch' => '言語の切り替え',
        'BlogLink' => 'ブログへのリンク', 'SkipLink' => '本文へのリンク', 'Aside' => '横の欄', 'RecentPosts' => '最近の記事', 'TermList' => 'カテゴリー・タグの一覧',
        'Content' => '本文', 'PostTitle' => '記事のタイトル', 'PostDate' => '日付', 'PostTerms' => 'カテゴリー・タグ', 'PostPager' => '前後の記事', 'ListTitle' => '一覧の見出し', 'PostList' => '記事一覧',
    ];

    public function __construct(private readonly SourceFormat $format)
    {
    }

    /**
     * Where a node starts in the source its document was read from, counted as the parser counts
     * (source-format.md §2, §11): [line, column], or [null, null] for a document edited since or not read.
     *
     * @return array{0:?int,1:?int}
     */
    private static function placeOf(Document $doc, ?Node $node): array
    {
        if ($doc->childrenDirty || $node === null || $node->span === null) {
            return [null, null];
        }
        $src = $doc->source;
        $offset = $node->span[0];
        $bom = str_starts_with($src, "\xEF\xBB\xBF") ? 3 : 0;
        $line = 1;
        $lineStart = $bom;
        for ($i = $bom; $i < $offset; $i++) {
            if ($src[$i] === "\n") {
                $line++;
                $lineStart = $i + 1;
            }
        }
        $column = 1;
        for ($i = $lineStart; $i < $offset; $i++) {
            if ((ord($src[$i]) & 0xC0) !== 0x80) {
                $column++;
            }
        }
        return [$line, $column];
    }

    /** @return array{code:string,line:?int,column:?int,message:string} */
    private static function problem(Document $doc, ?Node $node, string $code, string $message): array
    {
        [$line, $column] = $node === null ? ($doc->childrenDirty ? [null, null] : [1, 1]) : self::placeOf($doc, $node);
        return ['code' => $code, 'line' => $line, 'column' => $column, 'message' => $message];
    }

    private static function copyOf(Node $n): Node
    {
        $c = new Node($n->type);
        $c->props = $n->props;
        $c->value = $n->value;
        $c->raw = $n->raw;
        if ($n->children !== null) {
            $c->children = array_map(self::copyOf(...), $n->children);
        }
        return $c;
    }

    /** A node as the edit operations take it (source-format.md §10), attributes as an array. */
    private static function plain(Node $n): array
    {
        if ($n->type === 'text' || $n->type === 'comment') {
            return ['type' => $n->type, 'value' => $n->value];
        }
        $out = ['type' => $n->type, 'props' => $n->props];
        if ($n->children !== null) {
            $out['children'] = array_map(self::plain(...), $n->children);
        }
        if ($n->raw !== null) {
            $out['raw'] = $n->raw;
        }
        return $out;
    }

    /** A value of a thing as words: a string as it is, an integer in figures; anything else is none. */
    private static function wordsOf(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        return is_int($value) ? (string) $value : '';
    }

    /** Words as a paragraph's inline parts: each line break (CRLF, CR or LF) a Br. */
    private static function inlineOf(string $words): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $words) ?: [] as $i => $line) {
            if ($i > 0) {
                $out[] = ['type' => 'Br', 'props' => []];
            }
            if ($line !== '') {
                $out[] = ['type' => 'text', 'value' => $line];
            }
        }
        return $out;
    }

    /**
     * The rules of a display's definition (display-templates.md §2, §6): the first problem in the order
     * of the source, or null. $fields names each slot's field (slot → field). $declaration, the data
     * type's fields by name (['type' => …] as types.json has them), is checked when given: when the
     * plugin declares the type itself (read), and when a list uses it (§2.3); null leaves it.
     *
     * @return array{code:string,line:?int,column:?int,message:string}|null
     */
    public function displayProblem(Document $def, mixed $fields, ?array $declaration = null): ?array
    {
        $any = false;
        foreach ($def->children as $c) {
            $any = $any || $c->type !== 'comment';
        }
        if (!$any) {
            return self::problem($def, null, 'display-empty', '表示の形に部品がありません。部品を 1 つ以上置いてください');
        }
        $run = (object) ['slots' => [], 'parts' => 0, 'found' => null];
        self::walk($def, $def->children, $run);
        if ($run->found !== null) {
            return $run->found;
        }
        if ($run->parts > self::DISPLAY_PARTS) {
            return self::problem($def, null, 'display-too-large', '表示の形の部品が多すぎます。' . self::DISPLAY_PARTS . ' 個までにしてください（件の数だけ繰り返して書くため）');
        }
        $given = is_array($fields) && !array_is_list($fields) || $fields === [] ? array_map('strval', array_keys($fields)) : null;
        $named = $given !== null;
        foreach ($given ?? [] as $k) {
            $named = $named && is_string($fields[$k]) && $fields[$k] !== '';
        }
        if (!$named) {
            return self::problem($def, null, 'display-fields', 'fields は、差し込み口の名前 → 欄の名前の組で書いてください');
        }
        foreach ($run->slots as $s) {
            if (!in_array($s['name'], $given, true)) {
                return self::problem($def, $s['node'], 'display-fields', "差し込み口「{$s['name']}」に当てる欄が fields にありません");
            }
        }
        $slotNames = array_column($run->slots, 'name');
        foreach ($given as $k) {
            if (!in_array($k, $slotNames, true)) {
                return self::problem($def, null, 'display-fields', "fields の「{$k}」は、定義に無い差し込み口です");
            }
        }
        if ($declaration === null) {
            return null;
        }
        foreach ($run->slots as $s) {
            $field = $fields[$s['name']];
            $decl = array_key_exists($field, $declaration) ? $declaration[$field] : null;
            if (!is_array($decl)) {
                return self::problem($def, $s['node'], 'display-field-missing', "差し込み口「{$s['name']}」に当てる欄「{$field}」が、データの種類にありません");
            }
            if (!in_array($decl['type'] ?? null, self::TAKES[$s['node']->type] ?? [], true)) {
                $kind = is_string($decl['type'] ?? null) ? $decl['type'] : '?';
                return self::problem($def, $s['node'], 'display-field-kind', "差し込み口「{$s['name']}」（{$s['node']->type}）には、欄「{$field}」（{$kind}）を当てられません。見出しと文章には文字・選択肢・数・長い文字、画像には画像、ボタンにはアドレスの欄を当ててください");
            }
        }
        return null;
    }

    /** @param Node[] $list */
    private static function walk(Document $def, array $list, \stdClass $run): void
    {
        foreach ($list as $n) {
            if ($run->found !== null) {
                return;
            }
            if ($n->type === 'text' || $n->type === 'comment') {
                continue;
            }
            $run->parts++;
            if (!in_array($n->type, self::ALLOWED, true)) {
                $run->found = self::problem($def, $n, 'display-part', '表示の形には「' . (self::WORDS[$n->type] ?? $n->type) . "」（{$n->type}）は置けません。置けるのは、枠（Stack・Grid）、見出し・文章・ボタン・画像・区切り線・引用・リスト、文の中の飾りとリンクだけです");
                return;
            }
            if ($n->type === 'Heading' && ($n->props['level'] ?? null) === '1') {
                $run->found = self::problem($def, $n, 'display-heading1', '表示の形に見出し 1 は置けません。見出し 2〜6 を使ってください');
                return;
            }
            $slot = array_key_exists(self::SLOT, $n->props) ? $n->props[self::SLOT] : null;
            if ($n->type === 'Image') {
                $src = $n->props['src'] ?? '';
                if (preg_match(self::MEDIA, $src) !== 1 && !($slot !== null && preg_match(self::SAMPLE, $src) === 1)) {
                    $run->found = self::problem($def, $n, 'display-image', $slot === null
                        ? '表示の形の画像は、プラグインの media/ の画像（../media/…）だけにしてください。外のアドレスの画像と、仮の画像（sample/…）は置けません'
                        : '表示の形の画像の差し込み口には、プラグインの media/ の画像か、仮の画像（sample/…）を書いてください。外のアドレスの画像は置けません');
                    return;
                }
            }
            if ($slot !== null) {
                if (in_array($slot, array_column($run->slots, 'name'), true)) {
                    $run->found = self::problem($def, $n, 'display-slot-twice', "「{$slot}」が 2 回使われています。差し込み口の名前は、それぞれ別にしてください");
                    return;
                }
                $run->slots[] = ['name' => $slot, 'node' => $n];
            }
            if ($n->children !== null) {
                self::walk($def, $n->children, $run);
            }
        }
    }

    /**
     * One thing written with a display (§2.2, §5): a new document, the definition with each slot filled
     * from $item (field name → value) or taken out when the field is empty, the headings moved so that
     * the first is at $titleLevel (the level of the things' titles in the list: 2–6) and the others as
     * far, at most 6, and no slot attribute left. A button's words are the thing's $title and its own,
     * as a card's are (data.md §4.1). A picture takes only an uploaded one (../media/…) and an address
     * only http(s): anything else is as an empty field. Throws DisplayError when the definition breaks
     * the rules (displayProblem with the declaration).
     */
    public function fillDisplay(Document $def, mixed $fields, array $item, array $declaration, int $titleLevel = 2, string $title = ''): Document
    {
        $bad = $this->displayProblem($def, $fields, $declaration);
        if ($bad !== null) {
            throw new DisplayError($bad['code'], $bad['line'], $bad['column'], $bad['message']);
        }
        if ($titleLevel < 2 || $titleLevel > 6) {
            throw new \InvalidArgumentException('titleLevel: 2 to 6');
        }
        $scratch = new Document('', "\n");
        $scratch->children = array_map(self::copyOf(...), $def->children);
        $slots = [];
        $headings = [];
        self::find($scratch->children, [], $slots, $headings);
        $at = static function (array $path) use ($scratch): Node {
            $n = $scratch;
            foreach ($path as $i) {
                $n = $n->children[$i];
            }
            return $n;
        };
        // The headings moved first (their paths change once empty slots are taken out).
        $levels = array_map(static fn (array $p): int => (int) $at($p)->props['level'], $headings);
        if ($levels !== []) {
            $by = $titleLevel - min($levels);
            foreach ($headings as $i => $p) {
                $this->format->setProp($scratch, $p, 'level', (string) min(6, max(2, $levels[$i] + $by)));
            }
        }
        $gone = [];
        foreach ($slots as $s) {
            $field = $fields[$s['name']];
            $words = self::wordsOf(array_key_exists($field, $item) ? $item[$field] : null);
            if ($s['type'] === 'Image') {
                if (preg_match(self::MEDIA, $words) !== 1) {
                    $gone[] = $s['path'];
                } else {
                    $this->format->setProp($scratch, $s['path'], 'src', $words);
                    $this->format->setProp($scratch, $s['path'], 'alt', '');
                }
            } elseif ($s['type'] === 'Button') {
                if (preg_match(self::ADDRESS, $words) !== 1) {
                    $gone[] = $s['path'];
                } else {
                    $this->format->setProp($scratch, $s['path'], 'href', $words);
                    $own = array_map(self::plain(...), $at($s['path'])->children);
                    $name = trim($title, self::SPACES);
                    if ($name !== '') {
                        $this->format->setInline($scratch, $s['path'], [['type' => 'text', 'value' => $name . ' '], ...$own]);
                    }
                }
            } elseif (trim($words, self::SPACES) === '') {
                $gone[] = $s['path'];
            } else {
                $this->format->setInline($scratch, $s['path'], self::inlineOf($words));
            }
        }
        // Taken out last first, so that the paths before stay where they were.
        usort($gone, static function (array $a, array $b): int {
            for ($i = 0; $i < min(count($a), count($b)); $i++) {
                if ($a[$i] !== $b[$i]) {
                    return $b[$i] - $a[$i];
                }
            }
            return count($b) - count($a);
        });
        foreach ($gone as $p) {
            $this->format->remove($scratch, $p);
        }
        foreach ($scratch->children as $n) {
            self::strip($n);
        }
        $out = new Document('', "\n");
        $out->children = $scratch->children;
        return $this->format->parse($this->format->serializeCanonical($out));
    }

    /**
     * @param Node[] $list
     * @param list<array{name:string,type:string,path:list<int>}> $slots
     * @param list<list<int>> $headings
     */
    private static function find(array $list, array $path, array &$slots, array &$headings): void
    {
        foreach ($list as $i => $n) {
            if ($n->type === 'text' || $n->type === 'comment') {
                continue;
            }
            $here = [...$path, $i];
            if ($n->type === 'Heading') {
                $headings[] = $here;
            }
            if (array_key_exists(self::SLOT, $n->props)) {
                $slots[] = ['name' => $n->props[self::SLOT], 'type' => $n->type, 'path' => $here];
            }
            if ($n->children !== null) {
                self::find($n->children, $here, $slots, $headings);
            }
        }
    }

    private static function strip(Node $n): void
    {
        if ($n->type === 'text' || $n->type === 'comment') {
            return;
        }
        unset($n->props[self::SLOT]);
        foreach ($n->children ?? [] as $c) {
            self::strip($c);
        }
    }
}
