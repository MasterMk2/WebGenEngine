<?php
// An edition made as a copy of another (2026-12-05, editions.md §8 "写して作る"): the pages the other
// has on its site (the version published, else the draft) become the new one's drafts, with its
// header and footer, the things of the types chosen, its design and the pictures they use. Its
// history, its deleted pages, its schedules, its requests to publish and what its forms took are not
// copied; nor are its blog's posts, one blog across the editions (§9.1). Editions::create makes the
// folder, the settings, the operator's files and the ledger's row; this reads the edition copied (in
// one transaction) and writes the new one's database and pictures, then reads the new one back as it
// will be served, to see that every page is what it was. Spec: docs/design/editions.md §8.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;
use WebGenEngine\Source\Node;
use WebGenEngine\Source\SourceFormat;

// Its refusals and notes, in the language of the request (admin-english.md §33).
require_once __DIR__ . '/Words.php';

final class EditionCopy
{
    /** What may be copied besides the things, each copied unless said otherwise (the things: none unless named). */
    public const WHAT = ['pages', 'parts', 'look', 'design'];
    /** The links to what was not copied a plan names, at most (it counts them all). */
    private const SAMPLE = 20;
    /** A picture or a PDF the editor sent (Api::saveMedia), as a page or a thing names it. */
    private const MEDIA = '#\.\.\\\\?/media\\\\?/([0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf))#';
    private const TYPE_ID = '/^[a-z][a-z0-9]{0,15}$/D';

    /** @var \Closure(): int */
    private \Closure $now;
    /** @var array<string, list<string>> the attributes that hold addresses, by component */
    private array $urlAttributes;

    public function __construct(
        private readonly Editions $editions,
        /**
         * Opens an edition as its row says (a row not on the ledger yet too): its Api, its database
         * and where it is written; a string says why it cannot be opened.
         *
         * @var \Closure(array): (array{api: Api, db: PDO, siteDir: string}|string)
         */
        private readonly \Closure $open,
        private readonly SourceFormat $format,
        ?\Closure $now = null,
        /** For the tests only (WGE_TEST_ADMIN): a hook at a point (copy) that waits, or fails */
        private readonly ?\Closure $testHook = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->urlAttributes = Site::urlAttributesOf($format->schema());
    }

    /**
     * The input's "copy" read: {from, pages, parts, look, design, entries}. Each of WHAT is true unless
     * given false; entries are the types whose things are copied (none unless named). Something not
     * known is refused, so a word typed wrong never makes an edition from nothing without a word.
     *
     * @return array{0: array{from: string, pages: bool, parts: bool, look: bool, design: bool, entries: list<string>}|null, 1: array{0: int, 1: array<string, mixed>}|null}
     */
    public static function spec(mixed $copy): array
    {
        $refuse = static fn (string $key, string $message): array => [null, self::refusal($key, $message)];
        if (!is_array($copy) || ($copy !== [] && array_is_list($copy))) {
            return $refuse('copy', Words::say('editions.copy.object'));
        }
        foreach (array_keys($copy) as $key) {
            if (!in_array($key, [...self::WHAT, 'from', 'entries'], true)) {
                return $refuse('copy.' . $key, Words::say('editions.input.unknown', ['name' => 'copy.' . $key]));
            }
        }
        if (!Editions::validId($copy['from'] ?? null)) {
            return $refuse('copy.from', Words::say('editions.copy.from'));
        }
        $spec = ['from' => $copy['from']];
        foreach (self::WHAT as $what) {
            $value = $copy[$what] ?? true;
            if (!is_bool($value)) {
                return $refuse('copy.' . $what, Words::say('editions.input.boolean', ['name' => 'copy.' . $what]));
            }
            $spec[$what] = $value;
        }
        $entries = $copy['entries'] ?? [];
        if (!is_array($entries) || !array_is_list($entries)) {
            return $refuse('copy.entries', Words::say('editions.copy.entries'));
        }
        foreach ($entries as $type) {
            if (!is_string($type) || preg_match(self::TYPE_ID, $type) !== 1) {
                return $refuse('copy.entries', Words::say('editions.copy.entries'));
            }
        }
        $spec['entries'] = array_values(array_unique($entries));
        // A thing's fields are its type's: without the types, the things copied could not be opened.
        if ($spec['entries'] !== [] && !$spec['look']) {
            return $refuse('copy.entries', Words::say('editions.copy.entries-need-look'));
        }
        return [$spec, null];
    }

