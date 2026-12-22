<?php
// Page source format: parser, serializers and edit operations.
// Spec: docs/design/source-format.md. Behaviour must match js/source-format.mjs;
// both are checked against ../fixtures by their run-fixtures scripts.
// Targets PHP 8.3 (D7) and needs no extensions beyond PCRE.

declare(strict_types=1);

namespace WebGenEngine\Source;

require_once __DIR__ . '/Messages.php';

// Exception already owns $line (the PHP line), hence sourceLine / sourceColumn.
final class SourceError extends \RuntimeException
{
    /** @param array{word: string, with: array<string, mixed>} $words why, as a key and what fills it (Messages::said()); the message is that said */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $sourceLine,
        public readonly int $sourceColumn,
        public readonly array $words,
    ) {
        parent::__construct("{$errorCode} ({$sourceLine}:{$sourceColumn}) " . Messages::text($words));
    }
}

final class EditError extends \RuntimeException
{
    /** @param array{word: string, with: array<string, mixed>} $words why (as SourceError's) */
    public function __construct(public readonly string $errorCode, public readonly array $words)
    {
        parent::__construct("{$errorCode} " . Messages::text($words));
    }
}

class Node
{
    public array $props = [];
    /** @var Node[]|null */
    public ?array $children = null;
    public ?string $raw = null;
    public ?string $value = null;
    /** @var array{0:int,1:int}|null byte offsets into the source */
    public ?array $span = null;
    public int $openEnd = 0;
    public ?int $closeStart = null;
    public bool $selfClosing = false;
    public ?string $leading = null;
    public ?int $origIndex = null;
    public ?int $origCount = null;
    public ?string $innerTrailing = null;
    public bool $dirty = false;
    public bool $childrenDirty = false;
    public bool $contentDirty = false;

    public function __construct(public string $type)
    {
    }
}

final class Document extends Node
{
    /** Elements and comments on the page, kept up to date by the edits (source-format.md §12). */
    public ?int $nodeCount = null;

    public function __construct(public string $source, public string $newline)
    {
        parent::__construct('document');
        $this->children = [];
    }
}

