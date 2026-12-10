<?php
// A WordPress export (WXR: RSS 2.0 with WordPress's own names) read once from the top with
// XMLReader, into plain arrays (docs/design/wp-import.md §3). The file is someone else's: no DTD is
// read (a file with one is refused before and while it is read), no external entity, nothing from
// the network, and there are limits on its depth, its items and a post's length. What it says is
// only read here; WpImport decides what becomes of it. Throws WxrError, with a code and the words
// the screen shows.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class WxrError extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}

final class Wxr
{
    /** Items (<item>, of every type) at most. */
    public const MAX_ITEMS = 5000;
    /** A post's content (or excerpt) at most, in bytes; a longer one is kept out and said so. */
    public const MAX_CONTENT = 1_000_000;
    /** Any other text at most, in bytes (a title, a link, a meta value). */
    private const MAX_TEXT = 65_536;
    /** Elements this deep at most (a WXR is about 6 deep: rss, channel, item, wp:comment, wp:commentmeta, wp:meta_key). */
    public const MAX_DEPTH = 16;
    /**
     * Categories, tags and other terms one item names at most (a post is given 20 and 50 at most,
     * taxonomy.md §2.3); the rest are counted ("moreTerms"). Without it, a file of 2.8 MB naming
     * 30,000 tags in one post ran PHP out of 128 MB.
     */
    public const MAX_ITEM_TERMS = 100;
    /** Terms of one taxonomy the file lists at most (a blog keeps 2,000 of each kind); the rest are not read. */
    public const MAX_TERMS = 5000;
    /** A term's name and description at most, in characters (WordPress's names are 200 at most). */
    private const MAX_TERM_NAME = 200;
    /** A term's slug at most, in bytes: WordPress makes them of 200 (its %xx included); a longer one is not read, nor a parent named by one. */
    private const MAX_SLUG = 400;
    private const MAX_TERM_DESCRIPTION = 600;

    private const NS_CONTENT = 'http://purl.org/rss/1.0/modules/content/';
    private const NS_DC = 'http://purl.org/dc/elements/1.1/';
    /** WordPress's names: http://wordpress.org/export/1.0/ to 1.2/ (and its excerpt/ beside each). */
    private const NS_WP = 'http://wordpress.org/export/1.';
    /** The post meta that is read; a key without "_" is a custom field, only counted. */
    private const META = ['_yoast_wpseo_metadesc', '_yoast_wpseo_title', '_thumbnail_id', '_wp_attachment_image_alt'];

    /**
     * What a file that is not a WordPress export is told (wording.md §3.5: what to do, then the
     * details). Each refusal here is shown as it is on the status line: a sentence that ends (§3.6).
     */
    private const NOT_EXPORT = 'WordPress のエクスポートファイルではありません。WordPress の「ツール → エクスポート」でエクスポートした .xml ファイルを選択してください。';
    private const DOCTYPE = 'このファイルは WordPress のエクスポートファイルとして読めません。WordPress の「ツール → エクスポート」でエクスポートしたファイルを選択してください（詳細: DOCTYPE があります）。';

    /** Whether this PHP can read a WXR and the HTML in it (XMLReader and DOM). */
    public static function available(): bool
    {
        return class_exists(\XMLReader::class) && class_exists(\DOMDocument::class);
    }

    /**
     * @return array{site: array<string, string>, authors: array<string, string>, terms: array<string, array<string, array{name: string, slug: string, parent: string, description: string}>>, items: list<array<string, mixed>>}
     */
    public static function fromString(string $xml): array
    {
        if (trim($xml) === '') {
            throw new WxrError('empty', 'ファイルが空です。');
        }
        self::checkProlog($xml);
        return self::read(static fn (\XMLReader $r): bool => $r->XML($xml, null, LIBXML_NONET));
    }

    /** As fromString, from a file (read as it goes). */
    public static function fromFile(string $path): array
    {
        $head = @file_get_contents($path, false, null, 0, 65_536);
        if (!is_string($head)) {
            throw new WxrError('unreadable', 'ファイルを読めません。');
        }
        if (trim($head) === '') {
            throw new WxrError('empty', 'ファイルが空です。');
        }
        self::checkProlog($head);
        return self::read(static fn (\XMLReader $r): bool => $r->open($path, null, LIBXML_NONET));
    }

