<?php
// Parts (共通パーツ in the screens): a page refers to a part by <Part name="…"> and gives what it
// changes in the part's slots by <Fill slot="…">; a part's definition marks its slots with slot="…".
// Expanding puts a copy of the definition in place of each Part, applies the Fills with the edit
// operations, and takes the slot attributes off (source-format.md §13, nocode-plugins.md §2.3–§2.5).
// Behaviour must match js/parts.mjs; both are checked against ../fixtures/parts.json.

declare(strict_types=1);

namespace WebGenEngine\Source;

require_once __DIR__ . '/SourceFormat.php';

final class PartError extends \RuntimeException
{
    /** @param array{word: string, with: array<string, mixed>} $words why, as a key and what fills it (Messages::said()); the message is that said */
    public function __construct(
        public readonly string $errorCode,
        public readonly string $part,
        public readonly ?string $slot,
        public readonly ?int $sourceLine,
        public readonly ?int $sourceColumn,
        public readonly array $words,
    ) {
        parent::__construct($errorCode . ($sourceLine === null ? '' : " ({$sourceLine}:{$sourceColumn})") . ' ' . Messages::text($words));
    }
}

final class Parts
{
    private const PART = 'Part';
    private const FILL = 'Fill';
    private const SLOT = 'slot';
    /** A definition holds no form (its address and ids are a page's own; nocode-plugins.md §2.4). */
    private const FORM_PARTS = ['Form', 'Field', 'Submit'];

    /** @var array{bytes:int,nodes:int,depth:int} */
    private array $limits;
    /** @var list<string> the attributes a Fill puts on its slot, in the schema's order (src, alt, href) */
    private array $fillAttrs = [];
    /** For the tests only: how many documents with a Part expand() was given in this process (a count, nothing else). */
    public static int $expanded = 0;

    public function __construct(private readonly SourceFormat $format)
    {
        $schema = $format->schema();
        $this->limits = $schema['limits'];
        foreach ($schema['components'] as $c) {
            if ($c['name'] === self::FILL) {
                foreach ($c['attributes'] as $a) {
                    if ($a['name'] !== self::SLOT) {
                        $this->fillAttrs[] = $a['name'];
                    }
                }
            }
        }
    }

    /** @return array{word: string, with: array<string, mixed>} */
    private function tooMany(string $name): array
    {
        return Messages::said('source-errors.part.too-many', ['part' => $name, 'nodes' => number_format($this->limits['nodes'])]);
    }

    private function tooDeep(string $name): array
    {
        return Messages::said('source-errors.part.too-deep', ['part' => $name, 'depth' => $this->limits['depth']]);
    }

    private function tooLarge(string $name): array
    {
        return Messages::said('source-errors.part.too-large', ['part' => $name, 'bytes' => number_format($this->limits['bytes'])]);
    }

    /** Why a Fill does not fit, in words rather than the edit's code. */
    private static function misfit(string $name, string $slot, string $code): array
    {
        return $code === 'E_UNKNOWN_ATTRIBUTE'
            ? Messages::said('source-errors.part.fill-attribute', ['part' => $name, 'slot' => $slot])
            : Messages::said('source-errors.part.fill-content', ['part' => $name, 'slot' => $slot]);
    }

    /**
     * Where a node starts in the source its document was read from, counted as the parser counts
     * (source-format.md §2, §11): [line, column], or [null, null] for a document that was edited
     * since, and for a node that was not read.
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

    /** A copy of a node and what is below it: its type, attributes, words and Html, nothing of where it was read. */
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

    /**
     * What a node and those below it weigh against the page's limits (source-format.md §12): elements
     * and comments, the bytes of their words, attribute values, Html and comments, and the levels it makes.
     *
     * @return array{0:int,1:int,2:int}
     */
    private static function measure(Node $n): array
    {
        if ($n->type === 'text') {
            return [0, strlen((string) $n->value), 0];
        }
        if ($n->type === 'comment') {
            return [1, strlen((string) $n->value), 0];
        }
        $nodes = 1;
        $bytes = $n->raw === null ? 0 : strlen($n->raw);
        $height = 0;
        foreach ($n->props as $v) {
            $bytes += strlen($v);
        }
        foreach ($n->children ?? [] as $c) {
            [$cn, $cb, $ch] = self::measure($c);
            $nodes += $cn;
            $bytes += $cb;
            $height = max($height, $ch);
        }
        return [$nodes, $bytes, $height + 1];
    }

