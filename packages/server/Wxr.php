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
    /**
     * The post meta that is read; a key without "_" is a custom field, only counted. SEO SIMPLE PACK's
     * title and description (wp-import.md §12.6) and its robots (§12.9, 2026-12-12) are read; its other
     * keys (ssp_meta_canonical and the rest) stay custom fields, said as not taken in. Yoast SEO's
     * noindex (_yoast_wpseo_meta-robots-noindex, §12.9) is read too.
     */
    private const META = ['_yoast_wpseo_metadesc', '_yoast_wpseo_title', '_yoast_wpseo_meta-robots-noindex', 'ssp_meta_description', 'ssp_meta_title', 'ssp_meta_robots', '_thumbnail_id', '_wp_attachment_image_alt'];
    /**
     * The post meta page builders keep a page's design in (wp-import.md §4.4; their names from memory):
     * an item that has one is given "builderMeta" (each key once, its value's first 40 characters), and
     * none otherwise, so that what is read of other items is as before.
     */
    private const BUILDER_META = ['_elementor_edit_mode', '_elementor_data', '_et_pb_use_builder', '_wpb_vc_js_status', '_fl_builder_enabled', '_fl_builder_data', '_bricks_page_content_2', '_cornerstone_data', 'ct_builder_shortcodes', 'panels_data', 'tve_updated_post'];
    /**
     * Read for ACF's fields ($fields, wp-plugin-data.md §9.11): a meta value at most, in bytes, as a
     * serialized one is read at most (PhpSerialized::LIMITS bytes); a longer one is kept as false (not
     * read, said). An item's meta keys' names kept at most, and its field keys counted.
     */
    public const MAX_FIELD = 100_000;
    private const MAX_META_KEYS = 500;
    private const MAX_FIELD_KEYS = 2_000;
    /** An ACF field's key, as "_" a meta's name holds it (ImportData::FIELD_KEY). */
    private const FIELD_KEY = '/^field_[\x21-\x7e]{1,100}$/D';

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
     * With $fields (ACF's field keys whose values are wanted; wp-plugin-data.md §9.11), each item also
     * has its meta keys' names ("metaKeys"), by each ACF field key its value's length and whether it is
     * not a whole number ("fieldStats": [longest, notInt]), and the values of the wanted keys ("fields":
     * a string, or false when longer than MAX_FIELD); a meta value K is ACF's when the item's "_K" holds
     * a field key. And the terms' names by their ids ("termIds"). Without, what is read is as before. An
     * item whose meta keys were not all kept (past MAX_META_KEYS, or a name longer than 200 bytes) has
     * "metaKeysCut" (true): the summary says so (wp-plugin-data.md §10.6).
     *
     * @param array<string, true>|null $fields
     * @return array{site: array<string, string>, authors: array<string, string>, terms: array<string, array<string, array{name: string, slug: string, parent: string, description: string}>>, items: list<array<string, mixed>>}
     */
    public static function fromString(string $xml, ?array $fields = null): array
    {
        if (trim($xml) === '') {
            throw new WxrError('empty', 'ファイルが空です。');
        }
        self::checkProlog($xml);
        return self::read(static fn (\XMLReader $r): bool => $r->XML($xml, null, LIBXML_NONET), $fields);
    }

    /** As fromString, from a file (read as it goes). */
    public static function fromFile(string $path, ?array $fields = null): array
    {
        $head = @file_get_contents($path, false, null, 0, 65_536);
        if (!is_string($head)) {
            throw new WxrError('unreadable', 'ファイルを読めません。');
        }
        if (trim($head) === '') {
            throw new WxrError('empty', 'ファイルが空です。');
        }
        self::checkProlog($head);
        return self::read(static fn (\XMLReader $r): bool => $r->open($path, null, LIBXML_NONET), $fields);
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
    private static function read(\Closure $open, ?array $fields = null): array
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
            return self::walk($r, $fields);
        } finally {
            $r->close();
            libxml_set_external_entity_loader($loader);
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
    }

    private static function walk(\XMLReader $r, ?array $fields = null): array
    {
        $site = ['title' => '', 'link' => '', 'language' => '', 'version' => '', 'baseSiteUrl' => '', 'baseBlogUrl' => ''];
        $authors = [];
        $terms = [];
        $items = [];
        // ACF's (with $fields): the terms' names by their ids.
        $termIds = [];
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
                        if ($fields !== null) {
                            // Gathered while the item is read ("_" names and values may come in either order), sorted when it ends.
                            $item += ['metaKeys' => [], 'fieldStats' => [], 'fields' => [], '_keys' => [], '_values' => [], '_refs' => []];
                        }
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
                    self::close($key, $depth, $stack[$depth - 1] ?? null, '', $site, $authors, $terms, $items, $item, $group, $meta, $category, $inComment, $fields);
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
                $metaValue = $meta !== null && end($stack) === 'wp:meta_value';
                $field = $fields !== null && $metaValue;
                $limit = in_array(end($stack), ['content:encoded', 'excerpt:encoded'], true) ? self::MAX_CONTENT : ($field ? self::MAX_FIELD : self::MAX_TEXT);
                if (strlen($text) + strlen($value) > $limit) {
                    $long = true;
                    if ($item !== null && $limit === self::MAX_CONTENT) {
                        $item['tooLong'] = true;
                    }
                    if ($metaValue) {
                        // Kept out, but not empty: its start kept (a page builder's design is often this
                        // long, BUILDER_META: Elementor's data of a real page is 200,000 bytes and more).
                        $meta['long'] = true;
                        $meta['head'] = substr($text, 0, 160) . substr($value, 0, max(0, 160 - strlen($text)));
                    }
                    $text = '';
                    continue;
                }
                $text .= $value;
                continue;
            }
            if ($type === \XMLReader::END_ELEMENT) {
                $depth = $r->depth;
                $key = $stack[$depth] ?? '';
                unset($stack[$depth]);
                if ($fields !== null && $depth === 2 && $group !== null && in_array($key, ['wp:category', 'wp:tag', 'wp:term'], true)) {
                    self::termId($key, $group, $termIds);
                }
                self::close($key, $depth, $stack[$depth - 1] ?? null, $long ? '' : $text, $site, $authors, $terms, $items, $item, $group, $meta, $category, $inComment, $fields);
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
        return ['site' => $site, 'authors' => $authors, 'terms' => $terms, 'items' => $items] + ($fields !== null ? ['termIds' => $termIds] : []);
    }

    /** What an element closing (or empty) means for what is being read. */
    private static function close(string $key, int $depth, ?string $parent, string $text, array &$site, array &$authors, array &$terms, array &$items, ?array &$item, ?array &$group, ?array &$meta, ?array &$category, bool &$inComment, ?array $fields = null): void
    {
        $text = self::utf8($text);
        if ($depth === 2 && $parent === 'channel') {
            if ($key === 'item') {
                if ($item !== null && $item['type'] !== '') {
                    if ($fields !== null) {
                        self::fieldsOf($item, $fields);
                    }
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
                        if (in_array($meta['key'], self::BUILDER_META, true)) {
                            $item['builderMeta'][$meta['key']] ??= mb_substr(($meta['long'] ?? false) ? $meta['head'] : $meta['value'], 0, 40);
                        }
                        if (in_array($meta['key'], self::META, true)) {
                            $item['meta'][$meta['key']] ??= $meta['value'];
                        } elseif (!str_starts_with($meta['key'], '_')) {
                            $item['customFields'][] = $meta['key'];
                        }
                        if ($fields !== null) {
                            self::fieldMeta($item, $meta);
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

    /**
     * A meta of an item read for ACF's fields: its name kept (MAX_META_KEYS); "_K" holding a field key
     * says K is that field's; a value of a name without "_" held until the item ends (the first of a
     * name), false when it was longer than MAX_FIELD.
     */
    private static function fieldMeta(array &$item, array $meta): void
    {
        $k = $meta['key'];
        if (count($item['_keys']) < self::MAX_META_KEYS && strlen($k) <= 200) {
            $item['_keys'][$k] = true;
        } elseif (!isset($item['_keys'][$k])) {
            // A name not kept: the item's keys are no longer all known (§10.6).
            $item['metaKeysCut'] = true;
        }
        if (str_starts_with($k, '_')) {
            $ref = trim($meta['value']);
            if (preg_match(self::FIELD_KEY, $ref) === 1) {
                $item['_refs'][substr($k, 1)] ??= $ref;
            }
            return;
        }
        if (!array_key_exists($k, $item['_values'])) {
            $item['_values'][$k] = ($meta['long'] ?? false) ? false : $meta['value'];
        }
    }

    /**
     * An item's ACF fields, when it ends: of each field key its value's length (characters; one longer
     * than MAX_FIELD counted as MAX_FIELD) and whether it is not a whole number of ±10^9 (the summary,
     * wp-plugin-data.md §9.5); the values of the keys wanted ($fields) kept, the others let go.
     */
    private static function fieldsOf(array &$item, array $fields): void
    {
        foreach ($item['_refs'] as $name => $key) {
            if (!array_key_exists($name, $item['_values'])) {
                continue;
            }
            $value = $item['_values'][$name];
            if (isset($item['fieldStats'][$key]) || count($item['fieldStats']) < self::MAX_FIELD_KEYS) {
                $length = $value === false ? self::MAX_FIELD : mb_strlen($value);
                $whole = is_string($value) && preg_match('/^-?([0-9]{1,10})$/D', $value, $m) === 1 && (int) $m[1] <= 1_000_000_000;
                $was = $item['fieldStats'][$key] ?? [0, 0];
                $item['fieldStats'][$key] = [max($was[0], $length), $was[1] + ($value !== '' && !$whole ? 1 : 0)];
            }
            if (isset($fields[$key]) && !array_key_exists($key, $item['fields'])) {
                $item['fields'][$key] = $value;
            }
        }
        $item['metaKeys'] = array_map('strval', array_keys($item['_keys']));
        unset($item['_keys'], $item['_values'], $item['_refs']);
    }

    /** A term of the channel by its id (wp:term_id), for ACF's taxonomy fields, which keep ids. */
    private static function termId(string $key, array $group, array &$termIds): void
    {
        $id = self::int((string) ($group['wp:term_id'] ?? ''));
        $name = trim((string) ($group[['wp:category' => 'wp:cat_name', 'wp:tag' => 'wp:tag_name'][$key] ?? 'wp:term_name'] ?? ''));
        if ($id > 0 && $name !== '' && (isset($termIds[$id]) || count($termIds) < 4 * self::MAX_TERMS)) {
            $termIds[$id] = mb_substr($name, 0, self::MAX_TERM_NAME);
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