    /**
     * What comes before the root element: an XML declaration, comments and processing instructions
     * only. A DOCTYPE (where entities, internal or external, are declared) is refused here, before
     * any parser reads it; read() refuses one too.
     */
    private static function checkProlog(string $bytes): void
    {
        $i = str_starts_with($bytes, "\xEF\xBB\xBF") ? 3 : 0;
        $len = strlen($bytes);
        while (true) {
            $i += strspn($bytes, " \t\r\n", $i);
            if ($i >= $len) {
                return;
            }
            if (substr($bytes, $i, 4) === '<!--') {
                $end = strpos($bytes, '-->', $i + 4);
                $i = $end === false ? $len : $end + 3;
            } elseif (substr($bytes, $i, 2) === '<?') {
                $end = strpos($bytes, '?>', $i + 2);
                $i = $end === false ? $len : $end + 2;
            } elseif (substr($bytes, $i, 2) === '<!') {
                throw new WxrError('doctype', self::DOCTYPE);
            } else {
                return;
            }
        }
    }

    /** @param \Closure(\XMLReader): bool $open */
    private static function read(\Closure $open): array
    {
        $errors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        // Nothing outside the file is ever read while it is parsed, whatever it names.
        $loader = libxml_get_external_entity_loader();
        libxml_set_external_entity_loader(static fn (): mixed => null);
        $r = new \XMLReader();
        try {
            if (!$open($r)) {
                throw new WxrError('unreadable', 'ファイルを読めません。');
            }
            return self::walk($r);
        } finally {
            $r->close();
            libxml_set_external_entity_loader($loader);
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
    }

    private static function walk(\XMLReader $r): array
    {
        $site = ['title' => '', 'link' => '', 'language' => '', 'version' => '', 'baseSiteUrl' => '', 'baseBlogUrl' => ''];
        $authors = [];
        $terms = [];
        $items = [];
        $sawRss = false;
        $sawChannel = false;
        /** @var list<string> the open elements' names, as key() gives them */
        $stack = [];
        $text = '';
        $long = false;
        $item = null;
        $group = null;   // an author, a category, a tag or a term of the channel, as it is read
        $meta = null;    // a wp:postmeta of the item
        $category = null;
        $inComment = false;

        while (true) {
            $more = @$r->read();
            // An error (not a warning) stops it: nothing of a broken file is used, not even what came before.
            $errors = libxml_get_errors();
            foreach ($errors as $error) {
                if ($error->level >= LIBXML_ERR_ERROR) {
                    throw new WxrError('broken', sprintf('ファイルの %d 行目 %d 文字目から先を読めませんでした。ファイルが途中で切れていないか確認してください（詳細: %s）。', $error->line, $error->column, trim($error->message)));
                }
            }
            if ($errors !== []) {
                libxml_clear_errors();
            }
            if (!$more) {
                break;
            }
            $type = $r->nodeType;
            if ($type === \XMLReader::DOC_TYPE) {
                throw new WxrError('doctype', self::DOCTYPE);
            }
            if ($type === \XMLReader::ELEMENT) {
                if ($r->depth >= self::MAX_DEPTH) {
                    throw new WxrError('deep', 'WordPress のエクスポートファイルではないようです。WordPress の「ツール → エクスポート」でエクスポートしたファイルを選択してください（詳細: 入れ子が ' . self::MAX_DEPTH . ' 段を超えています）。');
                }
                $key = self::key($r);
                $depth = $r->depth;
                $parent = $stack[$depth - 1] ?? null;
                if ($depth === 0) {
                    if ($key !== 'rss') {
                        throw new WxrError('not-wxr', self::NOT_EXPORT);
                    }
                    $sawRss = true;
                } elseif ($depth === 1 && $key === 'channel') {
                    $sawChannel = true;
                } elseif ($depth === 2 && $parent === 'channel') {
                    if ($key === 'item') {
                        if (count($items) >= self::MAX_ITEMS) {
                            throw new WxrError('too-many', 'ファイルの項目が多すぎます（' . self::MAX_ITEMS . ' 件まで）。WordPress の「ツール → エクスポート」で、期間や種類を分けてエクスポートしてください。');
                        }
                        $item = ['id' => 0, 'type' => '', 'status' => '', 'title' => '', 'link' => '', 'guid' => '', 'creator' => '', 'date' => '', 'name' => '', 'parent' => 0, 'protected' => false,
                            'content' => '', 'excerpt' => '', 'terms' => [], 'moreTerms' => 0, 'meta' => [], 'customFields' => [], 'comments' => 0, 'attachmentUrl' => '', 'tooLong' => false];
                    } elseif (in_array($key, ['wp:author', 'wp:category', 'wp:tag', 'wp:term'], true)) {
                        $group = [];
                    }
                } elseif ($item !== null && $depth === 3) {
                    if ($key === 'wp:postmeta') {
                        $meta = ['key' => '', 'value' => ''];
                    } elseif ($key === 'wp:comment') {
                        $inComment = true;
                        $item['comments']++;
                    } elseif ($key === 'category') {
                        $category = ['taxonomy' => (string) $r->getAttribute('domain'), 'slug' => (string) $r->getAttribute('nicename')];
                    }
                }
                $text = '';
                $long = false;
                if ($r->isEmptyElement) {
                    // Nothing in it: as an element opened and closed.
                    self::close($key, $depth, $stack[$depth - 1] ?? null, '', $site, $authors, $terms, $items, $item, $group, $meta, $category, $inComment);
                } else {
                    $stack[$depth] = $key;
                }
                continue;
            }
            if ($type === \XMLReader::TEXT || $type === \XMLReader::CDATA || $type === \XMLReader::WHITESPACE || $type === \XMLReader::SIGNIFICANT_WHITESPACE) {
                if ($inComment || $long) {
                    continue;
                }
                $value = $r->value;
                $limit = in_array(end($stack), ['content:encoded', 'excerpt:encoded'], true) ? self::MAX_CONTENT : self::MAX_TEXT;
                if (strlen($text) + strlen($value) > $limit) {
                    $long = true;
                    $text = '';
                    if ($item !== null && $limit === self::MAX_CONTENT) {
                        $item['tooLong'] = true;
                    }
                    continue;
                }
                $text .= $value;
                continue;
            }
            if ($type === \XMLReader::END_ELEMENT) {
                $depth = $r->depth;
                $key = $stack[$depth] ?? '';
                unset($stack[$depth]);
                self::close($key, $depth, $stack[$depth - 1] ?? null, $long ? '' : $text, $site, $authors, $terms, $items, $item, $group, $meta, $category, $inComment);
                $text = '';
                $long = false;
            }
        }
        if (!$sawRss || !$sawChannel) {
            throw new WxrError('not-wxr', self::NOT_EXPORT);
        }
        if ($site['version'] === '' && array_filter($items, static fn (array $i): bool => $i['type'] !== '') === []) {
            throw new WxrError('not-wxr', 'WordPress のエクスポートファイルではありません。RSS のフィードはインポートできません。WordPress の「ツール → エクスポート」でエクスポートしたファイルを選択してください。');
        }
        return ['site' => $site, 'authors' => $authors, 'terms' => $terms, 'items' => $items];
    }

    /** What an element closing (or empty) means for what is being read. */
    private static function close(string $key, int $depth, ?string $parent, string $text, array &$site, array &$authors, array &$terms, array &$items, ?array &$item, ?array &$group, ?array &$meta, ?array &$category, bool &$inComment): void
    {
        $text = self::utf8($text);
        if ($depth === 2 && $parent === 'channel') {
            if ($key === 'item') {
                if ($item !== null && $item['type'] !== '') {
                    $items[] = $item;
                }
                $item = null;
                return;
            }
            if ($group !== null) {
                self::closeGroup($key, $group, $authors, $terms);
                $group = null;
                return;
            }
            $field = ['title' => 'title', 'link' => 'link', 'language' => 'language', 'wp:wxr_version' => 'version', 'wp:base_site_url' => 'baseSiteUrl', 'wp:base_blog_url' => 'baseBlogUrl'][$key] ?? null;
            if ($field !== null) {
                $site[$field] = trim($text);
            }
            return;
        }
        if ($depth === 3 && $group !== null && in_array($parent, ['wp:author', 'wp:category', 'wp:tag', 'wp:term'], true)) {
            $group[$key] = $text;
            return;
        }
        if ($item === null) {
            return;
        }
        if ($depth === 3 && $parent === 'item') {
            switch ($key) {
                case 'wp:comment':
                    $inComment = false;
                    return;
                case 'wp:postmeta':
                    if ($meta !== null && $meta['key'] !== '') {
                        if (in_array($meta['key'], self::META, true)) {
                            $item['meta'][$meta['key']] ??= $meta['value'];
                        } elseif (!str_starts_with($meta['key'], '_')) {
                            $item['customFields'][] = $meta['key'];
                        }
                    }
                    $meta = null;
                    return;
                case 'category':
                    if ($category !== null && strlen($category['slug']) > self::MAX_SLUG) {
                        $item['moreTerms']++;
                    } elseif ($category !== null && $category['taxonomy'] !== '' && count($item['terms']) < self::MAX_ITEM_TERMS) {
                        $item['terms'][] = $category + ['name' => mb_substr(trim($text), 0, self::MAX_TERM_NAME)];
                    } elseif ($category !== null && $category['taxonomy'] !== '') {
                        $item['moreTerms']++;
                    }
                    $category = null;
                    return;
                case 'wp:post_id':
                    $item['id'] = self::int($text);
                    return;
                case 'wp:post_parent':
                    $item['parent'] = self::int($text);
                    return;
                case 'wp:post_password':
                    // Only whether there was one: the password itself is not kept.
                    $item['protected'] = trim($text) !== '';
                    return;
                case 'content:encoded':
                    $item['content'] = $text;
                    return;
                case 'excerpt:encoded':
                    $item['excerpt'] = $text;
                    return;
            }
            $field = ['title' => 'title', 'link' => 'link', 'guid' => 'guid', 'dc:creator' => 'creator', 'wp:post_date' => 'date', 'wp:post_name' => 'name', 'wp:status' => 'status', 'wp:post_type' => 'type', 'wp:attachment_url' => 'attachmentUrl'][$key] ?? null;
            if ($field !== null) {
                $item[$field] = trim($text);
            }
            return;
        }
        if ($depth === 4 && $parent === 'wp:postmeta' && $meta !== null) {
            if ($key === 'wp:meta_key') {
                $meta['key'] = trim($text);
            } elseif ($key === 'wp:meta_value') {
                $meta['value'] = $text;
            }
        }
    }

    /** An author, a category, a tag or a term of the channel, read whole. */
    private static function closeGroup(string $key, array $group, array &$authors, array &$terms): void
    {
        $get = static fn (string $k): string => trim((string) ($group[$k] ?? ''));
        if ($key === 'wp:author') {
            $login = $get('wp:author_login');
            if ($login !== '') {
                $name = $get('wp:author_display_name');
                $authors[$login] = $name !== '' ? $name : $login;
            }
            return;
        }
        [$taxonomy, $slug, $name, $parent, $description] = match ($key) {
            'wp:category' => ['category', $get('wp:category_nicename'), $get('wp:cat_name'), $get('wp:category_parent'), $get('wp:category_description')],
            'wp:tag' => ['post_tag', $get('wp:tag_slug'), $get('wp:tag_name'), '', $get('wp:tag_description')],
            default => [$get('wp:term_taxonomy'), $get('wp:term_slug'), $get('wp:term_name'), $get('wp:term_parent'), $get('wp:term_description')],
        };
        if ($taxonomy !== '' && $slug !== '' && strlen($slug) <= self::MAX_SLUG && (isset($terms[$taxonomy][$slug]) || count($terms[$taxonomy] ?? []) < self::MAX_TERMS)) {
            $terms[$taxonomy][$slug] = ['name' => mb_substr($name !== '' ? $name : $slug, 0, self::MAX_TERM_NAME), 'slug' => $slug, 'parent' => strlen($parent) <= self::MAX_SLUG ? $parent : '', 'description' => mb_substr($description, 0, self::MAX_TERM_DESCRIPTION)];
        }
    }

    /** An element's name as WordPress writes it: "title", "wp:post_id", "content:encoded"…; another namespace's is "{…}name". */
    private static function key(\XMLReader $r): string
    {
        $ns = (string) $r->namespaceURI;
        $local = (string) $r->localName;
        if ($ns === '') {
            return $local;
        }
        if ($ns === self::NS_CONTENT) {
            return 'content:' . $local;
        }
        if ($ns === self::NS_DC) {
            return 'dc:' . $local;
        }
        if (str_starts_with($ns, self::NS_WP)) {
            return (str_ends_with($ns, '/excerpt/') ? 'excerpt:' : 'wp:') . $local;
        }
        return '{' . $ns . '}' . $local;
    }

    private static function int(string $text): int
    {
        $text = trim($text);
        return preg_match('/^[0-9]{1,18}$/D', $text) === 1 ? (int) $text : 0;
    }

    /** Text as UTF-8 (XMLReader gives UTF-8; a stray byte is replaced rather than carried on). */
    private static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
}