    /** @param Node[] $list */
    private static function hasPart(array $list): bool
    {
        foreach ($list as $c) {
            if ($c->type === self::PART || ($c->type !== 'text' && $c->children !== null && self::hasPart($c->children))) {
                return true;
            }
        }
        return false;
    }

    /** @return array{code:string,line:?int,column:?int,words:array{word: string, with: array<string, mixed>}} as Messages::told() takes it */
    private static function problem(Document $doc, ?Node $node, string $code, array $words): array
    {
        [$line, $column] = $node === null ? ($doc->childrenDirty ? [null, null] : [1, 1]) : self::placeOf($doc, $node);
        return ['code' => $code, 'line' => $line, 'column' => $column, 'words' => $words];
    }

    /**
     * The rules of a part's definition (nocode-plugins.md §2.4): the first problem in the order of the
     * source, or null. The server checks them when a part is saved; expanding checks them again.
     *
     * @return array{code:string,line:?int,column:?int,message:string}|null
     */
    public function definitionProblem(Document $def): ?array
    {
        return Messages::told(self::definitionFault($def));
    }

    /** definitionProblem() with its words not said yet (problem()). */
    private static function definitionFault(Document $def): ?array
    {
        $any = false;
        foreach ($def->children as $c) {
            $any = $any || $c->type !== 'comment';
        }
        if (!$any) {
            return self::problem($def, null, 'part-empty', Messages::said('source-errors.part.empty'));
        }
        $seen = [];
        return self::definitionWalk($def, $def->children, $seen);
    }