final class SourceFormat
{
    private const BLOCK_KINDS = ['container', 'text', 'void', 'raw'];
    private const INLINE_KINDS = ['inline', 'inline-void'];
    private const NAMED_ENTITIES = ['amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'"];
    private const LONE_CR = '/\r(?!\n)/';
    /** A name that goes into an address and an id (a form's, a field's; forms.md §2). */
    public const IDENT = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/D';
    public const MAX_IDENT = 32;

    /** @var array<string, array> */
    private array $components = [];
    private array $spaceTokens;
    private array $urlSchemes;
    /** @var list<string> where an Embed may load from: address prefixes, and "/" for this site's pages */
    private array $embedSources;
    /** @var array{bytes:int,nodes:int,depth:int} what one page may hold (source-format.md §12) */
    private array $limits;
    /** @var array{word: string, with: array<string, mixed>} what a page past each limit is told */
    private array $tooLarge;
    private array $tooMany;
    private array $tooDeep;
    /** @var list<string> the first folders of this site's pages an Embed may not load from (lower case) */
    private array $embedReserved;

    // Parser state.
    private string $src = '';
    private int $pos = 0;
    private int $len = 0;
    private int $bom = 0;
    /** Elements and comments read so far; checked at each "<" before anything else about it. */
    private int $nodes = 0;

    public function __construct(private readonly array $schema)
    {
        foreach ($schema['components'] as $c) {
            $this->components[$c['name']] = $c;
        }
        $this->spaceTokens = $schema['tokens']['space'];
        $this->urlSchemes = $schema['urlSchemes'];
        $this->embedSources = $schema['embedSources'] ?? [];
        if (!isset($schema['limits']['bytes'], $schema['limits']['nodes'], $schema['limits']['depth'])) {
            throw new \InvalidArgumentException('schema.limits is missing');
        }
        $this->limits = $schema['limits'];
        $this->tooLarge = Messages::said('source-errors.too-large', ['bytes' => number_format($this->limits['bytes'])]);
        $this->tooMany = Messages::said('source-errors.too-many', ['nodes' => number_format($this->limits['nodes'])]);
        $this->tooDeep = Messages::said('source-errors.too-deep', ['depth' => $this->limits['depth']]);
        $this->embedReserved = $schema['embedReserved'] ?? [];
    }

    /** The schema this format was made from (its components and their attributes). */
    public function schema(): array
    {
        return $this->schema;
    }

    // Where a block may stand (source-format.md §4.1): a container may list the children it takes
    // ("children"), and a component the parents it goes in ("parents"). The page is "document".
    private function placementOk(string $parentType, array $comp): bool
    {
        $parent = $this->components[$parentType] ?? null;
        if ($parent !== null && isset($parent['children']) && !in_array($comp['name'], $parent['children'], true)) {
            return false;
        }
        return !isset($comp['parents']) || in_array($parentType, $comp['parents'], true);
    }

    // An Embed's address starts with one of the listed prefixes; "/" means a page of this site,
    // never "//" (another host). A backslash is refused before this: browsers read it as "/".
    // A prefix with a rule (embedRules) takes only the rest its pattern names, whole: a video's id
    // and its start, nothing else (rendering.md §7.17).
    private function embedAllowed(string $value): bool
    {
        foreach ($this->embedSources as $source) {
            if ($source === '/' ? $this->sitePageOk($value) : str_starts_with($value, $source) && $this->embedRestOk($source, substr($value, strlen($source)))) {
                return true;
            }
        }
        return false;
    }

    // A page of this site (rendering.md §7.2): its path, up to "?" or "#", has no "." or ".." segment,
    // written or escaped ("%2e"), which the browser would resolve to leave the site's folder (the site
    // makes the address relative to the page, site.md §3.1); nor does it start with a folder kept for
    // WebGenEngine (embedReserved, such as _wge), in any case of its ASCII letters.
    private function sitePageOk(string $value): bool
    {
        if (!str_starts_with($value, '/') || str_starts_with($value, '//')) {
            return false;
        }
        $segments = explode('/', preg_split('/[?#]/', substr($value, 1), 2)[0]);
        foreach ($segments as $segment) {
            if (preg_match('/^(?:\.|%2e){1,2}$/iD', $segment) === 1) {
                return false;
            }
        }
        // strtolower: ASCII letters only (PHP 8.2 and later), as the JS.
        return !in_array(strtolower($segments[0]), $this->embedReserved, true);
    }

    private function sitePageForm(string $value): bool
    {
        return in_array('/', $this->embedSources, true) && str_starts_with($value, '/') && !str_starts_with($value, '//');
    }

    private function embedRestOk(string $source, string $rest): bool
    {
        $rule = $this->schema['embedRules'][$source] ?? null;
        // D: without it PHP's $ also matches before a trailing "\n", unlike JS.
        return $rule === null || preg_match('#^(?:' . str_replace('#', '\#', $rule['rest']) . ')$#D', $rest) === 1;
    }

    public static function fromSchemaFile(string $path): self
    {
        return new self(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
    }

    // ------------------------------------------------------------ helpers

    private static function isWs(string $ch): bool
    {
        return $ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r";
    }

    // Wide characters around which a line break disappears (spec §6).
    private static function isWide(int $cp): bool
    {
        return ($cp >= 0x1100 && $cp <= 0x115F) || ($cp >= 0x2E80 && $cp <= 0xA4CF)
            || ($cp >= 0xAC00 && $cp <= 0xD7A3) || ($cp >= 0xF900 && $cp <= 0xFAFF)
            || ($cp >= 0xFE30 && $cp <= 0xFE4F) || ($cp >= 0xFF00 && $cp <= 0xFFEF)
            || ($cp >= 0x20000 && $cp <= 0x3FFFD);
    }

    private static function decodeAt(string $s, int $i): int
    {
        $b = ord($s[$i]);
        if ($b < 0x80) {
            return $b;
        }
        $n = $b >= 0xF0 ? 3 : ($b >= 0xE0 ? 2 : 1);
        $cp = $b & (0x3F >> $n);
        for ($k = 1; $k <= $n; $k++) {
            $cp = ($cp << 6) | (ord($s[$i + $k]) & 0x3F);
        }
        return $cp;
    }

    private static function codePointBefore(string $s, int $offset): ?int
    {
        if ($offset <= 0) {
            return null;
        }
        $i = $offset - 1;
        while ($i > 0 && (ord($s[$i]) & 0xC0) === 0x80) {
            $i--;
        }
        return self::decodeAt($s, $i);
    }

    private static function utf8(int $cp): string
    {
        if ($cp < 0x80) {
            return chr($cp);
        }
        if ($cp < 0x800) {
            return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
        }
        if ($cp < 0x10000) {
            return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
        }
        return chr(0xF0 | ($cp >> 18)) . chr(0x80 | (($cp >> 12) & 0x3F))
            . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
    }

    private static function normalizeWhitespace(string $raw): string
    {
        return preg_replace_callback('/[ \t\r\n]+/', static function (array $m) use ($raw): string {
            [$run, $offset] = $m[0];
            if (!str_contains($run, "\n")) {
                return ' ';
            }
            $before = self::codePointBefore($raw, $offset);
            $end = $offset + strlen($run);
            $after = $end < strlen($raw) ? self::decodeAt($raw, $end) : null;
            return ($before !== null && self::isWide($before)) || ($after !== null && self::isWide($after)) ? '' : ' ';
        }, $raw, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /** @param Node[] $children */
    private static function trimEdges(array $children): array
    {
        $first = $children[0] ?? null;
        if ($first !== null && $first->type === 'text') {
            $first->value = ltrim($first->value, ' ');
        }
        $last = $children[count($children) - 1] ?? null;
        if ($last !== null && $last->type === 'text') {
            $last->value = rtrim($last->value, ' ');
        }
        return self::dropEmptyText($children);
    }

    /** @param Node[] $children */
    private static function dropEmptyText(array $children): array
    {
        return array_values(array_filter($children, static fn (Node $c): bool => $c->type !== 'text' || $c->value !== ''));
    }

    private static function escapeText(string $s): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $s);
    }

    private static function escapeAttr(string $s): string
    {
        return str_replace('"', '&quot;', self::escapeText($s));
    }

    private static function textNode(string $value): Node
    {
        $n = new Node('text');
        $n->value = $value;
        return $n;
    }

    private function kind(string $type): ?string
    {
        return $this->components[$type]['kind'] ?? null;
    }

    private static function hasChildren(string $kind): bool
    {
        return $kind === 'container' || $kind === 'text' || $kind === 'inline';
    }

    private static function findAttr(array $comp, string $name): ?array
    {
        foreach ($comp['attributes'] as $a) {
            if ($a['name'] === $name) {
                return $a;
            }
        }
        return null;
    }

    /** @return array{0:string,1:array}|null [code, words] when invalid */
    private function checkValue(array $attr, string $value): ?array
    {
        if (preg_match(self::LONE_CR, $value) === 1) {
            return ['E_LONE_CR', Messages::said('source-errors.value.line-break')];
        }
        $name = $attr['name'];
        switch ($attr['type']) {
            case 'space':
                return in_array($value, $this->spaceTokens, true) ? null
                    : ['E_INVALID_VALUE', Messages::said('source-errors.value.choice', ['name' => $name, 'values' => implode(' / ', $this->spaceTokens)])];
            case 'enum':
                return in_array($value, $attr['values'], true) ? null
                    : ['E_INVALID_VALUE', Messages::said('source-errors.value.choice', ['name' => $name, 'values' => implode(' / ', $attr['values'])])];
            case 'int':
                // D: without it PHP's $ also matches before a trailing "\n", unlike JS.
                $ok = preg_match('/^(0|[1-9][0-9]*)$/D', $value) === 1 && (int) $value >= $attr['min'] && (int) $value <= $attr['max'];
                return $ok ? null : ['E_INVALID_VALUE', Messages::said('source-errors.value.int', ['name' => $name, 'min' => $attr['min'], 'max' => $attr['max']])];
            case 'url':
                if ($value === '' || preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
                    return ['E_INVALID_VALUE', Messages::said('source-errors.value.url', ['name' => $name])];
                }
                if (preg_match('/^([A-Za-z][A-Za-z0-9+.\-]*):/', $value, $m) === 1 && !in_array(strtolower($m[1]), $this->urlSchemes, true)) {
                    return ['E_UNSAFE_URL', Messages::said('source-errors.value.scheme', ['name' => $name, 'scheme' => $m[1]])];
                }
                return null;
            case 'embed':
                if ($value === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $value) === 1) {
                    return ['E_INVALID_VALUE', Messages::said('source-errors.value.embed', ['name' => $name])];
                }
                if ($this->embedAllowed($value)) {
                    return null;
                }
                return ['E_UNSAFE_URL', $this->sitePageForm($value) ? Messages::said('source-errors.value.embed-page', ['name' => $name, 'folders' => Messages::listed($this->embedReserved)])
                    : Messages::said('source-errors.value.embed-source', ['name' => $name])];
            // The length first, so the pattern never reads a long value.
            case 'ident':
                return strlen($value) <= self::MAX_IDENT && preg_match(self::IDENT, $value) === 1 ? null
                    : ['E_INVALID_VALUE', Messages::said('source-errors.value.ident', ['name' => $name, 'max' => self::MAX_IDENT])];
            // Choices separated by "|" (a select field's): each one once, none empty, no space at either end.
            // Split into at most one more than allowed: a value of many "|" makes no long list.
            case 'choices':
                $items = explode('|', $value, $attr['max'] + 1);
                $ok = count($items) <= $attr['max'] && count(array_unique($items)) === count($items);
                foreach ($items as $x) {
                    $ok = $ok && $x !== '' && preg_match('/^ | $/D', $x) !== 1 && preg_match('/[\x00-\x1f\x7f]/', $x) !== 1 && mb_strlen($x, 'UTF-8') <= $attr['maxLength'];
                }
                return $ok ? null : ['E_INVALID_VALUE', Messages::said('source-errors.value.choices', ['name' => $name, 'max' => $attr['max'], 'length' => $attr['maxLength']])];
            default:
                return null;
        }
    }

    private static function orderProps(array $comp, array $props): array
    {
        $ordered = [];
        foreach ($comp['attributes'] as $a) {
            if (array_key_exists($a['name'], $props)) {
                $ordered[$a['name']] = $props[$a['name']];
            }
        }
        return $ordered;
    }

    // ------------------------------------------------------------- parser

    public function parse(string $src): Document
    {
        $this->src = $src;
        $this->len = strlen($src);
        $this->bom = str_starts_with($src, "\xEF\xBB\xBF") ? 3 : 0;
        $this->pos = $this->bom;
        $this->nodes = 0;

        // The size before anything else, so nothing reads more than the limit (§12). The place is
        // the first character that does not fit whole: back from the limit to the start of its bytes.
        if ($this->len > $this->limits['bytes']) {
            $at = $this->limits['bytes'];
            while ($at > 0 && (ord($src[$at]) & 0xC0) === 0x80) {
                $at--;
            }
            $this->fail('E_TOO_LARGE', $at, $this->tooLarge);
        }
        if (preg_match('//u', $src) !== 1) {
            throw new SourceError('E_ENCODING', 1, 1, Messages::said('source-errors.encoding'));
        }
        if (preg_match(self::LONE_CR, $src, $m, PREG_OFFSET_CAPTURE) === 1) {
            $this->fail('E_LONE_CR', $m[0][1], Messages::said('source-errors.line-break'));
        }
        $newline = preg_match('/\r?\n/', $src, $nl) === 1 ? $nl[0] : "\n";
        $doc = new Document($src, $newline);
        $this->parseBlockChildren($doc, null, 0, 0);
        $doc->nodeCount = $this->nodes;
        return $doc;
    }

    private function counted(int $start): void
    {
        if (++$this->nodes > $this->limits['nodes']) {
            $this->fail('E_TOO_MANY', $start, $this->tooMany);
        }
    }

    private function fail(string $code, int $offset, array $words): never
    {
        $line = 1;
        $lineStart = $this->bom;
        for ($i = $this->bom; $i < $offset; $i++) {
            if ($this->src[$i] === "\n") {
                $line++;
                $lineStart = $i + 1;
            }
        }
        $column = 1;
        for ($i = $lineStart; $i < $offset; $i++) {
            if ((ord($this->src[$i]) & 0xC0) !== 0x80) {
                $column++;
            }
        }
        throw new SourceError($code, $line, $column, $words);
    }

    private function startsWith(string $s): bool
    {
        return substr($this->src, $this->pos, strlen($s)) === $s;
    }

    private function ch(): string
    {
        return $this->pos < $this->len ? $this->src[$this->pos] : '';
    }

    private function readName(string $class): string
    {
        $start = $this->pos;
        while ($this->pos < $this->len && preg_match($class, $this->src[$this->pos]) === 1) {
            $this->pos++;
        }
        return substr($this->src, $start, $this->pos - $start);
    }

    private function skipWs(): void
    {
        while ($this->pos < $this->len && self::isWs($this->src[$this->pos])) {
            $this->pos++;
        }
    }

    private function decodeEntity(): string
    {
        $start = $this->pos;
        if (preg_match('/^&(?:([a-z]+)|#([0-9]{1,7})|#x([0-9a-fA-F]{1,6}));/', substr($this->src, $this->pos, 12), $m) !== 1) {
            $this->fail('E_BAD_ENTITY', $start, Messages::said('source-errors.entity.ampersand'));
        }
        if (($m[1] ?? '') !== '') {
            $ch = self::NAMED_ENTITIES[$m[1]] ?? null;
            if ($ch === null) {
                $this->fail('E_BAD_ENTITY', $start, Messages::said('source-errors.entity.unknown', ['name' => $m[1]]));
            }
        } else {
            $cp = ($m[2] ?? '') !== '' ? (int) $m[2] : hexdec($m[3]);
            if ($cp === 0 || $cp > 0x10FFFF || ($cp >= 0xD800 && $cp <= 0xDFFF)) {
                $this->fail('E_BAD_ENTITY', $start, Messages::said('source-errors.entity.number'));
            }
            $ch = self::utf8($cp);
        }
        $this->pos += strlen($m[0]);
        return $ch;
    }

    private function parseComment(): Node
    {
        $start = $this->pos;
        $this->counted($start);
        $end = strpos($this->src, '-->', $this->pos + 4);
        if ($end === false) {
            $this->fail('E_UNCLOSED_COMMENT', $start, Messages::said('source-errors.comment.unclosed'));
        }
        $this->pos = $end + 3;
        $n = new Node('comment');
        $n->value = str_replace("\r\n", "\n", substr($this->src, $start + 4, $end - $start - 4));
        $n->span = [$start, $this->pos];
        return $n;
    }

    private function parseClose(?string $name): int
    {
        $start = $this->pos;
        $this->pos += 2;
        $closeName = $this->readName('/[A-Za-z0-9]/');
        $this->skipWs();
        if ($this->ch() !== '>') {
            $this->fail('E_UNEXPECTED_CHAR', $this->pos, Messages::said('source-errors.closing.form'));
        }
        if ($closeName !== $name) {
            if ($name === null) {
                $this->fail('E_UNEXPECTED_CLOSE', $start, Messages::said('source-errors.closing.unexpected', ['name' => $closeName]));
            }
            $this->fail('E_MISMATCHED_CLOSE', $start, Messages::said('source-errors.closing.mismatched', ['expected' => $name, 'found' => $closeName]));
        }
        $this->pos++;
        return $start;
    }

    // $depth is the parent's level: 0 for the page, 1 for a part on it.
    private function parseBlockChildren(Node $parent, ?string $closeName, int $parentStart, int $depth): ?int
    {
        $index = 0;
        for (;;) {
            $wsStart = $this->pos;
            $this->skipWs();
            $leading = substr($this->src, $wsStart, $this->pos - $wsStart);
            if ($this->pos >= $this->len) {
                if ($closeName !== null) {
                    $this->fail('E_UNCLOSED_TAG', $parentStart, Messages::said('source-errors.tag.unclosed', ['name' => $closeName]));
                }
                $parent->innerTrailing = $leading;
                $parent->origCount = $index;
                return null;
            }
            if ($this->startsWith('</')) {
                if ($closeName === null) {
                    $this->parseClose(null);
                }
                $parent->innerTrailing = $leading;
                $parent->origCount = $index;
                return $this->parseClose($closeName);
            }
            if ($this->startsWith('<!--')) {
                $node = $this->parseComment();
            } elseif ($this->ch() === '<') {
                $node = $this->parseElement('block', [], $parent->type, $depth + 1);
            } else {
                $this->fail('E_TEXT_IN_BLOCK', $this->pos, Messages::said('source-errors.place.text'));
            }
            $node->leading = $leading;
            $node->origIndex = $index++;
            $parent->children[] = $node;
        }
    }

    /**
     * $depth is the level of $el, the part the words are in.
     *
     * @return array{0:Node[],1:int}
     */
    private function parseInline(Node $el, string $closeName, array $excluded, int $depth): array
    {
        $parts = [];
        for (;;) {
            if ($this->pos >= $this->len) {
                $this->fail('E_UNCLOSED_TAG', $el->span[0], Messages::said('source-errors.tag.unclosed', ['name' => $closeName]));
            }
            if ($this->startsWith('</')) {
                return [$parts, $this->parseClose($closeName)];
            }
            if ($this->startsWith('<!--')) {
                $this->fail('E_COMMENT_IN_INLINE', $this->pos, Messages::said('source-errors.comment.in-text'));
            }
            if ($this->ch() === '<') {
                $parts[] = $this->parseElement('inline', $excluded, null, $depth + 1);
                continue;
            }
            $value = '';
            while ($this->pos < $this->len && $this->src[$this->pos] !== '<') {
                if ($this->src[$this->pos] === '&') {
                    $value .= $this->decodeEntity();
                } else {
                    $value .= $this->src[$this->pos++];
                }
            }
            $parts[] = self::textNode(self::normalizeWhitespace($value));
        }
    }

    // $parentType is the type of the block this one stands in (blocks only); $depth is this one's
    // level. Both limits are checked at the "<", so the parser never goes deeper than the limit.
    private function parseElement(string $context, array $excluded, ?string $parentType, int $depth): Node
    {
        $start = $this->pos;
        $this->counted($start);
        if ($depth > $this->limits['depth']) {
            $this->fail('E_TOO_DEEP', $start, $this->tooDeep);
        }
        $this->pos++;
        if (preg_match('/[A-Za-z]/', $this->ch()) !== 1) {
            $this->fail('E_UNEXPECTED_CHAR', $this->pos, Messages::said('source-errors.tag.name'));
        }
        $name = $this->readName('/[A-Za-z0-9]/');
        $comp = $this->components[$name] ?? null;
        if ($comp === null) {
            // A small letter first: a tag of HTML, most often.
            $this->fail('E_UNKNOWN_COMPONENT', $start, preg_match('/^[a-z]/', $name) === 1 ? Messages::said('source-errors.tag.unknown-html', ['name' => $name]) : Messages::said('source-errors.tag.unknown', ['name' => $name]));
        }
        $allowed = $context === 'block' ? self::BLOCK_KINDS : self::INLINE_KINDS;
        if (!in_array($comp['kind'], $allowed, true) || in_array($name, $excluded, true)) {
            $this->fail('E_NOT_ALLOWED_HERE', $start, Messages::said('source-errors.place.here', ['name' => $name]));
        }
        if ($context === 'block' && !$this->placementOk((string) $parentType, $comp)) {
            $this->fail('E_NOT_ALLOWED_HERE', $start, $parentType === 'document' ? Messages::said('source-errors.place.page', ['name' => $name]) : Messages::said('source-errors.place.parent', ['name' => $name, 'parent' => $parentType]));
        }

        $props = [];
        $selfClosing = false;
        for (;;) {
            $beforeWs = $this->pos;
            $this->skipWs();
            if ($this->pos >= $this->len) {
                $this->fail('E_EOF_IN_TAG', $start, Messages::said('source-errors.tag.open', ['name' => $name]));
            }
            if ($this->startsWith('/>')) {
                $this->pos += 2;
                $selfClosing = true;
                break;
            }
            if ($this->ch() === '>') {
                $this->pos++;
                break;
            }
            if ($beforeWs === $this->pos || preg_match('/[A-Za-z]/', $this->ch()) !== 1) {
                $this->fail('E_UNEXPECTED_CHAR', $this->pos, Messages::said('source-errors.tag.form'));
            }
            $nameStart = $this->pos;
            $attrName = $this->readName('/[A-Za-z0-9-]/');
            $attr = self::findAttr($comp, $attrName);
            if ($attr === null) {
                $this->fail('E_UNKNOWN_ATTRIBUTE', $nameStart, Messages::said('source-errors.attribute.unknown', ['name' => $name, 'attribute' => $attrName]));
            }
            if (array_key_exists($attrName, $props)) {
                $this->fail('E_DUPLICATE_ATTRIBUTE', $nameStart, Messages::said('source-errors.attribute.twice', ['attribute' => $attrName]));
            }
            if ($this->ch() !== '=') {
                $this->fail('E_UNQUOTED_ATTRIBUTE', $this->pos, Messages::said('source-errors.attribute.form', ['attribute' => $attrName]));
            }
            $this->pos++;
            if ($this->ch() !== '"') {
                $this->fail('E_UNQUOTED_ATTRIBUTE', $this->pos, Messages::said('source-errors.attribute.quotes'));
            }
            $valueStart = $this->pos;
            $this->pos++;
            $value = '';
            for (;;) {
                if ($this->pos >= $this->len) {
                    $this->fail('E_EOF_IN_TAG', $start, Messages::said('source-errors.tag.open', ['name' => $name]));
                }
                $c = $this->src[$this->pos];
                if ($c === '"') {
                    break;
                }
                if ($c === '&') {
                    $value .= $this->decodeEntity();
                } else {
                    $value .= $c;
                    $this->pos++;
                }
            }
            $this->pos++;
            $problem = $this->checkValue($attr, $value);
            if ($problem !== null) {
                $this->fail($problem[0], $valueStart, $problem[1]);
            }
            $props[$attrName] = $value;
        }
        foreach ($comp['attributes'] as $a) {
            if (($a['required'] ?? false) && !array_key_exists($a['name'], $props)) {
                $this->fail('E_MISSING_ATTRIBUTE', $start, Messages::said('source-errors.attribute.missing', ['name' => $name, 'attribute' => $a['name']]));
            }
        }
        $kind = $comp['kind'];
        if (($kind === 'void' || $kind === 'inline-void') && !$selfClosing) {
            $this->fail('E_VOID_NOT_SELF_CLOSED', $start, Messages::said('source-errors.tag.void', ['name' => $name]));
        }

        $el = new Node($name);
        $el->props = self::orderProps($comp, $props);
        $el->span = [$start, 0];
        $el->openEnd = $this->pos;
        $el->selfClosing = $selfClosing;
        if (self::hasChildren($kind)) {
            $el->children = [];
        }
        if ($kind === 'raw') {
            $el->raw = '';
        }

        if (!$selfClosing) {
            if ($kind === 'container') {
                $el->closeStart = $this->parseBlockChildren($el, $name, $start, $depth);
            } elseif ($kind === 'raw') {
                $close = strpos($this->src, '</Html>', $this->pos);
                if ($close === false) {
                    $this->fail('E_UNCLOSED_RAW', $start, Messages::said('source-errors.tag.raw'));
                }
                $el->raw = str_replace("\r\n", "\n", substr($this->src, $this->pos, $close - $this->pos));
                $el->closeStart = $close;
                $this->pos = $close + strlen('</Html>');
            } else {
                $inner = array_values(array_unique(array_merge($excluded, $comp['excludes'] ?? [])));
                [$parts, $closeStart] = $this->parseInline($el, $name, $inner, $depth);
                $el->children = $kind === 'text' ? self::trimEdges($parts) : self::dropEmptyText($parts);
                $el->closeStart = $closeStart;
            }
        } elseif ($kind === 'container') {
            $el->origCount = 0;
        }
        $el->span[1] = $this->pos;
        return $el;
    }

    // ---------------------------------------------------------- serialize

    private static function openTag(Node $node, bool $selfClose): string
    {
        $s = '<' . $node->type;
        foreach ($node->props as $k => $v) {
            $s .= ' ' . $k . '="' . self::escapeAttr($v) . '"';
        }
        return $s . ($selfClose ? ' />' : '>');
    }

    /** @param Node[] $children */
    private function inlineContent(array $children): string
    {
        $out = '';
        foreach ($children as $c) {
            $out .= $c->type === 'text' ? self::escapeText($c->value) : $this->canonicalNode($c, '', "\n");
        }
        return $out;
    }

    // $step is what each level adds to the indentation: two spaces in the canonical form (§7), the
    // file's own step for a new part in a file that was read (§8, stepOf).
    private function canonicalNode(Node $node, string $indent, string $nl, string $step = '  '): string
    {
        if ($node->type === 'comment') {
            return '<!--' . str_replace("\n", $nl, $node->value) . '-->';
        }
        $kind = $this->kind($node->type);
        if ($kind === 'void' || $kind === 'inline-void') {
            return self::openTag($node, true);
        }
        if ($kind === 'raw') {
            return self::openTag($node, false) . str_replace("\n", $nl, $node->raw) . '</Html>';
        }
        if (count($node->children) === 0) {
            return self::openTag($node, true);
        }
        if ($kind === 'container') {
            $inner = $indent . $step;
            $s = self::openTag($node, false);
            foreach ($node->children as $c) {
                $s .= $nl . $inner . $this->canonicalNode($c, $inner, $nl, $step);
            }
            return $s . $nl . $indent . '</' . $node->type . '>';
        }
        return self::openTag($node, false) . $this->inlineContent($node->children) . '</' . $node->type . '>';
    }

    public function serializeCanonical(Document $doc): string
    {
        $out = '';
        foreach ($doc->children as $c) {
            $out .= $this->canonicalNode($c, '', "\n") . "\n";
        }
        return $out;
    }

    private static function breaks(?Node $c): bool
    {
        return $c !== null && $c->leading !== null && str_contains($c->leading, "\n");
    }

    // Leading whitespace for a child that has none of its own (inserted or moved): a neighbour's,
    // else the first sibling's that has a line break, else a line one $step in from its parent (the
    // first part in an empty container). $firstBreak finds that sibling once for all the children of
    // a parent, so a parent with many new children is written in linear time.
    private static function leadingFor(Node $parent, int $i, string $parentIndent, string $nl, \Closure $firstBreak, \Closure $step): string
    {
        $isDoc = $parent->type === 'document';
        if ($isDoc && $i === 0) {
            return '';
        }
        $kids = $parent->children;
        foreach ([$kids[$i - 1] ?? null, $kids[$i + 1] ?? null, $firstBreak()] as $c) {
            if (self::breaks($c)) {
                return $c->leading;
            }
        }
        return $nl . ($isDoc ? '' : $parentIndent . $step());
    }

    private static function indentOf(string $lead): ?string
    {
        $i = strrpos($lead, "\n");
        return $i === false ? null : substr($lead, $i + 1);
    }

    /**
     * The step the file indents each level by (§8): what a container's children add to its own
     * indentation, in each pair of a container and a child the source has on a line of its own; the
     * step most pairs have, the one seen first in the file on a tie. The page is no container: how far
     * its top-level parts stand in is their own base, not a step. Two spaces where nothing nested tells
     * (§7). Only whitespace read from the source counts: a part added or moved has none of its own. As
     * source-format.mjs stepOf, to the byte.
     */
    private function stepOf(Document $doc): string
    {
        // Each step, in the order first seen, with how many pairs have it.
        $counts = [];
        $walk = function (Node $parent, ?string $indent, bool $top) use (&$walk, &$counts): void {
            foreach ($parent->children as $c) {
                if ($c->type === 'text') {
                    continue;
                }
                $at = self::ownIndent($c, $top);
                if (!$top && $indent !== null && $at !== null && strlen($at) > strlen($indent) && str_starts_with($at, $indent)) {
                    $step = substr($at, strlen($indent));
                    $counts[$step] = ($counts[$step] ?? 0) + 1;
                }
                if ($c->type !== 'comment' && $this->kind($c->type) === 'container') {
                    $walk($c, $at, false);
                }
            }
        };
        $walk($doc, '', true);
        $best = '  ';
        $most = 0;
        foreach ($counts as $step => $n) {
            if ($n > $most) {
                $most = $n;
                $best = (string) $step;
            }
        }
        return $best;
    }

    // A part's own indentation: after the line break before it; a part first on the page's first line,
    // the whitespace before it; else (on its parent's line, or added) not known.
    private static function ownIndent(Node $c, bool $top): ?string
    {
        if ($c->leading === null) {
            return null;
        }
        $at = strrpos($c->leading, "\n");
        if ($at !== false) {
            return substr($c->leading, $at + 1);
        }
        return $top && $c->origIndex === 0 ? $c->leading : null;
    }

    public function serialize(Document $doc): string
    {
        if (!$doc->childrenDirty) {
            return $doc->source;
        }
        // Read once, when a part needs it: a new part, or the first part put in an empty container.
        $known = null;
        $step = function () use ($doc, &$known): string {
            return $known ??= $this->stepOf($doc);
        };
        $body = $this->serializeChildren($doc, $doc, '', $step);
        if (count($doc->children) > 0 && $doc->origCount === 0) {
            return $body . $doc->newline;
        }
        return $body . ($doc->innerTrailing ?? '');
    }

    // $step gives the file's step (stepOf), read once by serialize when first needed.
    private function serializeChildren(Document $doc, Node $parent, string $indent, \Closure $step): string
    {
        $isDoc = $parent->type === 'document';
        $first = false;
        $firstBreak = static function () use ($parent, &$first): ?Node {
            if ($first === false) {
                $first = null;
                foreach ($parent->children as $c) {
                    if (self::breaks($c)) {
                        $first = $c;
                        break;
                    }
                }
            }
            return $first;
        };
        $out = '';
        foreach ($parent->children as $i => $c) {
            $lead = $c->leading;
            if ($isDoc && $i === 0 && $c->origIndex !== 0) {
                $lead = '';
            } elseif ($lead === null || ($isDoc && $i > 0 && $lead === '' && $c->origIndex === 0)) {
                $lead = self::leadingFor($parent, $i, $indent, $doc->newline, $firstBreak, $isDoc ? static fn (): string => '' : $step);
            }
            $out .= $lead . $this->serializeNode($doc, $c, self::indentOf($lead) ?? ($isDoc ? '' : $indent . $step()), $step);
        }
        return $out;
    }

    private function serializeNode(Document $doc, Node $n, string $indent, \Closure $step): string
    {
        $src = $doc->source;
        $nl = $doc->newline;
        if ($n->span === null) {
            return $this->canonicalNode($n, $indent, $nl, $step());
        }
        if (!$n->dirty && !$n->childrenDirty && !$n->contentDirty) {
            return substr($src, $n->span[0], $n->span[1] - $n->span[0]);
        }
        $kind = $this->kind($n->type);
        if ($kind === 'void' || $kind === 'inline-void') {
            return self::openTag($n, true);
        }
        $empty = $kind === 'raw' ? false : count($n->children) === 0;
        if ($n->selfClosing && $empty) {
            return self::openTag($n, true);
        }
        $open = $n->dirty || $n->selfClosing ? self::openTag($n, false) : substr($src, $n->span[0], $n->openEnd - $n->span[0]);
        $close = $n->selfClosing ? '</' . $n->type . '>' : substr($src, $n->closeStart, $n->span[1] - $n->closeStart);
        if ($kind === 'container') {
            if ($empty) {
                $inner = '';
            } else {
                $trailing = $n->origCount === 0 || $n->innerTrailing === null ? $nl . $indent : $n->innerTrailing;
                $inner = $this->serializeChildren($doc, $n, $indent, $step) . $trailing;
            }
        } elseif ($kind === 'raw') {
            $inner = $n->contentDirty ? str_replace("\n", $nl, $n->raw) : substr($src, $n->openEnd, $n->closeStart - $n->openEnd);
        } else {
            // childrenDirty: an inline descendant (Link, Strong…) was edited.
            $inner = $n->contentDirty || $n->childrenDirty || $n->selfClosing
                ? $this->inlineContent($n->children)
                : substr($src, $n->openEnd, $n->closeStart - $n->openEnd);
        }
        return $open . $inner . $close;
    }

    // ----------------------------------------------------------- JSON tree

    public function toJSON(Node $n): array
    {
        if ($n->type === 'document') {
            return ['type' => 'document', 'children' => array_map([$this, 'toJSON'], $n->children)];
        }
        if ($n->type === 'text' || $n->type === 'comment') {
            return ['type' => $n->type, 'value' => $n->value];
        }
        $out = ['type' => $n->type, 'props' => (object) $n->props];
        if ($n->children !== null) {
            $out['children'] = array_map([$this, 'toJSON'], $n->children);
        }
        if ($n->raw !== null) {
            $out['raw'] = $n->raw;
        }
        return $out;
    }

    /** Elements and comments in a list of nodes and below them (text is not counted; §12). */
    private static function countNodes(array $list): int
    {
        $n = 0;
        foreach ($list as $c) {
            if ($c->type === 'text') {
                continue;
            }
            $n++;
            if ($c->children !== null) {
                $n += self::countNodes($c->children);
            }
        }
        return $n;
    }

    /** How many levels of elements a node makes: 1 for an element without any below it, 0 for text and comments. */
    private static function heightOf(Node $node): int
    {
        if ($node->type === 'text' || $node->type === 'comment') {
            return 0;
        }
        $h = 0;
        foreach ($node->children ?? [] as $c) {
            $h = max($h, self::heightOf($c));
        }
        return $h + 1;
    }

    /** The elements and comments a page holds, counted once for a page the parser did not make. */
    private static function total(Document $doc): int
    {
        return $doc->nodeCount ??= self::countNodes($doc->children);
    }

    /** Takes one element or comment from what an edit may still add ($left). */
    private function spend(int &$left): void
    {
        if (--$left < 0) {
            throw new EditError('E_TOO_MANY', $this->tooMany);
        }
    }

    // $parentType is the type of the block a new block goes in (blocks only). $depth is the level
    // the new node stands at; $left holds how many elements and comments may still be made. Both
    // are checked before going down into the children, so a deep or long node is refused early.
    private function fromJSON(mixed $json, string $context, array $excluded, ?string $parentType, int $depth, int &$left): Node
    {
        if (!is_array($json) || !isset($json['type']) || !is_string($json['type'])) {
            throw new EditError('E_INVALID_NODE', Messages::said('source-errors.edit.node'));
        }
        if ($json['type'] === 'comment') {
            if ($context !== 'block') {
                throw new EditError('E_COMMENT_IN_INLINE', Messages::said('source-errors.edit.comment-in-text'));
            }
            $value = $json['value'] ?? null;
            // A trailing "-" would read back as part of the closing "-->".
            if (!is_string($value) || str_contains($value, '-->') || str_ends_with($value, '-')) {
                throw new EditError('E_INVALID_VALUE', Messages::said('source-errors.edit.comment'));
            }
            if (preg_match(self::LONE_CR, $value) === 1) {
                throw new EditError('E_LONE_CR', Messages::said('source-errors.value.line-break'));
            }
            $this->spend($left);
            $n = new Node('comment');
            $n->value = str_replace("\r\n", "\n", $value);
            return $n;
        }
        if ($json['type'] === 'text') {
            if ($context !== 'inline') {
                throw new EditError('E_TEXT_IN_BLOCK', Messages::said('source-errors.edit.text'));
            }
            if (!is_string($json['value'] ?? null)) {
                throw new EditError('E_INVALID_VALUE', Messages::said('source-errors.edit.string', ['name' => 'value']));
            }
            return self::textNode(self::normalizeWhitespace($json['value']));
        }
        $comp = $this->components[$json['type']] ?? null;
        if ($comp === null) {
            throw new EditError('E_UNKNOWN_COMPONENT', Messages::said('source-errors.edit.unknown', ['name' => $json['type']]));
        }
        $allowed = $context === 'block' ? self::BLOCK_KINDS : self::INLINE_KINDS;
        if (!in_array($comp['kind'], $allowed, true) || in_array($comp['name'], $excluded, true)) {
            throw new EditError('E_NOT_ALLOWED_HERE', Messages::said('source-errors.edit.here', ['name' => $comp['name']]));
        }
        if ($context === 'block' && !$this->placementOk((string) $parentType, $comp)) {
            throw new EditError('E_NOT_ALLOWED_HERE', Messages::said('source-errors.edit.parent', ['name' => $comp['name'], 'parent' => (string) $parentType]));
        }
        $props = $json['props'] ?? [];
        if (!is_array($props)) {
            throw new EditError('E_INVALID_NODE', Messages::said('source-errors.edit.props'));
        }
        foreach ($props as $k => $v) {
            $attr = self::findAttr($comp, (string) $k);
            if ($attr === null) {
                throw new EditError('E_UNKNOWN_ATTRIBUTE', Messages::said('source-errors.edit.unknown-attribute', ['name' => $comp['name'], 'attribute' => (string) $k]));
            }
            if (!is_string($v)) {
                throw new EditError('E_INVALID_VALUE', Messages::said('source-errors.edit.string', ['name' => (string) $k]));
            }
            $problem = $this->checkValue($attr, $v);
            if ($problem !== null) {
                throw new EditError($problem[0], $problem[1]);
            }
        }
        foreach ($comp['attributes'] as $a) {
            if (($a['required'] ?? false) && !array_key_exists($a['name'], $props)) {
                throw new EditError('E_MISSING_ATTRIBUTE', Messages::said('source-errors.edit.missing-attribute', ['name' => $comp['name'], 'attribute' => $a['name']]));
            }
        }
        $this->spend($left);
        if ($depth > $this->limits['depth']) {
            throw new EditError('E_TOO_DEEP', $this->tooDeep);
        }
        $node = new Node($comp['name']);
        $node->props = self::orderProps($comp, $props);
        if ($comp['kind'] === 'raw') {
            $node->raw = self::checkRaw($json['raw'] ?? '');
        }
        if ($comp['kind'] === 'container') {
            $node->children = [];
            foreach (self::listOf($json['children'] ?? []) as $c) {
                $node->children[] = $this->fromJSON($c, 'block', [], $comp['name'], $depth + 1, $left);
            }
        }
        if ($comp['kind'] === 'text' || $comp['kind'] === 'inline') {
            $node->children = $this->inlineFromJSON($comp, $json['children'] ?? [], $excluded, $depth + 1, $left);
        }
        return $node;
    }

    private static function listOf(mixed $list): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            throw new EditError('E_INVALID_NODE', Messages::said('source-errors.edit.children'));
        }
        return $list;
    }

    // $depth is the level the words' parts stand at (one below $comp).
    private function inlineFromJSON(array $comp, mixed $list, array $excluded, int $depth, int &$left): array
    {
        $inner = array_values(array_unique(array_merge($excluded, $comp['excludes'] ?? [])));
        // Adjacent text would merge on reparse, so merge it here to keep the tree stable.
        $kids = [];
        foreach (self::listOf($list) as $x) {
            $c = $this->fromJSON($x, 'inline', $inner, null, $depth, $left);
            $prev = $kids[count($kids) - 1] ?? null;
            if ($c->type === 'text' && $prev !== null && $prev->type === 'text') {
                $prev->value = self::normalizeWhitespace($prev->value . $c->value);
            } else {
                $kids[] = $c;
            }
        }
        $nonEmpty = self::dropEmptyText($kids);
        return $comp['kind'] === 'text' ? self::trimEdges($nonEmpty) : $nonEmpty;
    }

    private static function checkRaw(mixed $raw): string
    {
        if (!is_string($raw) || str_contains($raw, '</Html>')) {
            throw new EditError('E_INVALID_VALUE', Messages::said('source-errors.edit.raw'));
        }
        if (preg_match(self::LONE_CR, $raw) === 1) {
            throw new EditError('E_LONE_CR', Messages::said('source-errors.value.line-break'));
        }
        return str_replace("\r\n", "\n", $raw);
    }

    // --------------------------------------------------------------- edits

    /** @return Node[] the nodes from the document down to the target */
    private static function walk(Document $doc, array $path): array
    {
        $chain = [$doc];
        $n = $doc;
        foreach ($path as $i) {
            if ($n->children === null || !is_int($i) || $i < 0 || $i >= count($n->children)) {
                throw new EditError('E_BAD_PATH', Messages::said('source-errors.edit.no-part', ['path' => (string) json_encode($path)]));
            }
            $n = $n->children[$i];
            $chain[] = $n;
        }
        return $chain;
    }

    /** @param Node[] $chain */
    private static function markAncestors(array $chain): void
    {
        foreach ($chain as $n) {
            $n->childrenDirty = true;
        }
    }

    private function blockParent(Document $doc, array $path): array
    {
        $chain = self::walk($doc, $path);
        $parent = $chain[count($chain) - 1];
        if ($parent->type !== 'document' && $this->kind($parent->type) !== 'container') {
            throw new EditError('E_NOT_ALLOWED_HERE', Messages::said('source-errors.edit.no-children', ['name' => $parent->type]));
        }
        return $chain;
    }

    /** @return array{0:Node[],1:Node,2:array} */
    private function elementAt(Document $doc, array $path): array
    {
        $chain = self::walk($doc, $path);
        $n = $chain[count($chain) - 1];
        $comp = $this->components[$n->type] ?? null;
        if ($comp === null) {
            throw new EditError('E_BAD_PATH', Messages::said('source-errors.edit.not-part', ['path' => (string) json_encode($path)]));
        }
        return [$chain, $n, $comp];
    }

    // Excludes inherited from inline ancestors, so setInline cannot nest Link in Link.
    private function inheritedExcludes(array $chain): array
    {
        $set = [];
        foreach ($chain as $n) {
            foreach ($this->components[$n->type]['excludes'] ?? [] as $x) {
                $set[] = $x;
            }
        }
        return array_values(array_unique($set));
    }

    private static function checkIndex(mixed $index, int $max): void
    {
        if (!is_int($index) || $index < 0 || $index > $max) {
            throw new EditError('E_BAD_PATH', Messages::said('source-errors.edit.index', ['index' => (string) json_encode($index)]));
        }
    }

    public function setProp(Document $doc, array $path, string $name, mixed $value): void
    {
        [$chain, $n, $comp] = $this->elementAt($doc, $path);
        $attr = self::findAttr($comp, $name);
        if ($attr === null) {
            throw new EditError('E_UNKNOWN_ATTRIBUTE', Messages::said('source-errors.edit.unknown-attribute', ['name' => $comp['name'], 'attribute' => $name]));
        }
        if ($value === null) {
            if ($attr['required'] ?? false) {
                throw new EditError('E_MISSING_ATTRIBUTE', Messages::said('source-errors.edit.keep-attribute', ['name' => $name]));
            }
            unset($n->props[$name]);
        } else {
            if (!is_string($value)) {
                throw new EditError('E_INVALID_VALUE', Messages::said('source-errors.edit.string', ['name' => $name]));
            }
            $problem = $this->checkValue($attr, $value);
            if ($problem !== null) {
                throw new EditError($problem[0], $problem[1]);
            }
            $n->props = self::orderProps($comp, array_merge($n->props, [$name => $value]));
        }
        $n->dirty = true;
        self::markAncestors(array_slice($chain, 0, -1));
    }

    public function insert(Document $doc, array $parentPath, mixed $index, mixed $json): void
    {
        $chain = $this->blockParent($doc, $parentPath);
        $parent = $chain[count($chain) - 1];
        self::checkIndex($index, count($parent->children));
        $left = $this->limits['nodes'] - self::total($doc);
        $node = $this->fromJSON($json, 'block', [], $parent->type, count($chain), $left);
        // At the end, an append: array_splice rebuilds the array, so many inserts would take quadratic time.
        if ($index === count($parent->children)) {
            $parent->children[] = $node;
        } else {
            array_splice($parent->children, $index, 0, [$node]);
        }
        $doc->nodeCount = $this->limits['nodes'] - $left;
        self::markAncestors($chain);
    }

    public function remove(Document $doc, array $path): void
    {
        if ($path === []) {
            throw new EditError('E_BAD_PATH', Messages::said('source-errors.edit.remove-page'));
        }
        $chain = $this->blockParent($doc, array_slice($path, 0, -1));
        $gone = self::walk($doc, $path)[count($path)];
        $count = self::total($doc);
        array_splice($chain[count($chain) - 1]->children, $path[count($path) - 1], 1);
        $doc->nodeCount = $count - self::countNodes([$gone]);
        self::markAncestors($chain);
    }

    public function move(Document $doc, array $fromPath, array $parentPath, mixed $index): void
    {
        if ($fromPath === []) {
            throw new EditError('E_BAD_PATH', Messages::said('source-errors.edit.move-page'));
        }
        $fromChain = $this->blockParent($doc, array_slice($fromPath, 0, -1));
        $moving = self::walk($doc, $fromPath)[count($fromPath)];
        $fromParent = $fromChain[count($fromChain) - 1];
        $fromIndex = $fromPath[count($fromPath) - 1];
        array_splice($fromParent->children, $fromIndex, 1);
        try {
            $toChain = $this->blockParent($doc, $parentPath);
            if (in_array($moving, $toChain, true)) {
                throw new EditError('E_BAD_PATH', Messages::said('source-errors.edit.move-inside'));
            }
            $to = $toChain[count($toChain) - 1];
            self::checkIndex($index, count($to->children));
            $movingComp = $this->components[$moving->type] ?? null;
            if ($movingComp !== null && !$this->placementOk($to->type, $movingComp)) {
                throw new EditError('E_NOT_ALLOWED_HERE', Messages::said('source-errors.edit.parent', ['name' => $moving->type, 'parent' => $to->type]));
            }
            // $to stands at level count($toChain) - 1; the moved part's deepest one goes that far below it.
            if (count($toChain) - 1 + self::heightOf($moving) > $this->limits['depth']) {
                throw new EditError('E_TOO_DEEP', $this->tooDeep);
            }
            $moving->leading = null;
            array_splice($to->children, $index, 0, [$moving]);
        } catch (EditError $e) {
            array_splice($fromParent->children, $fromIndex, 0, [$moving]);
            throw $e;
        }
        self::markAncestors($fromChain);
        self::markAncestors($toChain);
    }

    public function setInline(Document $doc, array $path, mixed $list): void
    {
        [$chain, $n, $comp] = $this->elementAt($doc, $path);
        if ($comp['kind'] !== 'text' && $comp['kind'] !== 'inline') {
            throw new EditError('E_NOT_ALLOWED_HERE', Messages::said('source-errors.edit.no-text', ['name' => $comp['name']]));
        }
        // The words replaced give back what their parts took.
        $left = $this->limits['nodes'] - (self::total($doc) - self::countNodes($n->children));
        $n->children = $this->inlineFromJSON($comp, $list, $this->inheritedExcludes(array_slice($chain, 0, -1)), count($chain), $left);
        $doc->nodeCount = $this->limits['nodes'] - $left;
        $n->contentDirty = true;
        self::markAncestors(array_slice($chain, 0, -1));
    }

    public function setRaw(Document $doc, array $path, mixed $raw): void
    {
        [$chain, $n, $comp] = $this->elementAt($doc, $path);
        if ($comp['kind'] !== 'raw') {
            throw new EditError('E_NOT_ALLOWED_HERE', Messages::said('source-errors.edit.not-html', ['name' => $comp['name']]));
        }
        $n->raw = self::checkRaw($raw);
        $n->contentDirty = true;
        self::markAncestors(array_slice($chain, 0, -1));
    }
}
