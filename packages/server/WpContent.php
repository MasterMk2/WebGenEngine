<?php
// A WordPress post's content made a WebGenEngine page's source (docs/design/wp-import.md §4): the
// block editor's markup (blocks between <!-- wp:… --> comments) or the classic editor's text (blank
// lines between paragraphs), read as HTML and walked into the components' JSON tree
// (source-format.md §10). Each block is put in with SourceFormat::insert, which checks every rule of
// the schema; what it refuses becomes plain text. Pictures are never fetched: each becomes the
// editor's placeholder photo, its old address kept in a comment and in the report. What cannot be
// made a component is kept as an Html box (sanitized here, and again when published) or left out,
// and every such place is said in the notes, with the heading it is under.

declare(strict_types=1);

namespace WebGenEngine\Server;

use WebGenEngine\Source\Document;
use WebGenEngine\Source\EditError;
use WebGenEngine\Source\HtmlSanitizer;
use WebGenEngine\Source\SourceFormat;

/**
 * A page that cannot be made: it grows too much when expanded ("too-big"), has too many elements or
 * parts ("too-many"), or its source is longer than a page's may be ("too-long").
 */
final class ContentTooBig extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}

final class WpContent
{
    /** The editor's placeholder photo (patterns.md §4): a page with one is not published from the editor. */
    public const PLACEHOLDER = 'sample/photo.svg';
    /** HTML this deep at most; deeper, the words only. */
    private const MAX_DEPTH = 40;
    /** Reusable blocks inside reusable blocks, this many at most. */
    private const MAX_EXPAND = 3;
    /** Notes about one page at most (the rest are counted). */
    private const MAX_NOTES = 200;
    /**
     * What expanding a page's reusable blocks and galleries may add, in bytes, and how many reusable
     * blocks it expands: past either, the page is not made ("too-big"). Without them a file of a few
     * kilobytes grew past any memory (a block referenced n times on three levels is n³ blocks).
     */
    private const MAX_EXPANDED = 4_000_000;
    private const MAX_EXPANSIONS = 200;
    /**
     * The same over all the pages of one file together (each page within its own could still add up
     * past any memory: a block of 1 MB twice in each of 300 posts): past either, no more pages are
     * made from the file ("too-big-file"; WpImport says the rest are left for another import).
     */
    private const MAX_EXPANDED_FILE = 32_000_000;
    private const MAX_EXPANSIONS_FILE = 2_000;
    /** Blocks a page refused together but not alone is put in one by one (time with their square) at most; more, it is not made. */
    private const MAX_ONE_BY_ONE = 2_000;
    /** Pictures of one [gallery] at most (its ids once each). */
    private const MAX_GALLERY = 100;
    /**
     * HTML elements one page is read from at most: past it, the page is not made ("too-many"). Less
     * where memory_limit is small (elementsFor): a page of 19,000 paragraphs ran 64 MB out.
     */
    public const MAX_ELEMENTS = 20_000;
    /** What one element read costs at most, in bytes (a picture, a comment and an Image; measured 2026-12-10: 5.2 KB; paragraphs 3.2 KB). */
    private const ELEMENT_BYTES = 5 * 1024;
    /** A heading said as where a note is, in characters at most (the report keeps one per note and picture). */
    private const MAX_NEAR = 80;
    /** A picture's old address in its comment and the report, in characters at most. */
    private const MAX_URL = 2048;

    /** What each kind of note tells the person who fixes the page (the screen shows them as they are). */
    public const MESSAGES = [
        'shortcode' => 'ショートコードを文字のまま残しました。同じ働きの部品に置き換えるか、削除してください',
        'html' => 'カスタム HTML を、エディタでは中を編集できない「HTML」の部品にしました。公開すると安全な部分だけが表示されます',
        'code' => 'コード・整形済みのテキストを、エディタでは中を編集できない「HTML」の部品にしました',
        'list-complex' => '入れ子のリストや、画像・表の入ったリストは、エディタでは中を編集できない「HTML」の部品にしました',
        'table-complex' => '結合したセルや、セルの中のリスト・画像がある表は、エディタでは中を編集できない「HTML」の部品にしました',
        'dl' => '定義リストを、エディタでは中を編集できない「HTML」の部品にしました',
        'dynamic' => 'WordPress が表示のたびに作るブロック（最新の投稿・アーカイブ・検索など）はインポートできません。必要なら部品で作成してください',
        'plugin-block' => 'プラグインのブロックは、中の文と画像だけをインポートしました。見た目は変わります',
        'reusable' => '再利用ブロックの中身を、この場所に展開しました',
        'reusable-missing' => '再利用ブロックの中身がファイルにありませんでした',
        'nextpage' => '改ページ（nextpage）を区切り線にしました',
        'embed' => 'この埋め込みは WebGenEngine で表示できないため、リンクにしました',
        'iframe' => 'この埋め込みはインポートできませんでした。YouTube と Google マップだけを埋め込めます',
        'media' => '音声・動画は旧サイトのファイルへのリンクにしました。旧サイトを止めると再生できなくなります',
        'file' => 'ファイルのボタンは旧サイトのアドレスのままです。「PDF を選択…」で差し替えてください',
        'old-link' => '旧サイトのページへのリンクです。インポートした記事・ページではないため、旧サイトのアドレスのままです',
        'old-file' => '旧サイトのファイル（PDF など）へのリンクです。旧サイトを止めると開けなくなります',
        'unsafe-link' => '使えない形のリンクを解除し、文字だけ残しました',
        'script' => 'スクリプト・スタイル・埋め込みのオブジェクトはインポートしませんでした',
        'form' => 'フォームはインポートしませんでした。お問い合わせフォームの部品で作成してください',
        'deep' => '入れ子が深すぎる部分を、文字だけの文章にしました（深すぎて読めないときは本文全体を文字だけにし、段組みやグループの入れ子が深すぎるときは外側の段組みやグループを外しました）',
        'heading1' => '本文の見出し 1 を見出し 2 にしました（見出し 1 はタイトルに使います）',
        'cover' => 'カバー（背景画像の上の文字）は、画像と文に分けました',
        'invalid' => '部品の決まりに合わなかった所を、文字だけにしました',
        'more' => 'ほかにも修正が必要な箇所があります（多すぎるため省きました）',
        'unread-block' => 'WordPress のブロックの区切りとして読めない所があります。そこから後の文や画像が抜けているかもしれないので、WordPress の元の記事と比べてください',
    ];