    /** @param array<string, true> $seen the slots met so far */
    private static function definitionWalk(Document $def, array $list, array &$seen): ?array
    {
        foreach ($list as $n) {
            if ($n->type === 'text' || $n->type === 'comment') {
                continue;
            }
            if ($n->type === self::PART) {
                return self::problem($def, $n, 'part-nested', Messages::said('source-errors.part.nested'));
            }
            if (in_array($n->type, self::FORM_PARTS, true)) {
                return self::problem($def, $n, 'part-form', Messages::said('source-errors.part.form'));
            }
            if ($n->type === 'Heading' && ($n->props['level'] ?? null) === '1') {
                return self::problem($def, $n, 'part-heading1', Messages::said('source-errors.part.heading1'));
            }
            if (isset($n->props[self::SLOT])) {
                $slot = $n->props[self::SLOT];
                if (isset($seen[$slot])) {
                    return self::problem($def, $n, 'part-slot-twice', Messages::said('source-errors.part.slot-twice', ['slot' => $slot]));
                }
                $seen[$slot] = true;
            }
            if ($n->children !== null) {
                $found = self::definitionWalk($def, $n->children, $seen);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * A page (or a post, a header, a footer) whose source marks a slot (slot="…" on a heading, a
     * paragraph, a button or a picture; a Fill's own slot names the one it fills): the first such
     * part, or null. A slot is a definition's; the server refuses it on a page when saving
     * (nocode-plugins.md §2.4).
     *
     * @return array{code:string,line:?int,column:?int,message:string}|null
     */
    public function pageProblem(Document $doc): ?array
    {
        return Messages::told(self::pageWalk($doc, $doc->children));
    }

    private static function pageWalk(Document $doc, array $list): ?array
    {
        foreach ($list as $n) {
            if ($n->type === 'text' || $n->type === 'comment' || $n->type === self::FILL) {
                continue;
            }
            if (isset($n->props[self::SLOT])) {
                return self::problem($doc, $n, 'part-slot', Messages::said('source-errors.part.slot'));
            }
            if ($n->children !== null) {
                $found = self::pageWalk($doc, $n->children);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * The names of the parts a page uses, each once, in the order of the source.
     *
     * @return list<string>
     */
    public function partNames(Document $doc): array
    {
        $names = [];
        self::namesIn($doc->children, $names);
        return $names;
    }

    /** @param list<string> $names */
    private static function namesIn(array $list, array &$names): void
    {
        foreach ($list as $n) {
            if ($n->type === self::PART) {
                if (!in_array($n->props['name'], $names, true)) {
                    $names[] = $n->props['name'];
                }
            } elseif ($n->type !== 'text' && $n->type !== 'comment' && $n->children !== null) {
                self::namesIn($n->children, $names);
            }
        }
    }

    /**
     * The page with each Part expanded, and the Html blocks that came from parts (by spl_object_id;
     * the renderer writes them sanitized whoever wrote the page). $parts names each part's definition
     * (a document as read). $lenient (a page written again after its part changed) keeps a slot's own
     * content where a Fill does not fit it instead of refusing; $notices, a list, receives the Fills
     * not used and, when lenient, those that did not fit. A page without a Part is given back as it is.
     *
     * @param array<string, Document> $parts
     * @param list<array{code:string,part:string,slot:?string,line:?int,column:?int,message:string}>|null $notices
     * @return array{0:Document,1:array<int,true>}
     */
    public function expand(Document $doc, array $parts, bool $lenient = false, ?array &$notices = null): array
    {
        if (!self::hasPart($doc->children)) {
            return [$doc, []];
        }
        self::$expanded++;
        $run = (object) ['doc' => $doc, 'parts' => $parts, 'lenient' => $lenient, 'notices' => [], 'nodes' => 0, 'bytes' => 0, 'checked' => [], 'raws' => []];
        try {
            // The page's own elements, comments and bytes, without its Parts: each Part adds its expansion.
            self::own($run, $doc->children);
            $children = $this->build($run, $doc->children, 1);
        } finally {
            if ($notices !== null) {
                array_push($notices, ...$run->notices);
            }
        }
        $out = new Document('', $doc->newline);
        $out->children = $children;
        $out->nodeCount = $run->nodes;
        // Nothing of it was read from a source: it is written in the canonical form.
        $out->childrenDirty = true;
        $out->origCount = 0;
        return [$out, $run->raws];
    }

    /**
     * The page with each Part expanded (expand without the Html it came with).
     *
     * @param array<string, Document> $parts
     */
    public function expandParts(Document $doc, array $parts, bool $lenient = false, ?array &$notices = null): Document
    {
        return $this->expand($doc, $parts, $lenient, $notices)[0];
    }

    private static function own(\stdClass $run, array $list): void
    {
        foreach ($list as $n) {
            if ($n->type === self::PART) {
                continue;
            }
            if ($n->type === 'text' || $n->type === 'comment' || $n->children === null) {
                [$nodes, $bytes] = self::measure($n);
                $run->nodes += $nodes;
                $run->bytes += $bytes;
                continue;
            }
            $run->nodes++;
            foreach ($n->props as $v) {
                $run->bytes += strlen($v);
            }
            self::own($run, $n->children);
        }
    }

    /** @return Node[] */
    private function build(\stdClass $run, array $list, int $level): array
    {
        $out = [];
        foreach ($list as $n) {
            if ($n->type === self::PART) {
                array_push($out, ...$this->expandOne($run, $n, $level));
            } elseif ($n->type === 'text' || $n->type === 'comment' || $n->children === null) {
                $out[] = self::copyOf($n);
            } else {
                $c = new Node($n->type);
                $c->props = $n->props;
                $c->children = $this->build($run, $n->children, $level + 1);
                $out[] = $c;
            }
        }
        return $out;
    }

    private static function fail(\stdClass $run, string $code, string $part, ?string $slot, ?Node $node, array $words): never
    {
        [$line, $column] = self::placeOf($run->doc, $node);
        throw new PartError($code, $part, $slot, $line, $column, $words);
    }

    private static function note(\stdClass $run, string $code, string $part, ?string $slot, Node $node, array $words): void
    {
        [$line, $column] = self::placeOf($run->doc, $node);
        $run->notices[] = Messages::told(['code' => $code, 'part' => $part, 'slot' => $slot, 'line' => $line, 'column' => $column, 'words' => $words]);
    }

    /** @param array<string, list<int>> $slots each slot's path in the copy, the first of each name */
    private static function findSlots(array $list, array $path, array &$slots): void
    {
        foreach ($list as $i => $n) {
            if ($n->type === 'text' || $n->type === 'comment') {
                continue;
            }
            $here = [...$path, $i];
            if (isset($n->props[self::SLOT]) && !array_key_exists($n->props[self::SLOT], $slots)) {
                $slots[$n->props[self::SLOT]] = $here;
            }
            if ($n->children !== null) {
                self::findSlots($n->children, $here, $slots);
            }
        }
    }

    /** The slots are the definition's: none goes on the page. Html from a part is noted for the renderer. */
    private static function strip(\stdClass $run, Node $n): void
    {
        if ($n->type === 'text' || $n->type === 'comment') {
            return;
        }
        unset($n->props[self::SLOT]);
        if ($n->raw !== null) {
            $run->raws[spl_object_id($n)] = true;
        }
        foreach ($n->children ?? [] as $c) {
            self::strip($run, $c);
        }
    }

    /** @return Node[] the expansion of one Part, at its level */
    private function expandOne(\stdClass $run, Node $part, int $level): array
    {
        $name = $part->props['name'];
        if (!array_key_exists($name, $run->parts)) {
            self::fail($run, 'part-missing', $name, null, $part, Messages::said('source-errors.part.missing', ['part' => $name]));
        }
        $def = $run->parts[$name];
        if (!$def instanceof Document) {
            throw new \InvalidArgumentException("parts.{$name}: a document");
        }
        if (!array_key_exists($name, $run->checked)) {
            $run->checked[$name] = self::definitionFault($def);
        }
        $bad = $run->checked[$name];
        if ($bad !== null) {
            self::fail($run, $bad['code'], $name, null, $part, Messages::said('source-errors.part.refused', ['part' => $name, 'why' => $bad['words']]));
        }

        // A copy of the definition, in a document of its own, where the edit operations apply the
        // Fills: what may stand where, the excludes and the attributes' types are checked as for an edit.
        $scratch = new Document('', "\n");
        $scratch->children = array_map(self::copyOf(...), $def->children);
        $slots = [];
        self::findSlots($scratch->children, [], $slots);
        foreach ($part->children as $fill) {
            if ($fill->type !== self::FILL) {
                continue;
            }
            $slot = $fill->props[self::SLOT];
            if (!array_key_exists($slot, $slots)) {
                self::note($run, 'part-unused', $name, $slot, $fill, Messages::said('source-errors.part.unused', ['part' => $name, 'slot' => $slot]));
                continue;
            }
            $path = $slots[$slot];
            $target = $scratch;
            foreach ($path as $i) {
                $target = $target->children[$i];
            }
            $beforeProps = $target->props;
            $beforeChildren = $target->children;
            try {
                foreach ($this->fillAttrs as $a) {
                    if (array_key_exists($a, $fill->props)) {
                        $this->format->setProp($scratch, $path, $a, $fill->props[$a]);
                    }
                }
                if ($fill->children !== []) {
                    $this->format->setInline($scratch, $path, array_map(self::plain(...), $fill->children));
                }
            } catch (EditError $e) {
                if ($e->errorCode === 'E_TOO_MANY' || $e->errorCode === 'E_TOO_DEEP') {
                    self::fail($run, 'part-too-large', $name, $slot, $part, $e->errorCode === 'E_TOO_MANY' ? $this->tooMany($name) : $this->tooDeep($name));
                }
                $words = self::misfit($name, $slot, $e->errorCode);
                if (!$run->lenient) {
                    self::fail($run, 'part-fill', $name, $slot, $fill, $words);
                }
                $target->props = $beforeProps;
                $target->children = $beforeChildren;
                $scratch->nodeCount = null;
                self::note($run, 'part-fill', $name, $slot, $fill, $words);
            }
        }

        $nodes = 0;
        $bytes = 0;
        $height = 0;
        foreach ($scratch->children as $n) {
            self::strip($run, $n);
            [$cn, $cb, $ch] = self::measure($n);
            $nodes += $cn;
            $bytes += $cb;
            $height = max($height, $ch);
        }
        // The expansion stands where the Part stood, at its level (source-format.md §13.4).
        $run->nodes += $nodes;
        $run->bytes += $bytes;
        if ($run->nodes > $this->limits['nodes']) {
            self::fail($run, 'part-too-large', $name, null, $part, $this->tooMany($name));
        }
        if ($level - 1 + $height > $this->limits['depth']) {
            self::fail($run, 'part-too-large', $name, null, $part, $this->tooDeep($name));
        }
        if ($run->bytes > $this->limits['bytes']) {
            self::fail($run, 'part-too-large', $name, null, $part, $this->tooLarge($name));
        }
        return $scratch->children;
    }
}
