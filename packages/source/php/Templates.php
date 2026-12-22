<?php
// Layouts (レイアウト in the screens; templates in classic-theme-import.md §3.7): the frame of each kind of
// page of a site (a post, the list of posts, a page, the top page) written in the source format, with
// <Content /> where the page itself goes and the blog's parts (its date, its categories, the list of
// posts) where the server writes them. Expanding puts a copy of the page's top-level parts in place of
// the Content; the site's parts are expanded after it (Parts.php), and then the page is written.
// Which parts belong in which layout is checked when a source is saved (templateProblem), not by the
// parser, which knows nothing of what is being read (source-format.md §14, rendering.md §7.21).
// Behaviour must match js/templates.mjs; both are checked against ../fixtures/templates.json.

declare(strict_types=1);

namespace WebGenEngine\Source;

require_once __DIR__ . '/SourceFormat.php';

final class TemplateError extends \RuntimeException
{
    /** @param array{word: string, with: array<string, mixed>} $words why, as a key and what fills it (Messages::said()); the message is that said */
    public function __construct(
        public readonly string $errorCode,
        public readonly ?int $sourceLine,
        public readonly ?int $sourceColumn,
        public readonly array $words,
    ) {
        parent::__construct($errorCode . ($sourceLine === null ? '' : " ({$sourceLine}:{$sourceColumn})") . ' ' . Messages::text($words));
    }
}

final class Templates
{
    /** The words of the kinds of layout (schema.json's "layouts"), for the messages. */
    private const KIND_NAMES = [
        'post' => 'source-errors.layout-kind.post', 'posts' => 'source-errors.layout-kind.posts', 'page' => 'source-errors.layout-kind.page', 'front' => 'source-errors.layout-kind.front',
    ];
    /** The words of the parts that belong in layouts, for the messages. */
    private const PART_NAMES = [
        'Content' => 'source-errors.layout-part.content', 'PostTitle' => 'source-errors.layout-part.post-title', 'PostDate' => 'source-errors.layout-part.post-date', 'PostTerms' => 'source-errors.layout-part.post-terms',
        'PostPager' => 'source-errors.layout-part.post-pager', 'ListTitle' => 'source-errors.layout-part.list-title', 'PostList' => 'source-errors.layout-part.post-list',
    ];
    /** A layout holds no form (its address and ids are a page's own; forms.md §2), as a part does not. */
    private const FORM_PARTS = ['Form', 'Field', 'Submit'];

    /** @var array{bytes:int,nodes:int,depth:int} */
    private array $limits;
    /** @var list<string> */
    private array $kinds;
    /** @var array<string, array{kinds:list<string>,once:bool}> the parts that belong in layouts only, in the schema's order */
    private array $placed = [];
    /** The part the page goes in place of (render.content). */
    private string $content = '';

    public function __construct(SourceFormat $format)
    {
        $schema = $format->schema();
        $this->limits = $schema['limits'];
        $this->kinds = $schema['layouts'];
        foreach ($schema['components'] as $c) {
            if (isset($c['layout'])) {
                $this->placed[$c['name']] = ['kinds' => $c['layout']['kinds'], 'once' => ($c['layout']['once'] ?? false) === true];
            }
            if ($c['render']['content'] ?? false) {
                $this->content = $c['name'];
            }
        }
    }

    /** @return string|array{word: string, with: array<string, mixed>} */
    private static function word(string $name): string|array
    {
        return isset(self::PART_NAMES[$name]) ? Messages::said(self::PART_NAMES[$name]) : $name;
    }

    /** @return string|array{word: string, with: array<string, mixed>} */
    private static function kindWord(string $kind): string|array
    {
        return isset(self::KIND_NAMES[$kind]) ? Messages::said(self::KIND_NAMES[$kind]) : $kind;
    }

    /**
     * @param list<string> $kinds
     * @return string|array{word: string, with: array<string, mixed>}
     */
    private static function kindWords(array $kinds): string|array
    {
        return Messages::listed(array_map(self::kindWord(...), $kinds));
    }

    /**
     * Where a node starts in the source its document was read from, counted as the parser counts
     * (source-format.md §2, §11): [line, column], or [null, null] for a document edited since, and for
     * a node that was not read. As Parts.php counts it.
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

    /** @return array{code:string,line:?int,column:?int,words:array{word: string, with: array<string, mixed>}} as Messages::told() takes it */
    private static function problem(Document $doc, ?Node $node, string $code, array $words): array
    {
        [$line, $column] = $node === null ? ($doc->childrenDirty ? [null, null] : [1, 1]) : self::placeOf($doc, $node);
        return ['code' => $code, 'line' => $line, 'column' => $column, 'words' => $words];
    }

    /**
     * Where a source breaks the rules of the layouts' parts (classic-theme-import.md §3.7.2), the server
     * asks when it is saved: the first problem in the order of the source, or null. $kind names the kind
     * of layout the source is (one of schema.json's "layouts"), or is null for any other source (a page,
     * a post, a header or footer, a part's definition).
     *
     * @return array{code:string,line:?int,column:?int,message:string}|null
     */
    public function templateProblem(Document $doc, ?string $kind): ?array
    {
        if ($kind !== null && !in_array($kind, $this->kinds, true)) {
            throw new \InvalidArgumentException('kind: one of ' . implode(', ', $this->kinds) . ', or null');
        }
        return Messages::told($this->check($doc, $kind, false));
    }