    /**
     * What copying edition $from (its row as it is now) into a new edition of $settings (as
     * Editions::checkSettings gives them) takes, read in one transaction of $from's database: the
     * refusal, or the plan (said() is what the answer says of it). Changes nothing.
     *
     * @param array{blogTitle: string, siteName: string, langs: list<string>|null} $settings
     * @param array{from: string, pages: bool, parts: bool, look: bool, design: bool, entries: list<string>} $spec
     * @return array{0: array{0: int, 1: array<string, mixed>}|null, 1: array<string, mixed>|null}
     */
    public function plan(array $from, array $settings, array $spec): array
    {
        $source = ($this->open)($from);
        if (is_string($source)) {
            return [[409, ['ok' => false, 'reason' => 'copy-source', 'message' => Words::say('editions.copy.source', ['detail' => $source])]], null];
        }
        $db = $source['db'];
        $db->beginTransaction();
        try {
            $kinds = $source['api']->forCopy();
            $rows = [];
            foreach ($db->query('SELECT p.id, p.draft_source, v.source AS live FROM pages p LEFT JOIN versions v ON v.page = p.id AND v.id = p.published
                WHERE p.id NOT IN (SELECT id FROM deleted_pages)')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[(string) $r['id']] = $r['live'] !== null ? (string) $r['live'] : (string) $r['draft_source'];
            }
            $meta = [];
            // With a page's title for search results and its "not shown in search engines" (wp-import.md §12.9).
            foreach ($db->query('SELECT id, title, date, description, path, seo_title, noindex FROM page_meta')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $meta[(string) $r['id']] = ['title' => (string) $r['title'], 'date' => (string) $r['date'], 'description' => (string) $r['description'], 'path' => $r['path'] === null ? null : (string) $r['path'],
                    'seoTitle' => (string) $r['seo_title'], 'noindex' => (int) $r['noindex'] === 1 ? 1 : 0];
            }
            // The pages on its site now (a link to one not copied finds nothing in the new edition).
            $written = $db->query("SELECT path FROM site_files WHERE page != ''")->fetchAll(PDO::FETCH_COLUMN);
            $design = $spec['design'] ? Design::forCopy($db) : null;
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        // The same kind of site: which page is a post, a translation or a language's part follows from
        // it, so the same rows would be other pages in another kind (editions.md §8).
        if ($kinds['site'] !== ($settings['siteName'] !== '') || $kinds['blog'] !== ($settings['blogTitle'] !== '') || $kinds['langs'] !== $settings['langs']) {
            return [self::refusal('site', Words::say('editions.copy.site-kind')), null];
        }
        $types = [];
        foreach ($kinds['types'] as $t) {
            $types[(string) $t['id']] = $t;
        }
        foreach ($spec['entries'] as $type) {
            if (!isset($types[$type])) {
                return [self::refusal('copy.entries', Words::say('editions.copy.type-missing', ['type' => $type])), null];
            }
        }

        $take = [];
        $skipped = [];
        $posts = 0;
        $items = [];
        foreach ($kinds['pages'] as $id => $kind) {
            $id = (string) $id;
            $what = match ($kind['kind']) {
                'page' => $spec['pages'],
                'part' => $spec['parts'],
                'entry' => $kind['type'] !== null && in_array($kind['type'], $spec['entries'], true),
                default => false,
            };
            if ($kind['kind'] === 'post') {
                $posts++;
            }
            if ($kind['kind'] === 'entry' && $kind['type'] !== null) {
                $items[$kind['type']] = ($items[$kind['type']] ?? 0) + 1;
            }
            if (!$what || !isset($rows[$id])) {
                continue;
            }
            // A translation goes with its original: one whose original was deleted is left.
            if (isset($kind['of']) && ($kinds['pages'][$kind['of']]['kind'] ?? null) !== 'page') {
                $skipped[] = ['id' => $id, 'reason' => 'original'];
                continue;
            }
            $take[$id] = $kind + ['source' => $rows[$id], 'meta' => $kind['kind'] === 'page' ? ($meta[$id] ?? null) : null];
        }

        // The pictures they name, from where the edition copied is written: only those it has.
        $media = [];
        $missing = [];
        foreach ($take as $page) {
            preg_match_all(self::MEDIA, $page['source'], $m);
            foreach ($m[1] as $name) {
                $file = $source['siteDir'] . '/media/' . $name;
                if (is_file($file) && !is_link($file)) {
                    $media[$name] = true;
                } else {
                    $missing[$name] = true;
                }
            }
        }

        $look = [];
        if ($spec['look']) {
            $dataDir = $this->editions->dataOf($from);
            foreach (['theme.json', 'types.json'] as $file) {
                if (is_file($dataDir . '/' . $file)) {
                    $look[] = $file;
                }
            }
            if (is_dir($dataDir . '/plugins')) {
                $look[] = 'plugins/';
            }
        }
        $entries = [];
        foreach ($types as $id => $t) {
            $entries[] = ['type' => $id, 'label' => (string) $t['label'], 'items' => $items[$id] ?? 0, 'copied' => in_array($id, $spec['entries'], true)];
        }
        $said = [
            'from' => $from['id'],
            'pages' => count(array_filter($take, static fn (array $p): bool => $p['kind'] === 'page')),
            'translations' => count(array_filter($take, static fn (array $p): bool => $p['kind'] === 'page' && isset($p['of']))),
            'parts' => count(array_filter($take, static fn (array $p): bool => $p['kind'] === 'part')),
            'entries' => $entries,
            'posts' => $posts,
            'media' => count($media),
            'mediaMissing' => count($missing),
            'look' => $look,
            'design' => $design !== null,
            // A plugin's on or off is not copied (editions.md §8): an admin turns it on in the new one.
            'plugins' => $spec['look'] && in_array('plugins/', $look, true) ? $kinds['plugins'] : [],
            'skipped' => $skipped,
            'links' => $this->unreached($take, $kinds, $meta, $written, $types),
        ];
        return [null, ['from' => $from, 'take' => $take, 'design' => $design, 'media' => array_keys($media), 'mediaDir' => $source['siteDir'] . '/media', 'said' => $said]];
    }

    /**
     * Writes plan $plan into the new edition of row $row (its folder, settings, operator's files and
     * database are there; it is not on the ledger yet): its pages as drafts, the translations' rows, its
     * design and the pictures, each file written (or folder made) put in $made for the caller to take
     * away when anything fails. Then the new edition is read back as it will be served: every page
     * must be of the kind it was. Throws when anything is not.
     *
     * @param list<array{0: string, 1: string}> $made ['file' | 'dir', path], in the order made
     */
    public function apply(array $plan, array $row, array &$made): void
    {
        // Opened as it will be served: its Api makes the tables its kind of site has (page_lang).
        $edition = ($this->open)($row);
        if (is_string($edition)) {
            throw new \RuntimeException('the new edition cannot be opened: ' . $edition);
        }
        $db = $edition['db'];
        $now = ($this->now)();
        // The write lock first, as every write transaction takes it (operations.md §8.2.2).
        $db->exec('BEGIN IMMEDIATE');
        try {
            $meta = $db->prepare('INSERT INTO page_meta (id, title, date, description, path, seo_title, noindex) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($plan['take'] as $id => $page) {
                // As a page is made: revision 0, never published, no versions (its history stays behind).
                (new PageStore($db, $id))->load($page['source']);
                if ($page['meta'] !== null) {
                    $meta->execute([$id, $page['meta']['title'], $page['meta']['date'], $page['meta']['description'], $page['meta']['path'], $page['meta']['seoTitle'], $page['meta']['noindex']]);
                }
            }
            // A translation names its original, which must be made first: the pages come in their ids'
            // order, where "en-exhibitors" is before "exhibitors", so they are tied once all are made.
            $lang = null;
            foreach ($plan['take'] as $id => $page) {
                if (isset($page['of'])) {
                    // Not published here: behind nothing until it is (i18n.md §2).
                    $lang ??= $db->prepare('INSERT INTO page_lang (id, lang, "of", based_on) VALUES (?, ?, ?, NULL)');
                    $lang->execute([$id, $page['lang'], $page['of']]);
                }
            }
            if ($plan['design'] !== null) {
                Design::startWith($db, $plan['design'], $now);
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            // Where the engine has taken it back already (a full disk, an error of the disk), there is
            // nothing to take back, and the error to tell is the first one.
            try {
                $db->exec('ROLLBACK');
            } catch (\PDOException) {
            }
            throw $e;
        }
        // The pictures: named by their content, so one already there is the same and is left.
        $dir = $edition['siteDir'] . '/media';
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0775, true)) {
                throw new \RuntimeException('cannot make the folder of the pictures');
            }
            $made[] = ['dir', $dir];
        }
        foreach ($plan['media'] as $name) {
            $to = $dir . '/' . $name;
            if (file_exists($to)) {
                continue;
            }
            $tmp = $dir . '/.' . $name . '.' . bin2hex(random_bytes(4));
            if (!@copy($plan['mediaDir'] . '/' . $name, $tmp) || !@rename($tmp, $to)) {
                @unlink($tmp);
                throw new \RuntimeException('cannot copy the picture ' . $name);
            }
            $made[] = ['file', $to];
        }
        if ($this->testHook !== null) {
            ($this->testHook)('copy');
        }
        // Read back: each page copied is the kind it was, and none became a post.
        $after = $edition['api']->forCopy()['pages'];
        foreach ($plan['take'] as $id => $page) {
            if (($after[$id]['kind'] ?? null) !== $page['kind'] || ($after[$id]['lang'] ?? null) !== ($page['lang'] ?? null)) {
                throw new \RuntimeException('the page ' . $id . ' is not read back as what it was');
            }
        }
    }