    /** Block-editor blocks that keep no HTML and say nothing of it (§4.2). */
    private const SILENT = ['core/more', 'core/spacer'];
    /** Core blocks that save their HTML: empty, there is nothing to say (an empty paragraph). Others empty are made when shown. */
    private const STATIC = ['core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/quote', 'core/image', 'core/gallery', 'core/table', 'core/separator', 'core/buttons', 'core/button', 'core/columns', 'core/column', 'core/group', 'core/cover', 'core/media-text', 'core/details', 'core/pullquote', 'core/verse', 'core/preformatted', 'core/code', 'core/embed', 'core/file', 'core/audio', 'core/video', 'core/freeform', 'core/missing', 'core/text-columns', 'core/subhead'];
    /** Elements that run inside a paragraph. */
    private const INLINE = ['a', 'abbr', 'b', 'bdi', 'bdo', 'big', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'font', 'i', 'img', 'ins', 'kbd', 'label', 'mark', 'q', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var', 'wbr', 'input', 'select', 'textarea'];
    /** Hosts whose bare address WordPress shows as an embed (a classic post's line of its own); said in the notes. */
    private const OEMBED = ['twitter.com', 'x.com', 'instagram.com', 'facebook.com', 'vimeo.com', 'tiktok.com', 'open.spotify.com', 'soundcloud.com', 'flickr.com', 'speakerdeck.com', 'slideshare.net', 'pinterest.com', 'reddit.com', 'tumblr.com', 'nicovideo.jp', 'www.nicovideo.jp'];
    /**
     * WordPress's block delimiter, as its default parser reads it (block-serialization-default-parser),
     * except that its attributes never hold "--": WordPress writes "--" in them as --, and
     * without it an attempt that finds no end read on to the end of the content each time (a post of
     * unclosed delimiters took seconds).
     */
    private const DELIMITER = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}-]+|-(?!-)|}+(?=})|(?!}\s+\/?-->)(?!--).)*+)?}\s+)?(?P<void>\/)?-->/s';
    /** The block-level tags of WordPress's wpautop. */
    private const AUTOP_BLOCKS = '(?:table|thead|tfoot|caption|col|colgroup|tbody|tr|td|th|div|dl|dd|dt|ul|ol|li|pre|form|map|area|blockquote|address|math|style|p|h[1-6]|hr|fieldset|legend|section|article|aside|hgroup|header|footer|nav|figure|figcaption|details|menu|summary)';

    /** @var array<string, list<string>> each component's excludes (schema.json) */
    private array $excludes = [];
    /** @var array<string, list<string>> the components a container takes, where it says (schema.json) */
    private array $children = [];
    /** @var array<string, string> each component's kind */
    private array $kinds = [];

    // The page being made.
    private array $notes = [];
    private int $dropped = 0;
    private array $images = [];
    private string $near = '';
    private string $nonce = '';
    private array $side = [];
    private bool $classic = false;
    private string $pageUrl = '';
    private int $itemId = 0;
    /** @var array<int, true> the reusable blocks being expanded now (one never expands itself) */
    private array $expanding = [];
    private bool $deepSaid = false;
    private int $expanded = 0;
    private int $expansions = 0;
    private int $elements = 0;
    /** Over all the pages made with this converter (one file's): never set back. */
    private int $fileExpanded = 0;
    private int $fileExpansions = 0;

    public function __construct(
        private readonly SourceFormat $format,
        private readonly HtmlSanitizer $sanitizer,
        /** @var array<int, array{url: string, alt: string, parent: int}> the export's attachments by id */
        private readonly array $attachments,
        /** @var array<int, string> the export's reusable blocks (wp_block) by id */
        private readonly array $reusable,
        /** @var \Closure(string): ?string an old address of the site to the new one of what was taken in, or null */
        private readonly \Closure $linkTo,
        /** @var list<string> the old site's hosts (lower case, without "www.") */
        private readonly array $oldHosts,
        /** The old site's address, for links written from its root */
        private readonly string $oldBase,
        /** HTML elements one page may be read from (elementsFor) */
        private readonly int $maxElements = self::MAX_ELEMENTS,
    ) {
        foreach ($format->schema()['components'] as $c) {
            $this->kinds[$c['name']] = $c['kind'];
            $this->excludes[$c['name']] = $c['excludes'] ?? [];
            if (isset($c['children'])) {
                $this->children[$c['name']] = $c['children'];
            }
        }
    }

    /**
     * The elements one page may be read from at this memory_limit: a quarter of it for one page, at
     * ELEMENT_BYTES each; MAX_ELEMENTS at most (and without a limit), 1,000 at least.
     */
    public static function elementsFor(string $memoryLimit): int
    {
        $bytes = WpImport::iniBytes($memoryLimit);
        if ($bytes === null || $bytes <= 0) {
            return self::MAX_ELEMENTS;
        }
        return max(1_000, min(self::MAX_ELEMENTS, intdiv(intdiv($bytes, 4), self::ELEMENT_BYTES)));
    }

    /** The sanitizer of the schema's Html box, as the renderer makes it. */
    public static function sanitizerFor(SourceFormat $format): HtmlSanitizer
    {
        $schema = $format->schema();
        foreach ($schema['components'] as $c) {
            if ($c['name'] === 'Html') {
                return new HtmlSanitizer($c['sanitize'], $schema['urlSchemes']);
            }
        }
        throw new \LogicException('the schema has no Html');
    }

    /**
     * The page: its title as its first heading (as the editor's new post), the featured picture,
     * then the content. Throws when the source made does not read back as it was written.
     *
     * @param array{url: string, alt: string}|null $featured
     * @return array{source: string, notes: list<array{kind: string, message: string, detail: string, near: string}>, images: list<array{url: string, alt: string, where: string, near: string}>}
     */
    public function page(string $title, string $content, string $width, ?array $featured, string $pageUrl, int $itemId): array
    {
        $this->notes = [];
        $this->dropped = 0;
        $this->images = [];
        $this->near = '';
        $this->side = [];
        $this->expanding = [];
        $this->deepSaid = false;
        $this->expanded = 0;
        $this->expansions = 0;
        $this->elements = 0;
        $this->nonce = bin2hex(random_bytes(6));
        $this->pageUrl = $pageUrl;
        $this->itemId = $itemId;

        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $blocks = [];
        if ($featured !== null) {
            $blocks = $this->picture($featured['url'], $featured['alt'], null, 'featured');
        }
        $html = $this->toHtml($content);
        if (trim($html) !== '') {
            array_push($blocks, ...$this->convert($html));
        }

        $heading = ['type' => 'Heading', 'props' => ['level' => '1'], 'children' => [['type' => 'text', 'value' => $title]]];
        $page = static fn (array $children): array => ['type' => 'Section', 'props' => ['padding' => 'lg', 'width' => $width], 'children' => [['type' => 'Stack', 'props' => ['gap' => 'md'], 'children' => $children]]];
        // All in one insert, checked once (inserting one by one takes time with the square of their number).
        $doc = $this->format->parse('');
        $oneByOne = false;
        try {
            $this->format->insert($doc, [], 0, $page([$heading, ...$blocks]));
        } catch (EditError $refused) {
            if ($refused->errorCode === 'E_TOO_MANY') {
                throw new ContentTooBig('too-many');
            }
            // Something refused: each block checked alone in a page of the same shape, what is refused
            // made to fit (a container's blocks, or its words), then all in one insert again.
            $fitted = [];
            foreach ($blocks as $block) {
                array_push($fitted, ...$this->fitted($block, $page, $heading));
            }
            $doc = $this->format->parse('');
            try {
                $this->format->insert($doc, [], 0, $page([$heading, ...$fitted]));
            } catch (EditError $again) {
                if ($again->errorCode === 'E_TOO_MANY') {
                    throw new ContentTooBig('too-many');
                }
                // Refused together, not alone (a rule over the whole page): one by one, for few blocks only.
                if (count($blocks) > self::MAX_ONE_BY_ONE) {
                    throw new \RuntimeException('a page refused as a whole, of too many blocks to put in one by one');
                }
                $oneByOne = true;
                $doc = $this->format->parse('');
                $this->format->insert($doc, [], 0, $page([$heading]));
                $at = 1;
                foreach ($blocks as $block) {
                    $this->place($doc, $block, $at);
                }
            }
        }
        $source = $this->format->serializeCanonical($doc);
        // Longer than the parser reads (schema.json's limits, Api's MAX_SOURCE): not made, said as too long.
        if (strlen($source) > $this->format->schema()['limits']['bytes']) {
            throw new ContentTooBig('too-long');
        }
        // A page Api could not open (checkSource): never made.
        if (!mb_check_encoding($source, 'UTF-8') || $this->format->serializeCanonical($this->format->parse($source)) !== $source) {
            throw new \RuntimeException('the page made does not read back as it was written');
        }
        if ($this->dropped > 0) {
            $this->notes[] = ['kind' => 'more', 'message' => self::MESSAGES['more'], 'detail' => $this->dropped . ' 件', 'near' => ''];
        }
        return ['source' => $source, 'notes' => $this->notes, 'images' => $this->images, 'oneByOne' => $oneByOne];
    }

    /**
     * $block as it may go in a page, checked alone in one of the same shape: itself; refused, a
     * container's blocks each made to fit (deeper than the format reads, its outer level goes and
     * it is said), or its words (said). Past the parts a page may have, the page is not made.
     *
     * @return list<array>
     */
    private function fitted(array $block, \Closure $page, array $heading): array
    {
        try {
            $this->format->insert($this->format->parse(''), [], 0, $page([$heading, $block]));
            return [$block];
        } catch (EditError $e) {
            if ($e->errorCode === 'E_TOO_MANY') {
                throw new ContentTooBig('too-many');
            }
            $error = $e;
        }
        if (($this->kinds[$block['type']] ?? '') === 'container') {
            if ($error->errorCode === 'E_TOO_DEEP' && !$this->deepSaid) {
                $this->note('deep');
                $this->deepSaid = true;
            }
            $out = [];
            foreach ($block['children'] ?? [] as $child) {
                if (in_array($this->kinds[$child['type']] ?? '', ['text'], true) && isset($this->children[$block['type']])) {
                    $child = ['type' => 'Text', 'children' => $child['children'] ?? []];
                }
                array_push($out, ...$this->fitted($child, $page, $heading));
            }
            return $out;
        }
        $this->note('invalid', $block['type'] . '（' . $error->errorCode . '）');
        $words = isset($block['children']) ? self::plain($block['children']) : '';
        return $words !== '' ? [['type' => 'Text', 'children' => [['type' => 'text', 'value' => $words]]]] : [];
    }

    // ------------------------------------------------------------ blocks and the classic editor's text

    /** The content as one piece of HTML: blocks put together (a few as placeholders), or the classic text with its paragraphs. */
    private function toHtml(string $content): string
    {
        $tree = $this->parseBlocks($content);
        if (array_filter($tree, static fn (array $b): bool => $b['name'] !== null) === []) {
            $this->classic = true;
            return self::autop($this->shortcodes(str_replace('<!--nextpage-->', $this->placeholder('nextpage', ''), $content)));
        }
        $this->classic = false;
        $html = '';
        foreach ($tree as $block) {
            // Words between blocks (a classic block's, or typed in the code editor) as WordPress shows them.
            $html .= $block['name'] === null && trim(strip_tags($block['inner'][0] ?? '')) !== '' ? self::autop($block['inner'][0]) : $this->blockHtml($block, 0);
        }
        return $this->shortcodes($html);
    }

    /**
     * The blocks of a content, as WordPress's default parser makes them: each block's name, its
     * attributes and what is in it (HTML and blocks, in order). HTML outside any block is a block
     * without a name. A closer that closes nothing is ignored; blocks left open are closed at the end.
     *
     * @return list<array{name: ?string, attrs: array, inner: list<string|array>}>
     */
    private function parseBlocks(string $doc): array
    {
        $this->unread($doc);
        $top = [];
        $stack = [];
        $offset = 0;
        $len = strlen($doc);
        $add = static function (array|string $x) use (&$top, &$stack): void {
            if ($stack === []) {
                $top[] = is_string($x) ? ['name' => null, 'attrs' => [], 'inner' => [$x]] : $x;
            } else {
                $stack[count($stack) - 1]['inner'][] = $x;
            }
        };
        while ($offset < $len) {
            $found = preg_match(self::DELIMITER, $doc, $m, PREG_OFFSET_CAPTURE, $offset);
            if ($found !== 1) {
                break;
            }
            $start = $m[0][1];
            if ($start > $offset) {
                $add(substr($doc, $offset, $start - $offset));
            }
            $offset = $start + strlen($m[0][0]);
            $name = (($m['namespace'][1] ?? -1) >= 0 && $m['namespace'][0] !== '' ? $m['namespace'][0] : 'core/') . $m['name'][0];
            $attrs = [];
            if (($m['attrs'][1] ?? -1) >= 0 && $m['attrs'][0] !== '') {
                $decoded = json_decode($m['attrs'][0], true, 32);
                $attrs = is_array($decoded) ? $decoded : [];
            }
            $closer = ($m['closer'][1] ?? -1) >= 0 && $m['closer'][0] === '/';
            $void = ($m['void'][1] ?? -1) >= 0 && $m['void'][0] === '/';
            if ($closer) {
                if ($stack !== [] && $stack[count($stack) - 1]['name'] === $name) {
                    // Popped first, then added: the closed block goes into the one around it.
                    $add(array_pop($stack));
                }
                continue;
            }
            $block = ['name' => $name, 'attrs' => $attrs, 'inner' => []];
            if ($void) {
                $add($block);
            } else {
                $stack[] = $block;
            }
        }
        if ($offset < $len) {
            $add(substr($doc, $offset));
        }
        while ($stack !== []) {
            $block = array_pop($stack);
            $add($block);
        }
        return $top;
    }

    /**
     * A "<!-- wp:" or "<!-- /wp:" the delimiter does not read (its attributes hold "--" or "-->", it is
     * cut short): what follows it may be read as a comment of HTML, and lost. Said once, with the
     * words where it is (review 2026-12-10). The delimiter is matched as parseBlocks matches it.
     */
    private function unread(string $doc): void
    {
        if (!str_contains($doc, 'wp:') || preg_match_all('#<!--\s+/?wp:[a-z]#', $doc, $all, PREG_OFFSET_CAPTURE) === 0) {
            return;
        }
        preg_match_all(self::DELIMITER, $doc, $read, PREG_OFFSET_CAPTURE);
        $starts = array_flip(array_column($read[0], 1));
        foreach ($all[0] as [, $at]) {
            if (!isset($starts[$at])) {
                $this->note('unread-block', trim((string) preg_replace('/\s+/u', ' ', mb_strcut($doc, $at, 120, 'UTF-8'))));
                return;
            }
        }
    }

    /** A block as HTML: what it saved, with its blocks inside, or a placeholder for what HTML cannot say. */
    private function blockHtml(array $block, int $expand): string
    {
        $name = $block['name'];
        $inner = function () use ($block, $expand): string {
            $html = '';
            foreach ($block['inner'] as $x) {
                $html .= is_string($x) ? $x : $this->blockHtml($x, $expand);
            }
            return $html;
        };
        if ($name === null) {
            return $inner();
        }
        switch ($name) {
            case 'core/html':
                return $this->placeholder('html', $inner());
            case 'core/shortcode':
                // As WordPress does with it: its text as a paragraph, the shortcodes then said where they are.
                return '<p>' . $inner() . '</p>';
            case 'core/nextpage':
                return $this->placeholder('nextpage', '');
            case 'core/block':
                $ref = is_int($block['attrs']['ref'] ?? null) ? $block['attrs']['ref'] : 0;
                if (!isset($this->reusable[$ref]) || isset($this->expanding[$ref]) || $expand >= self::MAX_EXPAND) {
                    return $this->placeholder('note', 'reusable-missing', '#' . $ref);
                }
                if (++$this->expansions > self::MAX_EXPANSIONS) {
                    throw new ContentTooBig('too-big');
                }
                if (++$this->fileExpansions > self::MAX_EXPANSIONS_FILE) {
                    throw new ContentTooBig('too-big-file');
                }
                $this->grow(strlen($this->reusable[$ref]));
                $this->expanding[$ref] = true;
                $html = $this->placeholder('note', 'reusable', '#' . $ref);
                foreach ($this->parseBlocks(str_replace(["\r\n", "\r"], "\n", $this->reusable[$ref])) as $b) {
                    $html .= $this->blockHtml($b, $expand + 1);
                }
                unset($this->expanding[$ref]);
                return $html;
        }
        if (in_array($name, self::SILENT, true)) {
            return $name === 'core/spacer' ? '' : $inner();
        }
        $html = $inner();
        // Empty: no words, no picture or frame, and none of this conversion's placeholders (a column with custom HTML in it).
        $empty = trim(strip_tags($html, '<img><iframe><hr><video><audio>')) === '' && !str_contains($html, 'data-wge-' . $this->nonce);
        if (!str_starts_with($name, 'core/')) {
            return $empty ? $this->placeholder('note', 'dynamic', $name) : $this->placeholder('plugin', $name, '', $html);
        }
        if ($empty) {
            return in_array($name, self::STATIC, true) ? '' : $this->placeholder('note', 'dynamic', $name);
        }
        return $html;
    }

    /**
     * Whether HTML has few enough elements to be read (else the page is not made, "too-many"): before
     * libxml reads it, from its "<" (an element has one or two; a tree of many elements is costly to
     * make), and after, the elements it made.
     */
    private function fewEnough(string|\DOMElement $html): void
    {
        $many = is_string($html) ? substr_count($html, '<') > 4 * $this->maxElements : $html->getElementsByTagName('*')->length > $this->maxElements;
        if ($many) {
            throw new ContentTooBig('too-many');
        }
    }

    /** Counts an element read (or a paragraph of words only); past MAX_ELEMENTS the page is not made. */
    private function count(): void
    {
        if (++$this->elements > $this->maxElements) {
            throw new ContentTooBig('too-many');
        }
    }

    /** Counts what expanding adds to the page; past MAX_EXPANDED the page is not made. */
    private function grow(int $bytes): void
    {
        $this->expanded += $bytes;
        $this->fileExpanded += $bytes;
        if ($this->expanded > self::MAX_EXPANDED) {
            throw new ContentTooBig('too-big');
        }
        if ($this->fileExpanded > self::MAX_EXPANDED_FILE) {
            throw new ContentTooBig('too-big-file');
        }
    }

    /** A placeholder element for later (the walk finds it by this conversion's own attribute). */
    private function placeholder(string $kind, string $value, string $detail = '', ?string $wrapped = null): string
    {
        $n = count($this->side);
        $this->side[$n] = ['kind' => $kind, 'value' => $value, 'detail' => $detail];
        return '<div data-wge-' . $this->nonce . '="' . $n . '">' . ($wrapped ?? '') . '</div>';
    }

    /** The classic editor's [caption], [gallery] and [embed] as HTML; other shortcodes stay as they are. */
    private function shortcodes(string $text): string
    {
        if (!str_contains($text, '[')) {
            return $text;
        }
        $text = preg_replace_callback('/\[caption([^\]]*)\](.*?)\[\/caption\]/s', fn (array $m): string => $this->captionHtml($m[1], $m[2]), $text) ?? $text;
        // Its attributes end at the next "[" too: one never closed would be read to the end each time.
        $text = preg_replace_callback('/(?<!\[)\[gallery((?:\s[^\[\]]*)?)\](?!\])/', fn (array $m): string => $this->galleryHtml($m[0], $m[1]), $text) ?? $text;
        return preg_replace_callback('/\[embed[^\]]*\](.*?)\[\/embed\]/s', fn (array $m): string => $this->placeholder('embed', trim(strip_tags($m[1]))), $text) ?? $text;
    }

    private function captionHtml(string $attrs, string $inner): string
    {
        $caption = self::attrs($attrs)['caption'] ?? '';
        if (preg_match('#^\s*((?:<a\s[^>]*>)?\s*<img\s[^>]*>\s*(?:</a>)?)(.*)$#is', $inner, $m) === 1) {
            return "\n\n<figure class=\"wp-caption\">" . $m[1] . '<figcaption>' . (trim($m[2]) !== '' ? $m[2] : htmlspecialchars($caption)) . "</figcaption></figure>\n\n";
        }
        return $inner;
    }

    private function galleryHtml(string $whole, string $attrs): string
    {
        $a = self::attrs($attrs);
        $ids = isset($a['ids']) ? array_map('intval', preg_split('/\s*,\s*/', trim($a['ids'])) ?: []) : array_keys(array_filter($this->attachments, fn (array $x): bool => $x['parent'] === $this->itemId && $this->itemId !== 0));
        // Each picture once, MAX_GALLERY at most; what they add counts against the page's expansion.
        $ids = array_slice(array_values(array_unique($ids)), 0, self::MAX_GALLERY);
        $figures = '';
        foreach ($ids as $id) {
            if (isset($this->attachments[$id])) {
                $figures .= '<figure class="wp-block-image"><img src="' . htmlspecialchars($this->attachments[$id]['url']) . '" alt="" class="wp-image-' . $id . '"></figure>';
            }
        }
        if ($figures === '') {
            return $whole;
        }
        $this->grow(strlen($figures));
        $columns = isset($a['columns']) && ctype_digit($a['columns']) ? (int) $a['columns'] : 3;
        return "\n\n<figure class=\"wp-block-gallery columns-{$columns}\">{$figures}</figure>\n\n";
    }

    /** A shortcode's attributes (name="value", name='value' or name=value). @return array<string, string> */
    private static function attrs(string $text): array
    {
        preg_match_all('/([A-Za-z_][\w-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s\'"\]]+))/', $text, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $out[strtolower($x[1])] = $x[2] !== '' ? $x[2] : (($x[3] ?? '') !== '' ? $x[3] : ($x[4] ?? ''));
        }
        return $out;
    }

    /**
     * The classic editor's text as WordPress shows it (wpautop, its main steps): a blank line is a
     * new paragraph, a line end inside one is a line break, block-level elements are not wrapped,
     * and what is in <pre> is left alone.
     */
    public static function autop(string $text): string
    {
        if (trim($text) === '') {
            return '';
        }
        $pre = [];
        $text = preg_replace_callback('#<pre\b.*?</pre>#is', static function (array $m) use (&$pre): string {
            $key = '<pre wp-pre-tag-' . count($pre) . '></pre>';
            $pre[$key] = $m[0];
            return $key;
        }, $text) ?? $text;
        $all = self::AUTOP_BLOCKS;
        $steps = [
            // Line ends inside a tag are spaces (WordPress keeps them apart the same way).
            static fn (string $t): ?string => preg_replace_callback('/<[^<>]*>/', static fn (array $m): string => str_replace("\n", ' ', $m[0]), $t),
            static fn (string $t): ?string => preg_replace('|<br\s*/?>\s*<br\s*/?>|i', "\n\n", $t),
            static fn (string $t): ?string => preg_replace('!(<' . $all . '[\s/>])!i', "\n\n$1", $t),
            static fn (string $t): ?string => preg_replace('!(</' . $all . '>)!i', "$1\n\n", $t),
            static fn (string $t): ?string => preg_replace("/\n\n+/", "\n\n", $t),
        ];
        $text .= "\n";
        foreach ($steps as $step) {
            $text = $step($text) ?? $text;
        }
        $out = '';
        foreach (preg_split('/\n\s*\n/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $out .= '<p>' . trim($part, "\n") . "</p>\n";
        }
        $steps = [
            ['|<p>\s*</p>|', ''],
            ['!<p>([^<]+)</(div|address|form)>!', '<p>$1</p></$2>'],
            ['!<p>\s*(</?' . $all . '[^>]*>)\s*</p>!i', '$1'],
            ['|<p>(<li.+?)</p>|i', '$1'],
            ['|<p><blockquote([^>]*)>|i', '<blockquote$1><p>'],
            ['|</blockquote></p>|i', '</p></blockquote>'],
            ['!<p>\s*(</?' . $all . '[^>]*>)!i', '$1'],
            ['!(</?' . $all . '[^>]*>)\s*</p>!i', '$1'],
            ['|(?<!<br />)\s*\n|', "<br />\n"],
            ['!(</?' . $all . '[^>]*>)\s*<br />!i', '$1'],
            ['!<br />(\s*</?(?:p|li|div|dl|dd|dt|th|pre|td|ul|ol)[^>]*>)!i', '$1'],
            ["|\n</p>$|", '</p>'],
        ];
        foreach ($steps as [$pattern, $to]) {
            $out = preg_replace($pattern, $to, $out) ?? $out;
        }
        return $pre === [] ? $out : strtr($out, $pre);
    }

    // ------------------------------------------------------------ HTML to components

    /** @return list<array> */
    private function convert(string $html): array
    {
        $this->fewEnough($html);
        [$body, $whole] = $this->body($html);
        $this->fewEnough($body);
        return $whole ? $this->blocks($body, 0) : $this->wordsOnly($html);
    }

    /**
     * HTML read as a page's body (UTF-8; nothing from outside), and whether it was read whole: libxml
     * stops at its own limit of depth (256) with a fatal error, and nothing after that point is in
     * the body. Its other errors (tags HTML 4 does not know, stray end tags) are kept quiet.
     *
     * @return array{0: \DOMElement, 1: bool}
     */
    private function body(string $html): array
    {
        $doc = new \DOMDocument();
        // A post is a part of a page: its own <html>, <head>, <body> or DOCTYPE (an end tag of one would
        // end the reading there, and what came after was lost) are taken out first.
        $html = preg_replace('#<!DOCTYPE[^>]*>|</?(?:html|head|body)\b[^>]*>#i', '', $html) ?? $html;
        // libxml's complaints go by, looked at one at a time, never kept: libxml 2.9 makes one for each
        // bare "&" or attribute said again, and PHP kept them all (450,000 "&" in a post ran 128 MB out
        // and the answer was a 500, 2026-12-10). Whether it read to the end is told by a mark there:
        // missing, with libxml saying it stopped (its limit of depth), the rest is not in the body. An
        // element whose words run to the end (an unclosed <script>) takes the mark in too, read whole.
        $mark = 'wge-end-' . $this->nonce;
        $stopped = false;
        $previous = libxml_use_internal_errors(false);
        set_error_handler(static function (int $level, string $message) use (&$stopped): bool {
            $stopped = $stopped || preg_match('/Excessive depth|Huge input lookup|Memory allocation failed/i', $message) === 1;
            return true;
        });
        try {
            $doc->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '<div id="' . $mark . '"></div></body></html>', LIBXML_NONET);
        } finally {
            restore_error_handler();
            libxml_use_internal_errors($previous);
        }
        $end = $doc->getElementById($mark);
        $whole = $end !== null || !$stopped;
        $end?->parentNode?->removeChild($end);
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body instanceof \DOMElement) {
            $body = $doc->createElement('body');
        }
        // Anything the parser put after the body (a stray </body> in the content) is the content too.
        for ($n = $body->nextSibling; $n !== null; $n = $next) {
            $next = $n->nextSibling;
            $body->appendChild($n);
        }
        return [$body, $whole];
    }

    /**
     * HTML too deep to be read as HTML: all its words, a paragraph for each block-level element
     * and a line break for each <br>, so that nothing is lost without a word (said as "deep").
     *
     * @return list<array>
     */
    private function wordsOnly(string $html): array
    {
        if (!$this->deepSaid) {
            $this->note('deep');
            $this->deepSaid = true;
        }
        $html = preg_replace('#<br\b[^>]*>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</?(?:p|div|h[1-6]|li|tr|td|th|blockquote|section|article|aside|figure|figcaption|table|ul|ol|dl|dt|dd|pre|details|summary|header|footer|nav)\b[^>]*>#i', "\n\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $out = [];
        foreach (preg_split('/\n\s*\n/', $text) ?: [] as $part) {
            $this->count();
            $words = [];
            foreach (explode("\n", trim($part)) as $i => $line) {
                if ($i > 0) {
                    $words[] = ['type' => 'Br'];
                }
                $words[] = $this->text($line);
            }
            if ($this->visible($words)) {
                $out[] = ['type' => 'Text', 'children' => $words];
            }
        }
        return $out;
    }

    /**
     * The blocks in an element: words and inline elements gather into paragraphs, block-level ones
     * end them.
     *
     * @return list<array>
     */
    private function blocks(\DOMNode $parent, int $depth): array
    {
        $out = [];
        $inline = [];
        foreach (iterator_to_array($parent->childNodes) as $n) {
            if ($n instanceof \DOMText) {
                $inline[] = $this->text($n->data);
                continue;
            }
            if (!$n instanceof \DOMElement) {
                continue;
            }
            $this->count();
            $tag = strtolower($n->tagName);
            if (!$this->isPlaceholder($n) && in_array($tag, self::INLINE, true) && !$this->hasBlocks($n)) {
                array_push($inline, ...$this->inline($n, [], $depth + 1, null));
                continue;
            }
            array_push($out, ...$this->paragraph($inline));
            $inline = [];
            array_push($out, ...($this->isPlaceholder($n) ? $this->fromPlaceholder($n, $depth) : $this->block($n, $depth + 1)));
        }
        array_push($out, ...$this->paragraph($inline));
        return $out;
    }

    /** @return list<array> */
    private function block(\DOMElement $el, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return $this->deep($el);
        }
        $tag = strtolower($el->tagName);
        $class = ' ' . strtolower(preg_replace('/\s+/', ' ', $el->getAttribute('class')) ?? '') . ' ';
        if ($tag === 'p' || $tag === 'address') {
            return $this->paragraph($this->inlineOf($el, [], $depth));
        }
        if (preg_match('/^h([1-6])$/D', $tag, $m) === 1) {
            return $this->heading($el, (int) $m[1], $depth);
        }
        switch ($tag) {
            case 'ul':
            case 'ol':
                return $this->listOf($el, $depth);
            case 'blockquote':
                return $this->quote($el, $depth);
            case 'hr':
                return [['type' => 'Divider']];
            case 'table':
                return $this->table($el, $depth);
            case 'figure':
                return $this->figure($el, $class, $depth);
            case 'img':
                return $this->image($el, null);
            case 'iframe':
                return $this->iframe($el);
            case 'video':
            case 'audio':
                return $this->mediaLink($el);
            case 'pre':
                return str_contains($class, ' wp-block-verse ') ? $this->verse($el) : $this->htmlBox($el, 'code');
            case 'details':
                return $this->details($el, $depth);
            case 'dl':
                return $this->htmlBox($el, 'dl');
            case 'form':
            case 'fieldset':
            case 'button':
                $this->note('form');
                return [];
            case 'script':
            case 'style':
            case 'noscript':
            case 'template':
            case 'object':
            case 'embed':
            case 'svg':
            case 'math':
            case 'canvas':
                $this->note('script', $tag);
                return [];
            case 'head':
            case 'title':
            case 'meta':
            case 'link':
            case 'base':
                return [];
        }
        if (str_contains($class, ' wp-block-columns ')) {
            return $this->columns($el, $depth);
        }
        if (str_contains($class, ' wp-block-buttons ') || str_contains($class, ' wp-block-button ')) {
            return $this->buttons($el, $depth);
        }
        if (str_contains($class, ' wp-block-media-text ')) {
            return $this->mediaText($el, $class, $depth);
        }
        if (str_contains($class, ' wp-block-cover ')) {
            return $this->cover($el, $depth);
        }
        if (str_contains($class, ' wp-block-file ')) {
            return $this->file($el);
        }
        if (str_contains($class, ' wp-block-spacer ')) {
            return [];
        }
        // A group, a div, a section…: what is in it (its colours and spacing are the theme's now).
        return $this->blocks($el, $depth);
    }

    private function heading(\DOMElement $el, int $level, int $depth): array
    {
        [$words, $after] = $this->apart($this->inlineOf($el, [], $depth));
        $out = [];
        if ($this->visible($words)) {
            if ($level === 1) {
                $this->note('heading1');
                $level = 2;
            }
            $near = self::plain($words);
            $this->near = mb_strlen($near) > self::MAX_NEAR ? mb_substr($near, 0, self::MAX_NEAR - 1) . '…' : $near;
            $out[] = ['type' => 'Heading', 'props' => ['level' => (string) $level], 'children' => $words];
        }
        return [...$out, ...$after];
    }

    private function listOf(\DOMElement $el, int $depth): array
    {
        $items = [];
        foreach ($el->childNodes as $li) {
            if (!$li instanceof \DOMElement) {
                continue;
            }
            if (strtolower($li->tagName) !== 'li' || $this->has($li, ['ul', 'ol', 'table', 'img', 'iframe', 'figure', 'blockquote', 'pre', 'video', 'audio', 'dl', 'details'])) {
                return $this->htmlBox($el, 'list-complex');
            }
            $words = $this->flow($li, [], $depth);
            if ($this->visible($words)) {
                $items[] = ['type' => 'ListItem', 'children' => $words];
            }
        }
        if ($items === []) {
            return [];
        }
        return [['type' => 'List', 'props' => strtolower($el->tagName) === 'ol' ? ['ordered' => 'true'] : [], 'children' => $items]];
    }

    private function quote(\DOMElement $el, int $depth, string $source = ''): array
    {
        foreach (iterator_to_array($el->childNodes) as $c) {
            if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), ['cite', 'footer', 'figcaption'], true)) {
                $source = trim($source . ' ' . self::words($c->textContent));
                $el->removeChild($c);
            }
        }
        [$in, $spill] = $this->fit($this->blocks($el, $depth), 'Quote');
        if ($in === [] && $source === '') {
            return $spill;
        }
        $props = [];
        if ($source !== '') {
            $props['source'] = $source;
        }
        $cite = $el->getAttribute('cite');
        if ($cite !== '' && ($href = $this->href($cite)) !== null && !str_starts_with($href, '#')) {
            $props['cite'] = $href;
        }
        return [['type' => 'Quote', 'props' => $props, 'children' => $in], ...$spill];
    }

    private function details(\DOMElement $el, int $depth): array
    {
        $summary = '';
        foreach (iterator_to_array($el->childNodes) as $c) {
            if ($c instanceof \DOMElement && strtolower($c->tagName) === 'summary') {
                $summary = $summary !== '' ? $summary : self::words($c->textContent);
                $el->removeChild($c);
            }
        }
        [$in, $spill] = $this->fit($this->blocks($el, $depth), 'Details');
        $props = ['summary' => $summary !== '' ? $summary : '詳細'];
        if ($el->hasAttribute('open')) {
            $props['open'] = 'true';
        }
        return [['type' => 'Details', 'props' => $props, 'children' => $in], ...$spill];
    }

    private function table(\DOMElement $el, int $depth): array
    {
        $rows = [];
        $caption = '';
        $complex = false;
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMElement && strtolower($c->tagName) === 'caption') {
                $caption = self::words($c->textContent);
            }
        }
        foreach ($this->rowsOf($el) as [$tr, $section]) {
            $cells = [];
            foreach ($tr->childNodes as $c) {
                if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), ['th', 'td'], true)) {
                    $cells[] = $c;
                }
            }
            if ($cells === []) {
                continue;
            }
            $allHead = array_filter($cells, static fn (\DOMElement $c): bool => strtolower($c->tagName) === 'td') === [];
            $row = [];
            foreach ($cells as $i => $c) {
                if ((int) $c->getAttribute('colspan') > 1 || (int) $c->getAttribute('rowspan') > 1 || $this->has($c, ['ul', 'ol', 'table', 'img', 'iframe', 'figure', 'blockquote', 'pre', 'video', 'audio', 'dl', 'details'])) {
                    $complex = true;
                    break 2;
                }
                $words = $this->flow($c, [], $depth);
                if (strtolower($c->tagName) === 'th') {
                    $scope = $section === 'thead' || $allHead ? 'col' : ($i === 0 ? 'row' : 'col');
                    $row[] = ['type' => 'HeaderCell', 'props' => ['scope' => $scope], 'children' => $words];
                } else {
                    $row[] = ['type' => 'Cell', 'children' => $words];
                }
            }
            $rows[] = ['type' => 'Row', 'children' => $row];
        }
        if ($complex) {
            return $this->htmlBox($el, 'table-complex');
        }
        if ($rows === []) {
            return [];
        }
        return [['type' => 'Table', 'children' => $rows], ...$this->caption($caption)];
    }

    /** The rows of a table (not of a table in it), each with the part it is in. @return list<array{0: \DOMElement, 1: string}> */
    private function rowsOf(\DOMElement $table): array
    {
        $rows = [];
        foreach ($table->childNodes as $c) {
            if (!$c instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($c->tagName);
            if ($tag === 'tr') {
                $rows[] = [$c, 'tbody'];
            } elseif (in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                foreach ($c->childNodes as $tr) {
                    if ($tr instanceof \DOMElement && strtolower($tr->tagName) === 'tr') {
                        $rows[] = [$tr, $tag];
                    }
                }
            }
        }
        return $rows;
    }

    private function figure(\DOMElement $el, string $class, int $depth): array
    {
        $caption = '';
        foreach (iterator_to_array($el->childNodes) as $c) {
            if ($c instanceof \DOMElement && strtolower($c->tagName) === 'figcaption') {
                $caption = self::words($c->textContent);
                $el->removeChild($c);
            }
        }
        if (str_contains($class, ' wp-block-gallery ') || str_contains($class, ' gallery ')) {
            return [...$this->gallery($el, $class), ...$this->caption($caption)];
        }
        if (str_contains($class, ' wp-block-embed ')) {
            $url = '';
            if (preg_match('#https?://[^\s<>"]+#', $el->textContent, $m) === 1) {
                $url = $m[0];
            }
            if ($url === '') {
                return $this->blocks($el, $depth);
            }
            return [...$this->embedFrom($url, '', true), ...$this->caption($caption)];
        }
        $table = $this->first($el, 'table');
        if ($table !== null) {
            return [...$this->table($table, $depth), ...$this->caption($caption)];
        }
        $quote = $this->first($el, 'blockquote');
        if ($quote !== null) {
            return $this->quote($quote, $depth, $caption);
        }
        $media = $this->first($el, 'video') ?? $this->first($el, 'audio');
        if ($media !== null) {
            return [...$this->mediaLink($media), ...$this->caption($caption)];
        }
        $img = $this->first($el, 'img');
        if ($img !== null) {
            return [...$this->image($img, self::linkAround($img)), ...$this->caption($caption)];
        }
        return [...$this->blocks($el, $depth), ...$this->caption($caption)];
    }

    /** A picture's or a table's caption: small, quiet words under it. */
    private function caption(string $words): array
    {
        return $words === '' ? [] : [['type' => 'Text', 'props' => ['size' => 'sm', 'tone' => 'muted'], 'children' => [$this->text($words)]]];
    }

    private function gallery(\DOMElement $el, string $class): array
    {
        $cells = [];
        foreach (iterator_to_array($el->getElementsByTagName('img')) as $img) {
            array_push($cells, ...$this->image($img, self::linkAround($img)));
        }
        if ($cells === []) {
            return [];
        }
        $count = count(array_filter($cells, static fn (array $c): bool => $c['type'] === 'Image'));
        $columns = preg_match('/ columns-([0-9]+) /', $class, $m) === 1 ? (int) $m[1] : min(3, $count);
        return [['type' => 'Grid', 'props' => ['columns' => (string) max(1, min(6, $columns)), 'gap' => 'sm'], 'children' => $cells]];
    }

    private function columns(\DOMElement $el, int $depth): array
    {
        $cells = [];
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMElement) {
                $cells[] = ['type' => 'Stack', 'props' => ['gap' => 'md'], 'children' => $this->blocks($c, $depth)];
            }
        }
        if ($cells === []) {
            return [];
        }
        return [['type' => 'Grid', 'props' => ['columns' => (string) min(6, count($cells))], 'children' => $cells]];
    }

    private function buttons(\DOMElement $el, int $depth): array
    {
        $out = [];
        foreach (iterator_to_array($el->getElementsByTagName('a')) as $a) {
            [$words] = $this->apart($this->inlineOf($a, $this->excludes['Button'], $depth));
            if (!$this->visible($words)) {
                continue;
            }
            $raw = $a->getAttribute('href');
            $href = $raw !== '' ? $this->href($raw) : null;
            if ($href === null) {
                $out[] = ['type' => 'Text', 'children' => $words];
                continue;
            }
            $props = ['href' => $href];
            if ($this->closestClass($a, 'is-style-outline', $el)) {
                $props['variant'] = 'secondary';
            }
            if (strtolower($a->getAttribute('target')) === '_blank') {
                $props['target'] = '_blank';
            }
            $out[] = ['type' => 'Button', 'props' => $props, 'children' => $words];
        }
        return $out === [] ? [] : [['type' => 'Stack', 'props' => ['direction' => 'horizontal', 'gap' => 'sm'], 'children' => $out]];
    }

    private function mediaText(\DOMElement $el, string $class, int $depth): array
    {
        $media = [];
        $words = [];
        foreach ($el->childNodes as $c) {
            if (!$c instanceof \DOMElement) {
                continue;
            }
            $cc = ' ' . strtolower($c->getAttribute('class')) . ' ';
            if (str_contains($cc, ' wp-block-media-text__media ')) {
                $img = $this->first($c, 'img');
                $video = $this->first($c, 'video');
                $media = $img !== null ? $this->image($img, self::linkAround($img)) : ($video !== null ? $this->mediaLink($video) : []);
            } else {
                array_push($words, ...$this->blocks($c, $depth));
            }
        }
        $cells = [['type' => 'Stack', 'props' => ['gap' => 'md'], 'children' => $media], ['type' => 'Stack', 'props' => ['gap' => 'md'], 'children' => $words]];
        if (str_contains($class, ' has-media-on-the-right ')) {
            $cells = array_reverse($cells);
        }
        return [['type' => 'Grid', 'props' => ['columns' => '2'], 'children' => $cells]];
    }

    private function cover(\DOMElement $el, int $depth): array
    {
        $this->note('cover');
        $out = [];
        $img = null;
        foreach (iterator_to_array($el->getElementsByTagName('img')) as $i) {
            if (str_contains(' ' . strtolower($i->getAttribute('class')) . ' ', ' wp-block-cover__image-background ')) {
                $img = $i;
                break;
            }
        }
        if ($img !== null) {
            $out = $this->image($img, null);
            $img->parentNode?->removeChild($img);
        } elseif (preg_match('/background-image\s*:\s*url\(\s*[\'"]?([^\'")]+)/i', $el->getAttribute('style'), $m) === 1) {
            $out = $this->picture((string) $this->resolve(html_entity_decode($m[1])), '', null, 'body');
        }
        return [...$out, ...$this->blocks($el, $depth)];
    }

    private function file(\DOMElement $el): array
    {
        $link = null;
        foreach ($el->getElementsByTagName('a') as $a) {
            if (!str_contains(' ' . strtolower($a->getAttribute('class')) . ' ', ' wp-block-file__button ')) {
                $link = $a;
                break;
            }
        }
        $link ??= $this->first($el, 'a');
        if ($link === null) {
            return [];
        }
        $abs = $this->resolve($link->getAttribute('href'));
        $label = self::words($link->textContent);
        $this->note('file', (string) $abs);
        $href = $abs === null ? null : self::cleanUrl($abs);
        if ($label === '') {
            $label = $abs !== null ? self::decoded(basename((string) parse_url($abs, PHP_URL_PATH))) : '';
        }
        if ($label === '') {
            return [];
        }
        return $href === null ? [['type' => 'Text', 'children' => [$this->text($label)]]] : [['type' => 'Stack', 'props' => ['direction' => 'horizontal', 'gap' => 'sm'], 'children' => [['type' => 'Button', 'props' => ['href' => $href], 'children' => [$this->text($label)]]]]];
    }

    private function verse(\DOMElement $el): array
    {
        $words = [];
        foreach (explode("\n", trim($el->textContent, "\n")) as $i => $line) {
            if ($i > 0) {
                $words[] = ['type' => 'Br'];
            }
            $words[] = $this->text($line);
        }
        return $this->visible($words) ? [['type' => 'Text', 'children' => $words]] : [];
    }

    /** Deeper than MAX_DEPTH: its words only. */
    private function deep(\DOMElement $el): array
    {
        if (!$this->deepSaid) {
            $this->note('deep');
            $this->deepSaid = true;
        }
        $words = [$this->text($el->textContent)];
        return $this->visible($words) ? [['type' => 'Text', 'children' => $words]] : [];
    }

    // ------------------------------------------------------------ pictures, embeds, files

    /** A picture: the placeholder photo, its old address in the comment above it and in the report. */
    private function image(\DOMElement $img, ?string $link, string $where = 'body'): array
    {
        $src = trim($img->getAttribute('src'));
        foreach (['data-src', 'data-lazy-src', 'data-original'] as $lazy) {
            if (($src === '' || str_starts_with($src, 'data:')) && $img->getAttribute($lazy) !== '') {
                $src = trim($img->getAttribute($lazy));
            }
        }
        $abs = str_starts_with($src, 'data:') ? null : $this->resolve($src);
        $attachment = preg_match('/(?:^|\s)wp-image-([0-9]+)(?:\s|$)/', $img->getAttribute('class'), $m) === 1 ? ($this->attachments[(int) $m[1]] ?? null) : null;
        $url = $attachment['url'] ?? $abs ?? '';
        $alt = self::words($img->getAttribute('alt'));
        if ($alt === '' && $attachment !== null) {
            $alt = self::words($attachment['alt']);
        }
        return $this->picture($url, $alt, $link, $where);
    }

    /** @return list<array> the comment and the placeholder photo */
    private function picture(string $url, string $alt, ?string $link, string $where): array
    {
        $url = self::utf8($url);
        if (mb_strlen($url) > self::MAX_URL) {
            $url = mb_substr($url, 0, self::MAX_URL - 1) . '…';
        }
        $this->images[] = ['url' => $url, 'alt' => $alt, 'where' => $where, 'near' => $this->near];
        $props = ['src' => self::PLACEHOLDER, 'alt' => $alt];
        $href = $link === null ? null : $this->imageLink($link);
        if ($href !== null) {
            $props['href'] = $href;
        }
        // Control characters out first: taking a line end out of "--\n>" afterwards would make the "-->" a comment cannot hold.
        $said = $url === '' ? '（アドレスなし）' : str_replace('-->', '--%3E', (string) preg_replace('/[\x00-\x1f\x7f]/', '', $url));
        return [
            ['type' => 'comment', 'value' => ' WordPress の画像' . ($where === 'featured' ? '（アイキャッチ）' : '') . ': ' . $said . ' '],
            ['type' => 'Image', 'props' => $props],
        ];
    }

    /** Where a picture's link goes: kept for a page, not for the picture's own file or its attachment page. */
    private function imageLink(string $raw): ?string
    {
        $abs = $this->resolve($raw);
        if ($abs === null) {
            return null;
        }
        $path = strtolower((string) parse_url($abs, PHP_URL_PATH));
        $query = (string) parse_url($abs, PHP_URL_QUERY);
        if (preg_match('/\.(?:jpe?g|png|gif|webp|bmp|svg|avif|heic)$/D', $path) === 1 || str_contains($path, '/wp-content/') || str_contains($path, '/attachment/') || str_contains($query, 'attachment_id=')) {
            return null;
        }
        return $this->href($raw);
    }

    private function iframe(\DOMElement $el): array
    {
        $src = trim($el->getAttribute('src'));
        if (str_starts_with($src, '//')) {
            $src = 'https:' . $src;
        }
        $title = self::words($el->getAttribute('title'));
        if (self::youtube($src) !== null || self::map($src) !== null) {
            return $this->embedFrom($src, $title, false);
        }
        $this->note('iframe', $src);
        return preg_match('#^https?://#i', $src) === 1 && ($href = self::cleanUrl($src)) !== null
            ? [['type' => 'Text', 'children' => [['type' => 'Link', 'props' => ['href' => $href], 'children' => [$this->text($src)]]]]]
            : [];
    }

    /** An address to show embedded: a YouTube video or a Google map, else a link to it ($say: and the note). */
    private function embedFrom(string $url, string $title, bool $say): array
    {
        $youtube = self::youtube($url);
        if ($youtube !== null) {
            return [['type' => 'Embed', 'props' => ['src' => $youtube, 'title' => $title !== '' ? $title : 'YouTube の動画']]];
        }
        $map = self::map($url);
        if ($map !== null) {
            return [['type' => 'Embed', 'props' => ['src' => $map, 'title' => $title !== '' ? $title : '地図']]];
        }
        if ($say) {
            $this->note('embed', $url);
        }
        $href = preg_match('#^https?://#i', $url) === 1 ? self::cleanUrl($url) : null;
        return $href === null ? [] : [['type' => 'Text', 'children' => [['type' => 'Link', 'props' => ['href' => $href], 'children' => [$this->text($url)]]]]];
    }

    private function mediaLink(\DOMElement $el): array
    {
        $src = $el->getAttribute('src');
        if ($src === '') {
            $source = $this->first($el, 'source');
            $src = $source?->getAttribute('src') ?? '';
        }
        $abs = $src === '' ? null : $this->resolve($src);
        $this->note('media', (string) $abs);
        $href = $abs === null ? null : self::cleanUrl($abs);
        if ($href === null) {
            return [];
        }
        $label = self::decoded(basename((string) parse_url($href, PHP_URL_PATH)));
        $label = (strtolower($el->tagName) === 'audio' ? '音声' : '動画') . ($label !== '' ? '：' . $label : '');
        return [['type' => 'Text', 'children' => [['type' => 'Link', 'props' => ['href' => $href], 'children' => [$this->text($label)]]]]];
    }

    /** The address of a YouTube video as WGE embeds it (rendering.md §7.17), or null. */
    public static function youtube(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? 'https'), ['http', 'https'], true)) {
            return null;
        }
        $host = preg_replace('/^(?:www\.|m\.)/', '', strtolower($parts['host'] ?? ''));
        $path = $parts['path'] ?? '';
        parse_str($parts['query'] ?? '', $query);
        $id = null;
        if ($host === 'youtu.be') {
            $id = explode('/', ltrim($path, '/'))[0];
        } elseif ($host === 'youtube.com' || $host === 'youtube-nocookie.com') {
            if ($path === '/watch') {
                $id = is_string($query['v'] ?? null) ? $query['v'] : null;
            } elseif (preg_match('#^/(?:embed|shorts|live|v)/([^/]+)#', $path, $m) === 1) {
                $id = $m[1];
            }
        }
        if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{11}$/D', $id) !== 1) {
            return null;
        }
        $time = $query['start'] ?? $query['t'] ?? null;
        if ($time === null && preg_match('/(?:^|&)t=([0-9hms]+)/', $parts['fragment'] ?? '', $m) === 1) {
            $time = $m[1];
        }
        $seconds = 0;
        if (is_string($time) && preg_match('/^([0-9]+)s?$/D', $time, $m) === 1) {
            $seconds = (int) $m[1];
        } elseif (is_string($time) && preg_match('/^(?:([0-9]+)h)?(?:([0-9]+)m)?(?:([0-9]+)s)?$/D', $time, $m) === 1) {
            $seconds = (int) ($m[1] ?? 0) * 3600 + (int) ($m[2] ?? 0) * 60 + (int) ($m[3] ?? 0);
        }
        return 'https://www.youtube-nocookie.com/embed/' . $id . ($seconds >= 1 && $seconds <= 999_999 ? '?start=' . $seconds : '');
    }

    /** A Google map's embedded address as the schema's embedSources take it, or null. */
    public static function map(string $url): ?string
    {
        $url = trim($url);
        $url = preg_replace('#^http://#', 'https://', $url) ?? $url;
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return null;
        }
        return str_starts_with($url, 'https://www.google.com/maps/embed?') || str_starts_with($url, 'https://maps.google.com/maps?') ? $url : null;
    }

    // ------------------------------------------------------------ boxes of HTML and placeholders

    /**
     * The element as an Html box (sanitized), its pictures taken out and put after it as placeholder
     * photos. With nothing left to show (a script, a form…), no box: said as $emptyKind, if any.
     */
    private function htmlBox(\DOMElement $el, string $kind, ?string $emptyKind = null): array
    {
        // The pictures and links are taken from what the sanitizer gives, never from libxml's tree:
        // the two may read the same HTML differently ("<!-->" ends a comment for a browser and the
        // sanitizer, not for libxml 2.9), and what is published is the sanitizer's. Its output is
        // regular (lower-case names, every value in "…" with & < > " escaped, < in words escaped).
        // The mark body() put at the end is never given (libxml 2.9 may have read it into a comment).
        $given = str_replace('<div id="wge-end-' . $this->nonce . '"></div>', '', (string) $el->ownerDocument?->saveHTML($el));
        $this->unsafeLinks($given);
        // A CR the sanitizer writes back (from "&#13;", in an attribute too) is refused by the format,
        // which then sent the whole page to the slow way: a line end, as in the content.
        $raw = str_replace(["\r\n", "\r"], "\n", trim($this->sanitizer->sanitize($given)));
        $pictures = [];
        $raw = (string) preg_replace_callback('#<img\b([^>]*)>#', function (array $m) use (&$pictures): string {
            $attrs = self::sanitizedAttributes($m[1]);
            $src = trim($attrs['src'] ?? '');
            array_push($pictures, ...$this->picture($src === '' ? '' : (string) $this->resolve($src), self::words($attrs['alt'] ?? ''), null, 'body'));
            return '';
        }, $raw);
        // Every link's href, wherever it is among its attributes (a value never holds a bare ").
        $raw = (string) preg_replace_callback('#<a\b([^>]*)>#', fn (array $a): string => '<a' . preg_replace_callback('/\shref="([^"]*)"/', function (array $m): string {
            $href = $this->href(self::unescape($m[1]));
            return $href === null ? '' : ' href="' . str_replace(['&', '"', '<', '>'], ['&amp;', '&quot;', '&lt;', '&gt;'], $href) . '"';
        }, $a[1]) . '>', $raw);
        $raw = str_replace('</Html>', '&lt;/Html&gt;', trim($raw));
        $shown = str_contains($raw, '<hr') || preg_match('/[^\s\x{00A0}\x{3000}]/u', html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === 1;
        if (!$shown) {
            if ($emptyKind !== null) {
                $this->note($emptyKind, mb_substr(self::words($el->textContent), 0, 80));
            }
            return $pictures;
        }
        $this->note($kind, mb_substr(self::words($el->textContent), 0, 80));
        return [['type' => 'Html', 'raw' => $raw], ...$pictures];
    }

    /**
     * Each link in HTML given to the sanitizer, in a comment too ("<!-->" may hide one from libxml),
     * whose scheme a link may not have: said as taken away (the sanitizer takes it out, unsaid).
     */
    private function unsafeLinks(string $html): void
    {
        if (preg_match_all('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $html, $m, PREG_SET_ORDER) === 0) {
            return;
        }
        foreach ($m as $x) {
            $value = $x[1] !== '' ? $x[1] : (($x[2] ?? '') !== '' ? $x[2] : ($x[3] ?? ''));
            $value = (string) preg_replace('/[\x00-\x20\x7f]+/', '', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):/', $value, $s) === 1 && !in_array(strtolower($s[1]), ['http', 'https', 'mailto', 'tel'], true)) {
                $this->note('unsafe-link', mb_substr($value, 0, 120));
            }
        }
    }

    /** An element's attributes as the sanitizer writes them (name="value", escaped), read. @return array<string, string> */
    private static function sanitizedAttributes(string $attrs): array
    {
        preg_match_all('/\s([a-z][a-z0-9-]*)="([^"]*)"/', $attrs, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $out[$x[1]] ??= self::unescape($x[2]);
        }
        return $out;
    }

    /** A value as the sanitizer escapes it, read back (&amp; last, so "&amp;lt;" stays "&lt;"). */
    private static function unescape(string $value): string
    {
        return strtr($value, ['&lt;' => '<', '&gt;' => '>', '&quot;' => '"', '&amp;' => '&']);
    }

    private function isPlaceholder(\DOMElement $el): bool
    {
        return $el->hasAttribute('data-wge-' . $this->nonce);
    }

    private function fromPlaceholder(\DOMElement $el, int $depth): array
    {
        $side = $this->side[(int) $el->getAttribute('data-wge-' . $this->nonce)] ?? null;
        if ($side === null) {
            return [];
        }
        switch ($side['kind']) {
            case 'html':
                $this->fewEnough($side['value']);
                [$body, $whole] = $this->body($side['value']);
                $this->fewEnough($body);
                if (!$whole) {
                    return $this->wordsOnly($side['value']);
                }
                $elements = array_values(array_filter(iterator_to_array($body->childNodes), static fn (\DOMNode $n): bool => $n instanceof \DOMElement || trim($n->textContent) !== ''));
                // A map or a video pasted as custom HTML is what WGE embeds.
                if (count($elements) === 1 && $elements[0] instanceof \DOMElement && strtolower($elements[0]->tagName) === 'iframe') {
                    $src = $elements[0]->getAttribute('src');
                    if (self::youtube($src) !== null || self::map(str_starts_with($src, '//') ? 'https:' . $src : $src) !== null) {
                        return $this->iframe($elements[0]);
                    }
                }
                return $this->htmlBox($body, 'html', 'script');
            case 'nextpage':
                $this->note('nextpage');
                return [['type' => 'Divider']];
            case 'embed':
                return $this->embedFrom($side['value'], '', true);
            case 'note':
                $this->note($side['value'], $side['detail']);
                return [];
            case 'plugin':
                $this->note('plugin-block', $side['value']);
                return $this->blocks($el, $depth);
        }
        return [];
    }

    // ------------------------------------------------------------ words and inline elements

    /** A paragraph from the words gathered: Text, with what cannot be in one (a picture…) put after it. */
    private function paragraph(array $inline): array
    {
        $out = [];
        foreach ($this->split($inline) as [$kind, $value]) {
            if ($kind === 'marker') {
                array_push($out, ...$this->marker($value));
                continue;
            }
            if (!$this->visible($value)) {
                continue;
            }
            if ($this->classic && ($url = self::bareUrl($value)) !== null) {
                // WordPress shows an address alone on a line as what it points to (a video…).
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                $out = [...$out, ...$this->embedFrom($url, '', in_array(preg_replace('/^www\./', '', $host), self::OEMBED, true) || in_array($host, self::OEMBED, true))];
                continue;
            }
            $out[] = ['type' => 'Text', 'children' => $value];
        }
        return $out;
    }

    /** The words of an element's children. @return list<array> inline JSON, with markers */
    private function inlineOf(\DOMElement $el, array $excluded, int $depth): array
    {
        $out = [];
        foreach ($el->childNodes as $c) {
            array_push($out, ...$this->inline($c, $excluded, $depth + 1, null));
        }
        return $out;
    }

    /** As inlineOf, for an item of a list or a cell: its paragraphs one after the other, a line break between. */
    private function flow(\DOMElement $el, array $excluded, int $depth): array
    {
        $out = [];
        $afterBlock = false;
        foreach ($el->childNodes as $c) {
            $isBlock = $c instanceof \DOMElement && in_array(strtolower($c->tagName), ['p', 'div', 'figcaption', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true);
            $words = $this->inline($c, $excluded, $depth + 1, null);
            $shown = $this->visible($words);
            if ($shown && ($isBlock || $afterBlock) && $this->visible($out)) {
                $out[] = ['type' => 'Br'];
            }
            array_push($out, ...$words);
            if ($shown || $isBlock) {
                $afterBlock = $isBlock;
            }
        }
        // Lists and cells with pictures or frames are boxes (listOf, table): no marker is left here.
        return $this->apart($out)[0];
    }

    /**
     * An inline node as the components' JSON. What cannot be in a paragraph (a picture, a frame) is a
     * marker, split out later; a component that may not be here (excludes) is taken off, its words kept.
     *
     * @return list<array>
     */
    private function inline(\DOMNode $n, array $excluded, int $depth, ?string $link): array
    {
        if ($n instanceof \DOMText) {
            return [$this->text($n->data)];
        }
        if (!$n instanceof \DOMElement) {
            return [];
        }
        $this->count();
        if ($depth > self::MAX_DEPTH) {
            if (!$this->deepSaid) {
                $this->note('deep');
                $this->deepSaid = true;
            }
            return [$this->text($n->textContent)];
        }
        if ($this->isPlaceholder($n)) {
            return [['type' => '@marker', 'el' => $n, 'link' => null]];
        }
        $tag = strtolower($n->tagName);
        switch ($tag) {
            case 'br':
                return in_array('Br', $excluded, true) ? [$this->text(' ')] : [['type' => 'Br']];
            case 'img':
            case 'iframe':
            case 'video':
            case 'audio':
                return [['type' => '@marker', 'el' => $n, 'link' => $link]];
            case 'script':
            case 'style':
            case 'template':
            case 'noscript':
            case 'svg':
            case 'math':
            case 'canvas':
            case 'object':
            case 'embed':
                $this->note('script', $tag);
                return [];
            case 'input':
            case 'select':
            case 'textarea':
                $this->note('form');
                return [];
            case 'wbr':
                return [];
        }
        $component = match ($tag) {
            'strong', 'b' => 'Strong',
            'em', 'i' => 'Em',
            'small' => 'Small',
            'mark' => 'Mark',
            'u', 'ins' => 'Underline',
            'a' => 'Link',
            default => null,
        };
        $props = [];
        if ($component === 'Link') {
            $raw = $n->getAttribute('href');
            $link = $raw !== '' ? $raw : $link;
            $href = $raw !== '' && !$this->onlyPicture($n) ? $this->href($raw) : null;
            if ($href === null || in_array('Link', $excluded, true)) {
                $component = null;
            } else {
                $props['href'] = $href;
                if (strtolower($n->getAttribute('target')) === '_blank') {
                    $props['target'] = '_blank';
                }
            }
        }
        // A line under a link would hide which is which (source-format.md §4.2): the link stays.
        if ($component === 'Underline' && $this->has($n, ['a'])) {
            $component = null;
        }
        if ($component !== null && in_array($component, $excluded, true)) {
            $component = null;
        }
        $inner = $component === null ? $excluded : array_values(array_unique([...$excluded, ...$this->excludes[$component]]));
        $kids = [];
        foreach ($n->childNodes as $c) {
            array_push($kids, ...$this->inline($c, $inner, $depth + 1, $link));
        }
        return $component === null ? $kids : [['type' => $component, 'props' => $props, 'children' => $kids]];
    }

    /** A link around a picture and nothing else is the picture's (its href goes on the picture, or nowhere). */
    private function onlyPicture(\DOMElement $a): bool
    {
        return $a->getElementsByTagName('img')->length > 0 && trim($a->textContent) === '';
    }

    /** A text node, the shortcodes in it said (and [[x]] read as WordPress shows it: [x]). */
    private function text(string $value): array
    {
        if (str_contains($value, '[')) {
            preg_match_all('/\[(\[?)([a-z][a-z0-9_-]*)(?=[\s\]\/])((?:[^\[\]]|\[[^\[\]]*\])*)\](\]?)/', $value, $m, PREG_SET_ORDER);
            foreach ($m as $x) {
                if ($x[1] === '[' && $x[4] === ']') {
                    continue;
                }
                $this->note('shortcode', mb_substr('[' . $x[2] . $x[3] . ']', 0, 120));
            }
            $value = preg_replace('/\[\[([a-z][a-z0-9_-]*(?:[^\[\]])*)\]\]/', '[$1]', $value) ?? $value;
        }
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * The inline list split where markers are: each part ['inline', list] or ['marker', marker]. A
     * component around a marker is cut in two, its halves kept where they have something.
     *
     * @return list<array{0: string, 1: mixed}>
     */
    private function split(array $items): array
    {
        $parts = [];
        $current = [];
        foreach ($items as $item) {
            if ($item['type'] === '@marker') {
                $parts[] = ['inline', $current];
                $parts[] = ['marker', $item];
                $current = [];
                continue;
            }
            if (!isset($item['children']) || !self::hasMarker($item['children'])) {
                $current[] = $item;
                continue;
            }
            foreach ($this->split($item['children']) as [$kind, $value]) {
                if ($kind === 'marker') {
                    $parts[] = ['inline', $current];
                    $parts[] = ['marker', $value];
                    $current = [];
                } elseif ($value !== []) {
                    $current[] = ['children' => $value] + $item;
                }
            }
        }
        $parts[] = ['inline', $current];
        return array_values(array_filter($parts, static fn (array $p): bool => $p[0] === 'marker' || $p[1] !== []));
    }

    private static function hasMarker(array $items): bool
    {
        foreach ($items as $item) {
            if ($item['type'] === '@marker' || (isset($item['children']) && self::hasMarker($item['children']))) {
                return true;
            }
        }
        return false;
    }

    /** The words without markers, and the blocks the markers make (to put after). @return array{0: list<array>, 1: list<array>} */
    private function apart(array $items): array
    {
        $words = [];
        $after = [];
        foreach ($this->split($items) as [$kind, $value]) {
            if ($kind === 'marker') {
                array_push($after, ...$this->marker($value));
            } else {
                array_push($words, ...$value);
            }
        }
        return [$words, $after];
    }

    private function marker(array $marker): array
    {
        $el = $marker['el'];
        if ($this->isPlaceholder($el)) {
            return $this->fromPlaceholder($el, 0);
        }
        return match (strtolower($el->tagName)) {
            'img' => $this->image($el, $marker['link']),
            'iframe' => $this->iframe($el),
            default => $this->mediaLink($el),
        };
    }

    /** Whether the words have anything to read (not only spaces, no-break spaces and line breaks). */
    private function visible(array $items): bool
    {
        return preg_match('/[^\s\x{00A0}\x{3000}\x{200B}]/u', self::plain($items)) === 1;
    }

    private static function plain(array $items): string
    {
        $out = '';
        foreach ($items as $item) {
            if ($item['type'] === 'text') {
                $out .= $item['value'];
            } elseif ($item['type'] === 'Br') {
                $out .= ' ';
            } elseif (isset($item['children'])) {
                $out .= self::plain($item['children']);
            }
        }
        return trim(preg_replace('/\s+/u', ' ', $out) ?? $out);
    }

    /** An address alone in a paragraph (as text, or as a link to itself), or null. */
    private static function bareUrl(array $items): ?string
    {
        $items = array_values(array_filter($items, static fn (array $i): bool => !($i['type'] === 'text' && trim($i['value']) === '')));
        if (count($items) !== 1) {
            return null;
        }
        $text = self::plain($items);
        if (preg_match('#^https?://\S+$#D', $text) !== 1) {
            return null;
        }
        return $items[0]['type'] === 'text' || ($items[0]['type'] === 'Link' && ($items[0]['props']['href'] ?? '') === $text) ? $text : null;
    }

    // ------------------------------------------------------------ links

    /**
     * Where a link goes now: to what was taken in, at its new address; to the old site as it was
     * (said); elsewhere as it was. Null for one that cannot be a link here (javascript:…; said).
     */
    private function href(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (str_starts_with($raw, '#')) {
            return self::cleanUrl($raw);
        }
        if (preg_match('/^(?:mailto|tel):/i', $raw) === 1) {
            return self::cleanUrl($raw);
        }
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):/', $raw, $m) === 1 && !in_array(strtolower($m[1]), ['http', 'https'], true)) {
            $this->note('unsafe-link', mb_substr($raw, 0, 120));
            return null;
        }
        $abs = $this->resolve($raw);
        if ($abs === null) {
            $this->note('unsafe-link', mb_substr($raw, 0, 120));
            return null;
        }
        $to = ($this->linkTo)($abs);
        if ($to !== null) {
            return $to;
        }
        if ($this->onOldSite($abs)) {
            $this->note(str_contains((string) parse_url($abs, PHP_URL_PATH), '/wp-content/') ? 'old-file' : 'old-link', $abs);
        }
        return self::cleanUrl($abs);
    }

    /** An address as an absolute one, read from the page it is on (or the old site's root). */
    private function resolve(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (str_starts_with($raw, '//')) {
            return 'https:' . $raw;
        }
        if (preg_match('#^https?://#i', $raw) === 1) {
            return self::cleanUrl($raw);
        }
        $base = preg_match('#^https?://[^/]+/#', $this->pageUrl) === 1 ? $this->pageUrl : rtrim($this->oldBase, '/') . '/';
        $clean = self::cleanUrl($raw);
        return $clean === null || preg_match('#^https?://[^/]+/#', $base) !== 1 ? null : Api::resolveUrl($base, $clean);
    }

    private function onOldSite(string $abs): bool
    {
        $host = preg_replace('/^www\./', '', strtolower((string) parse_url($abs, PHP_URL_HOST)));
        return $host !== '' && in_array($host, $this->oldHosts, true);
    }

    /** An address as the schema's "url" takes it: spaces as %20, no control characters; null when nothing is left. */
    private static function cleanUrl(string $url): ?string
    {
        $url = str_replace([' ', '"', '<', '>'], ['%20', '%22', '%3C', '%3E'], trim($url));
        $url = preg_replace('/[\x00-\x1f\x7f]/', '', $url) ?? '';
        return $url === '' ? null : $url;
    }

    // ------------------------------------------------------------ putting the blocks in the page

    /**
     * Puts $block in the page's Stack at $at, as SourceFormat checks it. Refused, a container's
     * blocks go in one by one, and words that could not go in their component become plain words.
     * Past the parts a page may have (schema.json's limits), the page is not made ("too-many"):
     * what is left would be lost, not made words.
     */
    private function place(Document $doc, array $block, int &$at): void
    {
        try {
            $this->format->insert($doc, [0, 0], $at, $block);
            $at++;
            return;
        } catch (EditError $e) {
            if ($e->errorCode === 'E_TOO_MANY') {
                throw new ContentTooBig('too-many');
            }
            $error = $e;
        }
        $kind = $this->kinds[$block['type']] ?? '';
        if ($kind === 'container') {
            // Deeper than the parser reads (columns in columns make two levels each): the outer
            // container goes, its blocks stay, and it is said.
            if ($error->errorCode === 'E_TOO_DEEP' && !$this->deepSaid) {
                $this->note('deep');
                $this->deepSaid = true;
            }
            foreach ($block['children'] ?? [] as $child) {
                if (in_array($this->kinds[$child['type']] ?? '', ['text'], true) && isset($this->children[$block['type']])) {
                    $child = ['type' => 'Text', 'children' => $child['children'] ?? []];
                }
                $this->place($doc, $child, $at);
            }
            return;
        }
        $this->note('invalid', $block['type'] . '（' . $error->errorCode . '）');
        $words = isset($block['children']) ? self::plain($block['children']) : '';
        if ($words !== '') {
            try {
                $this->format->insert($doc, [0, 0], $at, ['type' => 'Text', 'children' => [['type' => 'text', 'value' => $words]]]);
                $at++;
            } catch (EditError $e) {
                if ($e->errorCode === 'E_TOO_MANY') {
                    throw new ContentTooBig('too-many');
                }
                // Not even as words: left out (said above).
            }
        }
    }

    /**
     * The blocks that may go in $parent (its schema's children), and those that may not, to put
     * after it: a heading becomes bold words, a group gives its blocks, a picture's comment goes with it.
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    private function fit(array $blocks, string $parent): array
    {
        $allowed = $this->children[$parent] ?? null;
        $in = [];
        $out = [];
        $flat = [];
        foreach ($blocks as $b) {
            if ($allowed !== null && !in_array($b['type'], $allowed, true) && in_array($b['type'], ['Section', 'Stack', 'Grid'], true)) {
                [$inside, $outside] = $this->fit($b['children'] ?? [], $parent);
                array_push($flat, ...$inside, ...$outside);
            } elseif ($allowed !== null && $b['type'] === 'Heading' && !in_array('Heading', $allowed, true) && in_array('Text', $allowed, true)) {
                $flat[] = ['type' => 'Text', 'children' => [['type' => 'Strong', 'children' => $b['children']]]];
            } else {
                $flat[] = $b;
            }
        }
        foreach ($flat as $i => $b) {
            $ok = $allowed === null || in_array($b['type'], $allowed, true);
            if ($b['type'] === 'comment') {
                $next = $flat[$i + 1] ?? null;
                $ok = $next === null || $allowed === null || in_array($next['type'], $allowed, true);
            }
            if ($ok) {
                $in[] = $b;
            } else {
                $out[] = $b;
            }
        }
        return [$in, $out];
    }

    // ------------------------------------------------------------ small helpers

    private function note(string $kind, string $detail = ''): void
    {
        if (count($this->notes) >= self::MAX_NOTES) {
            $this->dropped++;
            return;
        }
        $this->notes[] = ['kind' => $kind, 'message' => self::MESSAGES[$kind] ?? $kind, 'detail' => mb_substr(self::utf8($detail), 0, 200), 'near' => $this->near];
    }

    /** A part of an address with its %xx read, when that is UTF-8 (an old site may have EUC-JP or Shift_JIS there); else as it was. */
    public static function decoded(string $part): string
    {
        $text = rawurldecode($part);
        return mb_check_encoding($text, 'UTF-8') ? $text : $part;
    }

    /** Words as UTF-8, a stray byte replaced (what goes in a note or the source is always UTF-8). */
    private static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    /** Words of an attribute or an element as one line. */
    private static function words(string $text): string
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text);
    }

    /** Whether there is an element of these names in $el. */
    private function has(\DOMElement $el, array $tags): bool
    {
        foreach ($tags as $tag) {
            if ($el->getElementsByTagName($tag)->length > 0) {
                return true;
            }
        }
        return false;
    }

    /** Whether an inline element holds block-level ones (a link around a card): then read as blocks. */
    private function hasBlocks(\DOMElement $el): bool
    {
        return $this->has($el, ['p', 'div', 'ul', 'ol', 'table', 'figure', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'details', 'section']);
    }

    private function first(\DOMElement $el, string $tag): ?\DOMElement
    {
        $found = $el->getElementsByTagName($tag)->item(0);
        return $found instanceof \DOMElement ? $found : null;
    }

    /** The address of the link right around a picture, or null. */
    private static function linkAround(\DOMElement $img): ?string
    {
        $parent = $img->parentNode;
        return $parent instanceof \DOMElement && strtolower($parent->tagName) === 'a' && $parent->getAttribute('href') !== '' ? $parent->getAttribute('href') : null;
    }

    private function closestClass(\DOMElement $el, string $class, \DOMElement $stop): bool
    {
        for ($n = $el; $n instanceof \DOMElement; $n = $n->parentNode) {
            if (str_contains(' ' . strtolower($n->getAttribute('class')) . ' ', ' ' . $class . ' ')) {
                return true;
            }
            if ($n === $stop) {
                break;
            }
        }
        return false;
    }
}