    /** $expanding keeps to the rules that hold whatever the kind (expandTemplate). Its words are not said yet (problem()). */
    private function check(Document $doc, ?string $kind, bool $expanding): ?array
    {
        $layout = $kind !== null || $expanding;
        if ($layout) {
            $any = false;
            foreach ($doc->children as $c) {
                $any = $any || $c->type !== 'comment';
            }
            if (!$any) {
                return self::problem($doc, null, 'template-empty', Messages::said('source-errors.template.empty'));
            }
        }
        $seen = [];
        $found = $this->walk($doc, $doc->children, $kind, $layout, $seen);
        if ($found !== null || $kind === null) {
            return $found;
        }
        foreach ($this->placed as $name => $p) {
            if ($p['once'] && in_array($kind, $p['kinds'], true) && !isset($seen[$name])) {
                return self::problem($doc, null, 'template-missing', Messages::said('source-errors.template.missing', ['kind' => self::kindWord($kind), 'part' => self::word($name)]));
            }
        }
        return null;
    }

    /** @param array<string, true> $seen the layouts' parts met so far */
    private function walk(Document $doc, array $list, ?string $kind, bool $layout, array &$seen): ?array
    {
        foreach ($list as $n) {
            if ($n->type === 'text' || $n->type === 'comment') {
                continue;
            }
            $p = $this->placed[$n->type] ?? null;
            if ($p !== null) {
                $word = self::word($n->type);
                if (!$layout) {
                    return self::problem($doc, $n, 'template-only', Messages::said('source-errors.template.only', ['part' => $word, 'kinds' => self::kindWords($p['kinds'])]));
                }
                if ($kind !== null && !in_array($kind, $p['kinds'], true)) {
                    return self::problem($doc, $n, 'template-kind', Messages::said('source-errors.template.kind', ['kind' => self::kindWord($kind), 'part' => $word, 'kinds' => self::kindWords($p['kinds'])]));
                }
                if ($p['once'] && isset($seen[$n->type])) {
                    return self::problem($doc, $n, 'template-twice', Messages::said('source-errors.template.twice', ['part' => $word]));
                }
                $seen[$n->type] = true;
            } elseif ($layout && $n->type === 'Heading' && ($n->props['level'] ?? null) === '1') {
                return self::problem($doc, $n, 'template-heading1', Messages::said('source-errors.template.heading1'));
            } elseif ($layout && in_array($n->type, self::FORM_PARTS, true)) {
                return self::problem($doc, $n, 'template-form', Messages::said('source-errors.template.form'));
            }
            if ($n->children !== null) {
                $found = $this->walk($doc, $n->children, $kind, $layout, $seen);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * The page in its layout: a new document, the layout's parts copied and a copy of the page's
     * top-level parts and comments in place of its Content (none for a list's layout, whose page is
     * null). What the page holds is not expanded again (a Content written in a page stays as it is, and
     * writes nothing). A layout that breaks a rule that holds whatever its kind (empty, a part twice
     * that belongs once, a heading 1, a form), or a page that would take it over the limits
     * (source-format.md §12), is refused with a TemplateError placed in the layout. Neither the layout
     * nor the page is changed.
     */
    public function expandTemplate(Document $template, ?Document $page): Document
    {
        $bad = $this->check($template, null, true);
        if ($bad !== null) {
            throw new TemplateError($bad['code'], $bad['line'], $bad['column'], $bad['words']);
        }
        $run = (object) ['template' => $template, 'fill' => $page === null ? [] : $page->children, 'nodes' => 0, 'bytes' => 0];
        $this->own($run, $template->children);
        $out = new Document('', $template->newline);
        $out->children = $this->build($run, $template->children, 1);
        $out->nodeCount = $run->nodes;
        // Nothing of it was read from a source: it is written in the canonical form.
        $out->childrenDirty = true;
        $out->origCount = 0;
        return $out;
    }

    /** The layout's own elements, comments and bytes, without its Content: the page adds its own. */
    private function own(\stdClass $run, array $list): void
    {
        foreach ($list as $n) {
            if ($n->type === $this->content) {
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
            $this->own($run, $n->children);
        }
    }

    /** @return Node[] */
    private function build(\stdClass $run, array $list, int $level): array
    {
        $out = [];
        foreach ($list as $n) {
            if ($n->type === $this->content) {
                // The page stands where the Content stood, at its level (as a part, source-format.md §13.4).
                $height = 0;
                foreach ($run->fill as $c) {
                    [$cn, $cb, $ch] = self::measure($c);
                    $run->nodes += $cn;
                    $run->bytes += $cb;
                    $height = max($height, $ch);
                }
                if ($run->nodes > $this->limits['nodes']) {
                    $this->tooLarge($run, $n, Messages::said('source-errors.template.too-many', ['nodes' => number_format($this->limits['nodes'])]));
                }
                if ($level - 1 + $height > $this->limits['depth']) {
                    $this->tooLarge($run, $n, Messages::said('source-errors.template.too-deep', ['depth' => $this->limits['depth']]));
                }
                if ($run->bytes > $this->limits['bytes']) {
                    $this->tooLarge($run, $n, Messages::said('source-errors.template.too-large', ['bytes' => number_format($this->limits['bytes'])]));
                }
                array_push($out, ...array_map(self::copyOf(...), $run->fill));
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

    private function tooLarge(\stdClass $run, Node $content, array $words): never
    {
        [$line, $column] = self::placeOf($run->template, $content);
        throw new TemplateError('template-too-large', $line, $column, $words);
    }
}