    /**
     * The links of what is copied to a page or a thing of the edition copied that is not copied (in
     * the new edition they reach nothing, until one is made there at the same address): how many, and
     * the first SAMPLE. Links to the blog are not counted (its posts stay one blog across the
     * editions, §9.1), nor those to files WGE did not write (as for any edition, §5).
     *
     * @return array{count: int, sample: list<array{from: string, to: string}>}
     */
    private function unreached(array $take, array $kinds, array $meta, array $written, array $types): array
    {
        $pathOf = static fn (string $id): string => ($meta[$id]['path'] ?? null) !== null && $meta[$id]['path'] !== '' ? $meta[$id]['path'] : Site::defaultPath($id);
        $copied = [];
        $there = array_fill_keys(array_map('strval', $written), true);
        foreach ($kinds['pages'] as $id => $kind) {
            if ($kind['kind'] === 'page') {
                $there[$pathOf((string) $id)] = true;
                if (isset($take[$id])) {
                    $copied[$pathOf((string) $id)] = true;
                }
            }
        }
        $found = [];
        $count = 0;
        $note = static function (string $from, string $to) use (&$found, &$count): void {
            $count++;
            if (count($found) < self::SAMPLE) {
                $found[] = ['from' => $from, 'to' => $to];
            }
        };
        $toPage = static function (string $from, string $href) use ($there, $copied, $note): void {
            if (!str_starts_with($href, '/') || str_starts_with($href, '//')) {
                return;
            }
            $path = ltrim((string) preg_replace('/[?#].*$/s', '', $href), '/');
            if ($path === '' || str_ends_with($path, '/')) {
                $path .= 'index.html';
            }
            if (str_starts_with($path, 'blog/') || str_starts_with($path, 'media/')) {
                return;
            }
            if (isset($there[$path]) && !isset($copied[$path])) {
                $note($from, $href);
            }
        };
        foreach ($take as $id => $page) {
            if ($page['kind'] === 'entry') {
                $type = $types[$page['type']] ?? null;
                $values = Data::valuesOf($page['source']);
                foreach ($type['fields'] ?? [] as $field) {
                    $value = $values[$field['name']] ?? null;
                    if (!is_string($value) || $value === '') {
                        continue;
                    }
                    if ($field['type'] === 'url') {
                        $toPage((string) $id, $value);
                    } elseif ($field['type'] === 'ref') {
                        $target = Data::PREFIX . $field['to'] . '-' . $value;
                        if (($kinds['pages'][$target]['kind'] ?? null) === 'entry' && !isset($take[$target])) {
                            $note((string) $id, $target);
                        }
                    }
                }
                continue;
            }
            try {
                $doc = $this->format->parse($page['source']);
            } catch (\Throwable) {
                continue;
            }
            foreach ($this->addresses($doc) as $href) {
                $toPage((string) $id, $href);
            }
        }
        return ['count' => $count, 'sample' => $found];
    }

    /** The addresses a page's source holds (the attributes Site::relink rewrites). @return list<string> */
    private function addresses(Node $node): array
    {
        $out = [];
        foreach ($this->urlAttributes[$node->type] ?? [] as $attr) {
            if (is_string($node->props[$attr] ?? null)) {
                $out[] = $node->props[$attr];
            }
        }
        foreach ($node->children ?? [] as $child) {
            array_push($out, ...$this->addresses($child));
        }
        return $out;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private static function refusal(string $key, string $message): array
    {
        return [422, ['ok' => false, 'reason' => 'edition-copy', 'key' => $key, 'message' => $message]];
    }
}
