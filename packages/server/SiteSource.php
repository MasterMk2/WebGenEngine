<?php
// The site's source as a zip, taken out and put back (docs/design/site-export.md, requirements R4):
// its pages, translations, header, footer, page for addresses not found, blog posts and data, each as
// it is kept (.wge, the source format; .json, as the editor writes a thing), with manifest.json saying
// which file is which and what each was when it was taken out, and the site's settings, theme, types
// and fonts for reading. Put back, nothing is published: a file changed by hand becomes its page's
// draft, through Api as the editor saves one, unless the page changed on the screen meanwhile; a new
// file makes a new page, post, thing or part; a file not touched writes nothing; a file gone deletes
// nothing. A check comes first, writing nothing, and the put back is refused when what it would do
// is not what the check said (the same zip is sent twice; nothing is kept between). Admins only
// (Standalone::ROUTES); the site on its own only (site-export.md §9).

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;
use WebGenEngine\Source\Parts;
use WebGenEngine\Source\SourceError;
use WebGenEngine\Source\SourceFormat;
use WebGenEngine\Source\Templates;

final class SiteSource
{
    public const FORMAT = 'webgenengine-site-source';
    public const VERSION = 1;

    /**
     * Every table WebGenEngine makes (packages/server/*.php's CREATE TABLE IF NOT EXISTS, the tests
     * aside), and whether taking the source out reads it ("read") or leaves it out ("left"): the test
     * reads the CREATE TABLEs and finds each here once. A table added (as Backups::RESTORED or KEPT
     * says, operations.md §3.2) gets a line here too (site-export.md §2.4).
     */
    public const TABLES = [
        // The pages, their drafts and live versions, titles and paths, which are in the bin, translations.
        'pages' => 'read',
        'versions' => 'read',
        'page_meta' => 'read',
        'deleted_pages' => 'read',
        'page_lang' => 'read',
        // The fonts chosen (design.json).
        'design_draft' => 'read',
        'design_versions' => 'read',
        // When a page goes out and who asked for it: what the server does with the pages, not their source.
        'schedules' => 'left',
        'review_requests' => 'left',
        // The ledger of the files written: it follows the site's folder.
        'site_files' => 'left',
        // People and how they sign in.
        'users' => 'left',
        'sessions' => 'left',
        'session_info' => 'left',
        'login_attempts' => 'left',
        'second_factors' => 'left',
        'recovery_codes' => 'left',
        // Each person's language for the admin screens (admin-english.md §4.1).
        'account_prefs' => 'left',
        'operator_files' => 'left',
        // Accounts of another provider, and the sign-ins at it in flight (external-login.md §4, §6).
        'external_accounts' => 'left',
        'external_flows' => 'left',
        'external_begins' => 'left',
        // What admins approved (the plugins' rules they turned off too), what the server did.
        'plugin_state' => 'left',
        'plugin_rule_offs' => 'left',
        'svc_nonces' => 'left',
        'cron_runs' => 'left',
        // What the site's forms took, and who is told of them by e-mail (someone's personal data).
        'form_messages' => 'left',
        'form_notify' => 'left',
        'form_notices' => 'left',
        // What the forms' rules did with those messages (rules.md): the server's record, as form_notices.
        'rule_runs' => 'left',
        // Which data the rules made (rules.md §3.3): the server's mark on the pages, not their source.
        'rule_entries' => 'left',
        // A front's editions (site-export.md §9: not here).
        'editions' => 'left',
        'edition_switches' => 'left',
        'moved_pages' => 'left',
        'moved_pages_hidden' => 'left',
        'edition_visibility' => 'left',
        'stopped_pages' => 'left',
        'edition_folders' => 'left',
        'edition_renames' => 'left',
        'folder_renames' => 'left',
        'top_page' => 'left',
        'view_tickets' => 'left',
        // Links that show a page's draft to someone not signed in (editor-ux.md §3.15): they open this server's pages only.
        'preview_links' => 'left',
        // A blog's categories and tags and which posts have them (taxonomy.md): not in a post's source,
        // and set on their own screen (terms.html) and the editor's panel, as a post's title and date
        // are; v0 neither writes them out nor puts them back (site-export.md §4.4, §13). A post made
        // from a zip has none.
        'terms' => 'left',
        'post_terms' => 'left',
        // The uploaded files' own names (media.md): the site's media/ folder is what there is, and a
        // file put back is listed from it (site-export.md §4.3).
        'media' => 'left',
        // What the security status moved aside (security-status.md): the server's, not the site's.
        'integrity_state' => 'left',
        // The people's own e-mail addresses, the browsers they signed in from, and the notices sent to
        // them (mail.md §12): someone's personal data, as the forms' messages are.
        'user_mail' => 'left',
        'login_devices' => 'left',
        // Who has a page open (editor-ux.md §6.1): minutes long, of the people.
        'page_presence' => 'left',
        'mail_notices' => 'left',
        // What the admins were told of the security status (security-status.md §13): this server's.
        'security_notices' => 'left',
        // Which WordPress items became which pages, the names given to Contact Form 7's forms, and each
        // import's record and report (wp-import.md §6.3, wp-plugin-data.md §2.5): what was done here,
        // not the site's source. The pages themselves (and the forms in them) go out as pages.
        'wp_import_items' => 'left',
        'wp_import_forms' => 'left',
        'wp_imports' => 'left',
        // The people's passkeys, the challenges in flight and their key (passkey.md §4): how they sign
        // in, as their passwords are, never the site's source.
        'passkeys' => 'left',
        'passkey_challenges' => 'left',
        'passkey_secrets' => 'left',
        // The key of the marks of the plugins' screens' files (plugin-admin-ui.md §1.3): this server's, never the site's source.
        'plugin_ui_secrets' => 'left',
        // The old addresses sent on (redirects.md §7): addresses of this site's past on the web, and the
        // pages put at them, which follow the site's folder as the ledger does; not the site's source.
        'redirects' => 'left',
        // The names of the parts people made and of their slots (nocode-plugins.md §2.6): written with
        // each part in the manifest; a part made from a zip takes its own name (site-export.md §2.1).
        'part_meta' => 'read',
        // Which pages are written without a layout, and which posts had their titles moved to the
        // layout's (classic-theme-import.md §3.7): what the server does with the pages, not their
        // source; the layouts themselves are pages (parts/post.wge and the others).
        'page_layout' => 'left',
        'post_titles' => 'left',
        // What the last writing of each page found of its parts (nocode-plugins.md §2.5): it follows the
        // site's files, as site_files; the pages written from a zip note their own.
        'part_problems' => 'left',
        // The slots' names each part published once (nocode-plugins.md §3.5): what this site's pages may
        // fill, kept so the editor never names a new slot so; a site made from a zip starts its own.
        'part_used_slots' => 'left',
        // What this site exported as plugins (nocode-plugins.md §4.9): its own record, never another site's source.
        'plugin_exports' => 'left',
        // What the checker said of the plugins' stylesheets (plugins.md §12.3): this server's, of its files.
        'plugin_styles' => 'left',
        // The Html contents its admins trusted to go out as written (rendering.md §7.23.6): this site's
        // decisions, never carried to another by its source.
        'raw_html' => 'left',
        // The access keys people gave their AI agents (mcp.md §7): how they sign in, as the sessions.
        'access_keys' => 'left',
    ];

    /** A source's bytes at most, as Api takes one (its MAX_SOURCE). */
    private const MAX_SOURCE = 2_000_000;
    /** manifest.json's bytes at most. */
    private const MAX_MANIFEST = 4_000_000;
    private const PAGE_ID = '/^[a-z0-9][a-z0-9-]{0,63}$/D';
    /**
     * A picture or a PDF the editor sent (Api::saveMedia), as a page's source or a thing's JSON names
     * it (EditionCopy::MEDIA: JSON may write the "/" as "\/").
     */
    private const MEDIA_IN_SOURCE = '#\.\.\\\\?/media\\\\?/([0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf))#';
    private const MEDIA_FILE = '#^media/([0-9a-f]{16})\.(jpg|png|gif|webp|pdf)$#D';
    /** An attribute's or a field's whole value naming a picture or a PDF the editor sent. */
    private const MEDIA_REF = '#^\.\./media/([0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf))$#D';
    /** A post's featured picture as page_meta keeps it (blog.md §15): only a name of this form is taken as a file's. */
    private const FEATURED = '/^[0-9a-f]{16}\.(?:jpg|png|gif|webp)$/D';
    /** The files of settings, put in for reading; never put back (site-export.md §4.4). */
    private const SETTINGS = ['site.json', 'theme.json', 'types.json', 'design.json'];
    private const README = 'README.txt';
    private const MANIFEST = 'manifest.json';
    private const BOM = "\xEF\xBB\xBF";
    private const TITLES = ['top' => 'トップページ', Site::NOT_FOUND => 'ページが見つかりません'];
    private const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** @var \Closure(): int */
    private \Closure $now;
    /**
     * @var array<string, array<string, string|null>>|null by component, the attributes that link (of type
     * url or embed), each with the attribute that must have words for it to be seen (null: none)
     */
    private ?array $linkAttrs = null;

    public function __construct(
        private readonly Api $api,
        private readonly PDO $db,
        private readonly SourceFormat $format,
        /** The site's data types (null: none declared) */
        private readonly ?Data $data,
        /** Where the site is written (its media/) */
        private readonly string $siteDir,
        /** The data folder: theme.json, types.json */
        private readonly string $dataDir,
        /** @var \Closure(string): string the site's settings as served, by SiteAdmin::KEYS' keys */
        private readonly \Closure $settings,
        /** Where the site is seen: the page for addresses not found is a site's that has one (site.md §11) */
        private readonly ?string $siteUrl,
        private readonly string $timeZone = Schedules::DEFAULT_TIME_ZONE,
        ?\Closure $now = null,
        /** The zip's bytes at most (null: from Zip::LIMITS and what this PHP takes in a request, limit()) */
        private readonly ?int $limit = null,
        /** Whether zlib is there (null: whether this PHP has it); for the tests */
        private readonly ?bool $zlib = null,
        /**
         * New pages, posts, things and parts one put back makes at most (each new page has Api read
         * every page for its address, so many take long: review 2026-12-10). The rest wait for the next.
         */
        private readonly int $maxNew = 200,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    // ------------------------------------------------------------ the ways (GET /api/site-source, POST …/export, …/check, …/import)

    /**
     * One of the ways, after Standalone let an admin in: $what is "" (what the screen needs to know),
     * export, check or import. An export that is made answers [200, {zip, filename, skipped}], which
     * Standalone sends as the file; every other answer is JSON. Put back, $record is told of each
     * file as soon as it is written (the way of Api it went through and its status), so the record
     * of changes has it however the put back ends (review 2026-12-10); the answer's results say them
     * too ("api", "status").
     *
     * @param array<string, string> $headers the request's, lower-case names (host and x-svc-actor are passed on to Api)
     * @param (\Closure(string, int): void)|null $record
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(string $method, string $what, string $body, array $headers, ?\Closure $record = null): array
    {
        if ($what === '') {
            return $method === 'GET' ? [200, $this->info()] : [405, ['ok' => false, 'reason' => 'method']];
        }
        if ($method !== 'POST') {
            return [405, ['ok' => false, 'reason' => 'method']];
        }
        // A body PHP threw away (larger than post_max_size) comes as nothing, though its length was said.
        if ($body === '' && (int) ($headers['content-length'] ?? 0) > 0) {
            return [413, ['ok' => false, 'reason' => 'too-large', 'limit' => $this->limit()]];
        }
        $input = json_decode($body, true);
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        if ($what === 'export') {
            $of = $input['of'] ?? 'draft';
            $media = $input['media'] ?? false;
            if (!in_array($of, ['draft', 'published'], true) || !is_bool($media)) {
                return [400, ['ok' => false, 'reason' => 'bad-request']];
            }
            return $this->export($of, $media);
        }
        $zip = $input['zip'] ?? null;
        if (!is_string($zip) || strlen($zip) > intdiv($this->limit() * 4, 3) + 8) {
            return is_string($zip) ? [413, ['ok' => false, 'reason' => 'too-large', 'limit' => $this->limit()]] : [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $bytes = base64_decode($zip, true);
        if ($bytes === false) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $expected = $input['plan'] ?? null;
        $zip = $input = null;
        [$refused, $plan] = $this->plan($bytes);
        if ($refused !== null) {
            return $refused;
        }
        if ($what === 'check') {
            return [200, ['ok' => true] + self::said($plan)];
        }
        if (!is_string($expected)) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        // Something changed since the check (a draft saved, a page made): nothing is written, the new check is said.
        if (!hash_equals($plan['hash'], $expected)) {
            return [409, ['ok' => false, 'reason' => 'plan-changed'] + self::said($plan)];
        }
        return [200, ['ok' => true] + $this->apply($plan, $headers, $record)];
    }

    /**
     * The zip's bytes at most: Zip::LIMITS', and what a request may bring in this PHP (sent as base64
     * in JSON: 4/3 of it, post_max_size) and hold (the body, its decoding and the bytes together,
     * memory_limit: a put back near the limit was measured at 4.7 times the zip at its peak, a check
     * at 3.9 times, 2026-12-10; site-export.md §5.4), whichever is least.
     */
    public function limit(): int
    {
        if ($this->limit !== null) {
            return $this->limit;
        }
        $limit = Zip::LIMITS['bytes'];
        $post = self::iniBytes((string) ini_get('post_max_size'));
        if ($post > 0) {
            $limit = min($limit, intdiv(($post - 1024) * 3, 4));
        }
        $memory = self::iniBytes((string) ini_get('memory_limit'));
        if ($memory > 0) {
            $limit = min($limit, intdiv($memory - 24 * 1024 * 1024, 5));
        }
        return max(0, $limit);
    }

    /**
     * The sources' bytes an export takes out at most, all held at once to be zipped: four times the
     * zip's (text deflates, and a larger zip could not be put back here anyway), within Zip::LIMITS'
     * total and a third of what memory_limit leaves (the sources, their deflated copies and the zip:
     * measured at 2.4 times the sources at its peak, 2026-12-10).
     */
    public function sourceLimit(): int
    {
        $limit = min($this->limit() * 4, Zip::LIMITS['totalBytes']);
        $memory = $this->limit === null ? self::iniBytes((string) ini_get('memory_limit')) : 0;
        if ($memory > 0) {
            $limit = min($limit, intdiv($memory - 24 * 1024 * 1024, 3));
        }
        return max(0, $limit);
    }

    /** An ini value such as "8M" in bytes; 0 or less for none (no limit). */
    public static function iniBytes(string $value): int
    {
        if (preg_match('/^\s*(-?\d+)\s*([kKmMgG]?)\s*$/D', $value, $m) !== 1) {
            return 0;
        }
        return (int) $m[1] * match (strtolower($m[2])) { 'k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3, default => 1 };
    }

    /**
     * What the screen shows before anything is chosen: the limits, how large the sources of each
     * choice are, and the pictures it would bring. Read page by page, never all at once.
     */
    private function info(): array
    {
        $scan = $this->scan();
        $media = [];
        foreach (['draft', 'published'] as $of) {
            $sizes = $this->mediaSizes($scan[$of]['media']);
            $media[$of] = ['count' => count($sizes), 'bytes' => array_sum($sizes)];
        }
        return ['ok' => true, 'limit' => $this->limit(), 'sourceLimit' => $this->sourceLimit(), 'bytes' => ['draft' => $scan['draft']['bytes'], 'published' => $scan['published']['bytes']], 'zlib' => $this->zlib ?? Zip::zlib(), 'kind' => $this->kind(), 'media' => $media];
    }

    /**
     * For drafts and for what is published: the bytes of the sources (the bin's pages aside) and the
     * pictures they and the site's icon and share picture name; one row at a time.
     *
     * @return array{draft: array{bytes: int, media: list<string>}, published: array{bytes: int, media: list<string>}}
     */
    private function scan(): array
    {
        $out = ['draft' => ['bytes' => 0, 'media' => []], 'published' => ['bytes' => 0, 'media' => []]];
        $q = $this->db->query('SELECT p.draft_source, v.source AS live FROM pages p LEFT JOIN versions v ON v.page = p.id AND v.id = p.published
            WHERE p.id NOT IN (SELECT id FROM deleted_pages)');
        while (($r = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
            foreach (['draft' => $r['draft_source'], 'published' => $r['live']] as $of => $source) {
                if ($source === null) {
                    continue;
                }
                $out[$of]['bytes'] += strlen((string) $source);
                foreach (self::mediaIn((string) $source) as $name) {
                    $out[$of]['media'][$name] = true;
                }
            }
        }
        foreach ($this->settingsMedia() as $name) {
            $out['draft']['media'][$name] = $out['published']['media'][$name] = true;
        }
        // The posts' featured pictures (blog.md §15), named in their meta: with the drafts, and with what is
        // published for a post published (as the export of each takes them, collect).
        $q = $this->db->query("SELECT m.featured, p.published FROM page_meta m JOIN pages p ON p.id = m.id WHERE m.featured <> '' AND m.id NOT IN (SELECT id FROM deleted_pages)");
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            if (preg_match(self::FEATURED, (string) $r[0]) !== 1) {
                continue;
            }
            $out['draft']['media'][(string) $r[0]] = true;
            if ($r[1] !== null) {
                $out['published']['media'][(string) $r[0]] = true;
            }
        }
        foreach ($out as $of => $o) {
            $names = array_map('strval', array_keys($o['media']));
            sort($names);
            $out[$of]['media'] = $names;
        }
        return $out;
    }

    /** @return list<string> the pictures and PDFs a source names, each once */
    private static function mediaIn(string $source): array
    {
        preg_match_all(self::MEDIA_IN_SOURCE, $source, $m);
        return array_values(array_unique($m[1]));
    }

    /** @return list<string> the site's icon and share picture, when they are its own uploads */
    private function settingsMedia(): array
    {
        $names = [];
        foreach (['icon', 'image'] as $key) {
            if (preg_match('#^/media/([0-9a-f]{16}\.(?:jpg|png|gif|webp))$#D', trim(($this->settings)($key)), $m) === 1) {
                $names[] = $m[1];
            }
        }
        return $names;
    }

    // ------------------------------------------------------------ taking it out (site-export.md §3)

    /** @return array{0: int, 1: array<string, mixed>} */
    private function export(string $of, bool $withMedia): array
    {
        $limit = $this->limit();
        // Said before the sources are read: a site whose drafts are larger than this PHP can hold
        // while it zips them is refused at once (review 2026-12-10).
        $sources = $this->scan()[$of]['bytes'];
        if ($sources > $this->sourceLimit()) {
            return [413, ['ok' => false, 'reason' => 'too-large', 'what' => 'sources', 'bytes' => $sources, 'limit' => $this->sourceLimit()]];
        }
        $taken = $this->collect($of);
        $files = $taken['files'];
        if ($withMedia) {
            $sizes = $this->mediaSizes($taken['media']);
            $bytes = array_sum(array_map(static fn (array $f): int => strlen($f['bytes']), $files)) + array_sum($sizes);
            if ($bytes > $limit) {
                return [413, ['ok' => false, 'reason' => 'too-large', 'what' => 'media', 'bytes' => $bytes, 'limit' => $limit]];
            }
            foreach (array_keys($sizes) as $name) {
                $read = @file_get_contents($this->siteDir . '/media/' . $name);
                if (is_string($read)) {
                    $files[] = ['file' => 'media/' . $name, 'bytes' => $read, 'item' => ['kind' => 'media']];
                }
            }
        }
        $at = intdiv(($this->now)(), 1000);
        $when = (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone($this->timeZone));
        $manifest = [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported' => $when->format('Y-m-d\TH:i:sP'),
            'of' => $of,
            'site' => $taken['site'],
            'files' => array_map(static fn (array $f): array => ['file' => $f['file']] + $f['item'] + ['sha256' => hash('sha256', $f['bytes'])], $files),
        ] + ($taken['skipped'] === [] ? [] : ['skipped' => $taken['skipped']]);
        $entries = [[self::MANIFEST, json_encode($manifest, self::JSON) . "\n"], [self::README, self::readme($of)]];
        foreach ($files as $f) {
            $entries[] = [$f['file'], $f['bytes']];
        }
        $files = $taken = null;
        try {
            $zip = Zip::build($entries, $at, $this->timeZone, $this->zlib);
        } catch (\InvalidArgumentException $e) {
            error_log('wge: the site\'s source could not be put in a zip: ' . $e->getMessage());
            return [500, ['ok' => false, 'reason' => 'export-failed']];
        }
        if (strlen($zip) > $limit) {
            return [413, ['ok' => false, 'reason' => 'too-large', 'what' => 'zip', 'bytes' => strlen($zip), 'limit' => $limit]];
        }
        return [200, ['zip' => $zip, 'filename' => 'webgenengine-' . $of . '-' . $when->format('Ymd-Hi') . '.zip', 'skipped' => count($manifest['skipped'] ?? [])]];
    }

    /**
     * What a zip of $of holds, read in one transaction (as EditionCopy::plan reads an edition): each
     * file with its bytes and what the manifest says of it, the site's kind, the pictures named, and
     * the pages left out because another one's file has their name (two pages with one address, as a
     * blog taken away leaves its posts; review 2026-12-10) or the name could not be one in a zip.
     *
     * @return array{files: list<array{file: string, bytes: string, item: array<string, mixed>}>, site: array<string, mixed>, media: list<string>, skipped: list<array{id: string, file: string, reason: string}>}
     */
    private function collect(string $of): array
    {
        $this->db->beginTransaction();
        try {
            $kinds = $this->api->forCopy();
            // Only the sources of $of: never the drafts and the live versions together (sourceLimit counts one).
            $rows = $this->db->query('SELECT p.id, ' . ($of === 'draft' ? 'p.draft_source' : 'v.source') . ' AS source, v.id IS NOT NULL AS live FROM pages p LEFT JOIN versions v ON v.page = p.id AND v.id = p.published
                WHERE p.id NOT IN (SELECT id FROM deleted_pages)')->fetchAll(PDO::FETCH_ASSOC);
            $meta = [];
            foreach ($this->db->query('SELECT id, title, date, description, path, featured, seo_title, noindex FROM page_meta')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $meta[(string) $r['id']] = $r;
            }
            // The names of the parts people made and of their slots (nocode-plugins.md §2.6), when there are any.
            $partMeta = [];
            if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'part_meta'")->fetchColumn() !== false) {
                foreach ($this->db->query('SELECT id, label, slots FROM part_meta')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $partMeta[(string) $r['id']] = ['label' => (string) $r['label'], 'slots' => json_decode((string) $r['slots'], true) ?? []];
                }
            }
            $design = $this->design($of);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        $sources = [];
        foreach ($rows as $r) {
            $sources[(string) $r['id']] = ['bytes' => $r['source'] === null ? null : (string) $r['source'], 'live' => (bool) $r['live']];
        }
        $rows = null;
        $langs = $kinds['langs'];
        $files = [];
        $names = [];
        $skipped = [];
        foreach ($kinds['pages'] as $id => $kind) {
            // An id of digits only is an integer key here.
            $id = (string) $id;
            $source = $sources[$id] ?? null;
            $bytes = $source['bytes'] ?? null;
            $file = $this->fileOf($id, $kind, $meta[$id]['path'] ?? null);
            if ($bytes === null || $file === null) {
                continue;
            }
            if (Zip::nameProblem($file) !== null || isset($names[strtolower($file)])) {
                $skipped[] = ['id' => $id, 'file' => $file, 'reason' => isset($names[strtolower($file)]) ? 'same-file' : 'name'];
                continue;
            }
            $names[strtolower($file)] = true;
            $m = $meta[$id] ?? null;
            // The page for addresses not found is a page to Api, and listed with the parts here (its id is part-404).
            $item = ['kind' => $id === Site::NOT_FOUND ? 'part' : $kind['kind'], 'id' => $id];
            if (in_array($kind['kind'], ['page', 'other', 'post'], true)) {
                $item['title'] = $m !== null ? (string) $m['title'] : (self::TITLES[$id] ?? $id);
            }
            if (($kind['kind'] === 'page' || $kind['kind'] === 'other') && $id !== Site::NOT_FOUND) {
                $item['path'] = $m !== null && $m['path'] !== null && $m['path'] !== '' ? (string) $m['path'] : Site::defaultPath($id);
                $item['description'] = (string) ($m['description'] ?? '');
                if ($langs !== null && $id !== Site::NOT_FOUND) {
                    $item['lang'] = $kind['lang'] ?? $langs[0];
                    if (isset($kind['of'])) {
                        $item['of'] = (string) $kind['of'];
                    }
                }
            } elseif ($kind['kind'] === 'post') {
                $item['date'] = (string) ($m['date'] ?? '');
                $item['description'] = (string) ($m['description'] ?? '');
                // Its featured picture's name, when one is set (blog.md §15); its file goes with the pictures below.
                if (preg_match(self::FEATURED, (string) ($m['featured'] ?? '')) === 1) {
                    $item['featured'] = (string) $m['featured'];
                }
            } elseif ($kind['kind'] === 'entry') {
                $item['type'] = $kind['type'];
                $item['title'] = Data::titleOf($this->data->type($kind['type']), $bytes);
            } elseif (isset($kind['lang'])) {
                $item['lang'] = $kind['lang'];
            } elseif (isset($partMeta[$id])) {
                // A part people made: its name to show and its slots' (site-export.md §2.1, nocode-plugins.md §2.6).
                $item += $partMeta[$id];
            }
            // A page's or a post's title for search results and "not shown in search engines", when set
            // (wp-import.md §12.9; site-export.md §2.1).
            if ($m !== null && in_array($kind['kind'], ['page', 'other', 'post'], true) && $id !== Site::NOT_FOUND) {
                if ((string) ($m['seo_title'] ?? '') !== '') {
                    $item['seoTitle'] = (string) $m['seo_title'];
                }
                if ((int) ($m['noindex'] ?? 0) === 1) {
                    $item['noindex'] = true;
                }
            }
            $item['published'] = $source['live'];
            $files[] = ['file' => $file, 'bytes' => $bytes, 'item' => $item];
        }
        $sources = null;
        usort($files, static fn (array $a, array $b): int => [self::order($a['file']), $a['file']] <=> [self::order($b['file']), $b['file']]);
        // The settings, for reading: as served (site.json), the operator's files, the fonts.
        $settings = [];
        foreach (array_keys(SiteAdmin::KEYS) as $key) {
            $value = trim(($this->settings)((string) $key));
            if ($value !== '') {
                $settings[$key] = $value;
            }
        }
        $more = [['site.json', json_encode((object) $settings, self::JSON) . "\n"]];
        foreach (['theme.json', 'types.json'] as $name) {
            $read = is_file($this->dataDir . '/' . $name) ? @file_get_contents($this->dataDir . '/' . $name) : false;
            if (is_string($read)) {
                $more[] = [$name, $read];
            }
        }
        if ($design !== null) {
            $more[] = ['design.json', json_encode($design, self::JSON) . "\n"];
        }
        $front = array_map(static fn (array $f): array => ['file' => $f[0], 'bytes' => $f[1], 'item' => ['kind' => 'settings']], $more);
        // The pictures and PDFs the files use, and the site's icon and share picture when they are its own.
        $media = [];
        foreach ($files as $f) {
            foreach (self::mediaIn($f['bytes']) as $name) {
                $media[$name] = true;
            }
            // A post's featured picture (blog.md §15), named in its meta rather than its source.
            if (isset($f['item']['featured'])) {
                $media[$f['item']['featured']] = true;
            }
        }
        foreach ($this->settingsMedia() as $name) {
            $media[$name] = true;
        }
        $media = array_map('strval', array_keys($media));
        sort($media);
        return [
            'files' => [...$front, ...$files],
            'site' => ['kind' => $this->kind(), 'name' => trim(($this->settings)('name')) ?: trim(($this->settings)('blogTitle'))] + ($langs !== null ? ['langs' => $langs] : []),
            'media' => $media,
            'skipped' => $skipped,
        ];
    }

    /**
     * Where a page of the server is in the zip (site-export.md §2.1), or null for one not put in (a
     * thing whose type is not declared now). Pages by the path they are written at, parts by their id
     * without "part-" (the page for addresses not found too), posts by id, things by type and name.
     */
    private function fileOf(string $id, array $kind, ?string $path): ?string
    {
        if ($kind['kind'] === 'part' || $id === Site::NOT_FOUND) {
            return 'parts/' . substr($id, strlen(Site::PART_PREFIX)) . '.wge';
        }
        if ($kind['kind'] === 'post') {
            return 'posts/' . $id . '.wge';
        }
        if ($kind['kind'] === 'entry') {
            return $kind['type'] === null || $this->data?->type($kind['type']) === null ? null
                : 'data/' . $kind['type'] . '/' . substr($id, strlen(Data::PREFIX . $kind['type'] . '-')) . '.json';
        }
        return 'pages/' . substr(self::pathOf($id, $path), 0, -strlen('.html')) . '.wge';
    }

    /** A site's page's path: the one it was given, else the one it has by its id (Api::pathOf). */
    private static function pathOf(string $id, mixed $path): string
    {
        return is_string($path) && $path !== '' ? $path : Site::defaultPath($id);
    }

    /** The order of the folders in the zip: pages, parts, posts, data, pictures. */
    private static function order(string $file): int
    {
        return match (explode('/', $file)[0]) { 'pages' => 1, 'parts' => 2, 'posts' => 3, 'data' => 4, default => 5 };
    }

    /** The fonts chosen, as design.json says them: the draft (or the live one before any draft) or the live one; null for none. */
    private function design(string $of): ?array
    {
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'design_versions'")->fetchColumn() === false) {
            return null;
        }
        $live = $this->db->query('SELECT design FROM design_versions WHERE undone_at IS NULL ORDER BY n DESC LIMIT 1')->fetchColumn();
        $draft = $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'design_draft'")->fetchColumn() !== false
            ? $this->db->query('SELECT design FROM design_draft WHERE id = 1')->fetchColumn() : false;
        $kept = $of === 'draft' && $draft !== false ? $draft : $live;
        $design = is_string($kept) ? json_decode($kept, true) : null;
        return is_array($design) ? $design : null;
    }

    /** @param list<string> $names @return array<string, int> each picture there is, by name, with its bytes */
    private function mediaSizes(array $names): array
    {
        $sizes = [];
        foreach ($names as $name) {
            $file = $this->siteDir . '/media/' . $name;
            if (is_file($file) && !is_link($file)) {
                $sizes[$name] = (int) filesize($file);
            }
        }
        return $sizes;
    }

    /** "site", "blog", "site-blog" or "none", as SiteAdmin::kindOf says. */
    private function kind(): string
    {
        $copy = $this->api->forCopy();
        return $copy['site'] ? ($copy['blog'] ? 'site-blog' : 'site') : ($copy['blog'] ? 'blog' : 'none');
    }

    private static function readme(string $of): string
    {
        $what = $of === 'draft' ? '下書き（編集画面でいま編集している内容）' : '公開中の内容';
        return <<<TEXT
            WebGenEngine のサイトのソース一式です。内容は{$what}です。

            ・pages/   ページ（ファイル名は公開するアドレス。pages/access.wge は /access.html）
            ・parts/   共通パーツ（header.wge はヘッダー、footer.wge はフッター、404.wge は見つからないときのページ。ほかの名前は、作った共通パーツ）
            ・posts/   ブログの記事
            ・data/    データ（データの種類ごとのフォルダに 1 件ずつ）
            ・media/   画像・PDF（含めると選んだときだけ）
            ・site.json・theme.json・types.json・design.json  サイト設定・色とスタイル・データの種類・フォント（参考。インポートしても変わりません）
            ・manifest.json  どのファイルがどのページかの一覧。インポートに必要なので、削除したり書き換えたりしないでください

            編集のしかた
            ・.wge と .json は UTF-8 のテキストです。テキストエディタで編集してください
            ・ファイルの名前は変えないでください（名前が、書き込み先のページのアドレスと合わないファイルはインポートしません）
            ・編集したら、フォルダごと（または中身を）zip にして、編集画面の「エクスポート・インポート」からインポートします
            ・インポートすると、編集したページは下書きになります。公開中のページは変わりません。公開は各ページの編集画面で行います
            ・新しいページは pages/ に .wge のファイルを追加すると作成できます（タイトルは最初の見出し）
            ・ファイルを削除しても、ページは削除されません

            TEXT;
    }

    // ------------------------------------------------------------ the check (site-export.md §4)

    /**
     * What putting $zip back would do, file by file, and its hash (the same zip and the same server
     * give the same plan): or the refusal of the zip as a whole. Each file is opened, judged and let
     * go; what would be written is opened again when it is written (apply), never held here.
     *
     * @return array{0: array{0: int, 1: array<string, mixed>}|null, 1: array<string, mixed>|null}
     */
    private function plan(string $zip): array
    {
        try {
            $entries = Zip::read($zip, ['bytes' => $this->limit()], $this->zlib);
        } catch (ZipError $e) {
            return [[422, ['ok' => false, 'reason' => 'zip', 'zip' => $e->reason] + ($e->entry === null ? [] : ['entry' => $e->entry])], null];
        }
        $items = [];
        // Files by name; those whose names cannot be read are said so, and not looked into. Names of
        // digits only are integer keys in PHP's arrays: every name taken from a key is made a string.
        $byName = [];
        $wrapped = [];
        $unread = [];
        foreach ($entries as $e) {
            if ($e['dir']) {
                continue;
            }
            if ($e['name'] !== null) {
                $byName[$e['name']] = $e;
            } elseif ($e['tail'] !== null) {
                $wrapped[$e['folder']][$e['tail']] = $e;
            } else {
                $unread[] = $e;
            }
        }
        // Explorer's zip of the folder taken out, given a Japanese name (Shift_JIS without the mark,
        // measured 2026-12-10): only that folder's name cannot be read, and it is taken off.
        if ($byName === [] && count($wrapped) === 1 && isset(reset($wrapped)[self::MANIFEST])) {
            $byName = reset($wrapped);
            $wrapped = [];
        }
        foreach ($wrapped as $files) {
            array_push($unread, ...array_values($files));
        }
        foreach ($unread as $e) {
            $items[] = ['file' => $e['shown'], 'state' => 'unread', 'reason' => 'name'];
        }
        $byName = self::unwrap($byName);
        if (!isset($byName[self::MANIFEST])) {
            // Whose names could not be read is said apart: there may be a manifest among them.
            return [[422, ['ok' => false, 'reason' => 'manifest', 'problem' => $unread === [] ? 'missing' : 'names']], null];
        }
        $read = static fn (string $name): string => Zip::extract($zip, $byName[$name]);
        if ($byName[self::MANIFEST]['usize'] > self::MAX_MANIFEST) {
            return [[422, ['ok' => false, 'reason' => 'manifest', 'problem' => 'json']], null];
        }
        $manifest = json_decode(self::normalize($read(self::MANIFEST), false, false), true);
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT) {
            return [[422, ['ok' => false, 'reason' => 'manifest', 'problem' => is_array($manifest) ? 'format' : 'json']], null];
        }
        if (($manifest['version'] ?? null) !== self::VERSION) {
            return [[422, ['ok' => false, 'reason' => 'manifest', 'problem' => 'version']], null];
        }
        if (!is_array($manifest['files'] ?? null) || !array_is_list($manifest['files']) || count($manifest['files']) > Zip::LIMITS['entries']) {
            return [[422, ['ok' => false, 'reason' => 'manifest', 'problem' => 'files']], null];
        }
        // Said back as they are only when they are what an export writes.
        $of = in_array($manifest['of'] ?? null, ['draft', 'published'], true) ? $manifest['of'] : null;
        $exported = is_string($manifest['exported'] ?? null) && preg_match('/^[0-9T:+-]{19,25}$/D', $manifest['exported']) === 1 ? $manifest['exported'] : null;
        $server = $this->server();
        $claimed = [self::MANIFEST => true, self::README => true];
        $ids = [];
        $taken = $server['ids'];
        // Pictures and PDFs are judged last, once it is known what uses them.
        $pictures = [];
        foreach ($manifest['files'] as $item) {
            $file = is_array($item) && is_string($item['file'] ?? null) ? $item['file'] : null;
            if ($file === null || isset($claimed[$file])) {
                $items[] = ['file' => $file ?? '', 'state' => 'unread', 'reason' => 'manifest-item'];
                continue;
            }
            $claimed[$file] = true;
            if (($item['kind'] ?? null) === 'media') {
                $pictures[] = [$file, $item];
                continue;
            }
            $items[] = $this->judgeListed($item, $file, $byName, $read, $server, $ids);
        }
        // Files the manifest does not name: new ones, by where they are (§4.3).
        $new = array_values(array_diff(array_map('strval', array_keys($byName)), array_map('strval', array_keys($claimed))));
        sort($new, SORT_STRING);
        $made = 0;
        foreach ($new as $file) {
            if (str_starts_with($file, 'media/')) {
                $pictures[] = [$file, null];
                continue;
            }
            $judged = $this->judgeNew($file, $byName[$file], $read, $server, $taken);
            // At most maxNew made in one put back (review 2026-12-10); the rest are said so, for the next.
            if ($judged['state'] === 'new' && ++$made > $this->maxNew) {
                $judged = ['file' => $judged['file'], 'kind' => $judged['kind'], 'state' => 'refused', 'reason' => 'too-many-new'];
            }
            $items[] = $judged;
        }
        // A picture or PDF is added only when a file put back or a page of the site links to it, as
        // the parser reads it (review 2026-12-10: never a file nothing links to, which would sit in
        // the site's folder unseen; a name in a text or a comment is no link). Which files put back
        // use each is kept: put back, it is added only once one of them is written (apply).
        $used = $server['media'];
        $by = [];
        foreach ($items as $it) {
            if (in_array($it['state'], ['change', 'new'], true)) {
                foreach ($it['_refs'] ?? [] as $name) {
                    $used[$name] = true;
                    $by[$name][] = $it['_file'];
                }
            }
        }
        $adding = [];
        foreach ($pictures as [$file, $item]) {
            $judged = $item !== null && !isset($byName[$file]) ? ['file' => $file, 'kind' => 'media', 'state' => 'missing']
                : ($item !== null && !(is_string($item['sha256'] ?? null) && preg_match(self::MEDIA_FILE, $file) === 1) ? ['file' => $file, 'kind' => 'media', 'state' => 'unread', 'reason' => 'manifest-item']
                : (preg_match(self::MEDIA_FILE, $file) === 1 ? $this->judgeMedia($file, $byName[$file], $read, $used) : ['file' => $file, 'state' => 'unread', 'reason' => 'unknown']));
            if ($judged['state'] === 'new') {
                $name = substr($file, strlen('media/'));
                $adding[$name] = true;
                $judged += ['_by' => $by[$name] ?? [], '_server' => isset($server['media'][$name])];
            }
            $items[] = $judged;
        }
        // Pictures the sources put back use, that neither the site nor the zip has.
        foreach ($items as $k => $it) {
            if (in_array($it['state'], ['change', 'new'], true) && ($it['_refs'] ?? []) !== []) {
                $missing = array_values(array_filter($it['_refs'], fn (string $n): bool => !isset($adding[$n]) && !is_file($this->siteDir . '/media/' . $n)));
                if ($missing !== []) {
                    $items[$k]['missingMedia'] = $missing;
                }
            }
        }
        $actions = [];
        foreach ($items as $it) {
            if (in_array($it['state'], ['change', 'new'], true)) {
                $actions[] = [$it['file'], $it['state'], $it['id'] ?? null, $it['path'] ?? null, $it['_sha'] ?? null];
            }
        }
        return [null, ['hash' => hash('sha256', json_encode([$of, $actions], JSON_THROW_ON_ERROR)), 'of' => $of, 'exported' => $exported, 'items' => $items, 'read' => $read]];
    }

    /**
     * A zip of the folder the files were taken out to (the most likely way to make one again): every
     * name under one folder that has manifest.json in it, and none at the root. That folder is taken
     * off the names.
     *
     * @param array<string|int, array> $byName
     * @return array<string|int, array>
     */
    private static function unwrap(array $byName): array
    {
        if (isset($byName[self::MANIFEST]) || $byName === []) {
            return $byName;
        }
        $first = array_values(array_unique(array_map(static fn (string $n): string => explode('/', $n)[0], array_map('strval', array_keys($byName)))));
        if (count($first) !== 1 || !isset($byName[$first[0] . '/' . self::MANIFEST])) {
            return $byName;
        }
        $out = [];
        foreach ($byName as $name => $e) {
            $out[substr((string) $name, strlen($first[0]) + 1)] = $e;
        }
        return $out;
    }

    /**
     * The server as the check sees it, read in one transaction, one row at a time: each page's
     * draft as its hash, revision and line ends (never the sources themselves), a thing's title; every
     * id (the bin's too); those in the bin; titles and paths; the paths pages have; the pictures the
     * drafts and the pages on the site use; the site's kind and languages.
     */
    private function server(): array
    {
        $this->db->beginTransaction();
        try {
            $copy = $this->api->forCopy();
            $drafts = [];
            $media = [];
            $q = $this->db->query('SELECT id, draft_source, draft_revision FROM pages');
            while (($r = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
                $id = (string) $r['id'];
                $source = (string) $r['draft_source'];
                $entry = $this->data?->entryOf($id);
                $drafts[$id] = ['sha' => hash('sha256', $source), 'revision' => (int) $r['draft_revision'], 'bom' => str_starts_with($source, self::BOM), 'cr' => str_contains($source, "\r")]
                    + ($entry !== null ? ['title' => Data::titleOf($this->data->type($entry[0]), $source)] : []);
                foreach ($this->refsIn($id, $source) as $name) {
                    $media[$name] = true;
                }
            }
            // What is published and what will be at its time (Media::uses reads them too, with the
            // versions of before: a file only those use is not added back).
            $q = $this->db->query('SELECT p.id, v.source FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published');
            while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
                foreach ($this->refsIn((string) $r[0], (string) $r[1]) as $name) {
                    $media[$name] = true;
                }
            }
            if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schedules'")->fetchColumn() !== false) {
                $q = $this->db->query('SELECT page, source FROM schedules');
                while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
                    foreach ($this->refsIn((string) $r[0], (string) $r[1]) as $name) {
                        $media[$name] = true;
                    }
                }
            }
            $deleted = [];
            foreach ($this->db->query('SELECT id FROM deleted_pages')->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $deleted[(string) $id] = true;
            }
            $meta = [];
            foreach ($this->db->query('SELECT id, title, date, description, path, featured, seo_title, noindex FROM page_meta')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $meta[(string) $r['id']] = $r;
                // A post's featured picture (blog.md §15) is its use too, as Media::uses counts it.
                if (preg_match(self::FEATURED, (string) $r['featured']) === 1) {
                    $media[(string) $r['featured']] = true;
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        foreach ($this->settingsMedia() as $name) {
            $media[$name] = true;
        }
        // The paths pages are written at or will be (Api::checkPathFree): the bin's too, which may come back.
        $paths = [];
        foreach (array_keys($drafts) as $id) {
            $id = (string) $id;
            $kind = $copy['pages'][$id]['kind'] ?? null;
            $path = $meta[$id]['path'] ?? null;
            if ($path !== null && $path !== '') {
                $paths[(string) $path] = $id;
            } elseif ($copy['site'] && !Data::reserved($id) && !Site::isPart($id) && !str_starts_with($id, Site::PART_PREFIX . 'header-') && !str_starts_with($id, Site::PART_PREFIX . 'footer-')
                && ($id === 'top' || $id === Site::NOT_FOUND || !$copy['blog']) && $kind !== 'post') {
                $paths[Site::defaultPath($id)] = $id;
            }
        }
        $ids = [];
        foreach (array_keys($drafts) as $id) {
            $ids[(string) $id] = true;
        }
        return ['copy' => $copy, 'drafts' => $drafts, 'deleted' => $deleted, 'meta' => $meta, 'paths' => $paths, 'ids' => $ids, 'media' => $media];
    }

    /**
     * A page of the server as the check names it, never as the manifest does (review 2026-12-10): its
     * title and, for a site's page, the address it is written at. Nothing for a part.
     *
     * @return array{title?: string, path?: string}
     */
    private static function label(string $id, string $kind, array $server): array
    {
        $m = $server['meta'][$id] ?? null;
        return match ($kind) {
            'page', 'other' => ['title' => $m !== null ? (string) $m['title'] : (self::TITLES[$id] ?? $id), 'path' => self::pathOf($id, $m['path'] ?? null)],
            'post' => ['title' => $m !== null ? (string) $m['title'] : $id],
            'entry' => isset($server['drafts'][$id]['title']) ? ['title' => (string) $server['drafts'][$id]['title']] : [],
            default => [],
        };
    }

    /** A file the manifest names: unchanged, changed, or why it is not put back (§4.2). */
    private function judgeListed(array $item, string $file, array $byName, \Closure $read, array $server, array &$ids): array
    {
        $kind = is_string($item['kind'] ?? null) ? $item['kind'] : '';
        $sha = is_string($item['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $item['sha256']) === 1 ? $item['sha256'] : null;
        $out = ['file' => $file, 'kind' => $kind];
        if ($sha === null) {
            return $out + ['state' => 'unread', 'reason' => 'manifest-item'];
        }
        if ($kind === 'settings') {
            if (!in_array($file, self::SETTINGS, true)) {
                return $out + ['state' => 'unread', 'reason' => 'manifest-item'];
            }
            if (!isset($byName[$file])) {
                return $out + ['state' => 'missing'];
            }
            return $out + (hash('sha256', self::normalize($read($file), false, false)) === $sha ? ['state' => 'same'] : ['state' => 'kept', 'reason' => 'settings']);
        }
        $id = is_string($item['id'] ?? null) ? $item['id'] : '';
        $type = is_string($item['type'] ?? null) ? $item['type'] : '';
        // The file must be where its kind and id put it (§2.2); the manifest is not trusted.
        $where = match ($kind) {
            'page', 'other' => str_starts_with($file, 'pages/') && str_ends_with($file, '.wge') && $id !== Site::NOT_FOUND,
            'part' => str_starts_with($id, Site::PART_PREFIX) && $file === 'parts/' . substr($id, strlen(Site::PART_PREFIX)) . '.wge',
            'post' => $file === 'posts/' . $id . '.wge',
            'entry' => $type !== '' && str_starts_with($id, Data::PREFIX . $type . '-') && $file === 'data/' . $type . '/' . substr($id, strlen(Data::PREFIX . $type . '-')) . '.json',
            default => false,
        };
        // The page for addresses not found is listed with the parts (its id is part-404) but is a page to Api.
        if ($kind === 'part' && $id === Site::NOT_FOUND) {
            $where = $file === 'parts/404.wge';
        }
        if (preg_match(self::PAGE_ID, $id) !== 1 || !$where || isset($ids[$id])) {
            return $out + ['state' => 'unread', 'reason' => 'manifest-item'];
        }
        $ids[$id] = true;
        $out['id'] = $id;
        $draft = $server['drafts'][$id] ?? null;
        $now = $server['copy']['pages'][$id] ?? null;
        $serverKind = $now === null ? null : ($id === Site::NOT_FOUND ? 'part' : $now['kind']);
        // What the server has, by the server's own kind of it.
        if ($draft !== null && $serverKind !== null) {
            $out += self::label($id, $serverKind, $server);
        }
        if (!isset($byName[$file])) {
            return $out + ['state' => 'missing'];
        }
        if ($byName[$file]['usize'] > self::MAX_SOURCE) {
            return $out + ['state' => 'unread', 'reason' => 'too-large'];
        }
        $norm = [$draft['bom'] ?? false, $draft['cr'] ?? false];
        $text = self::normalize($read($file), ...$norm);
        if (!mb_check_encoding($text, 'UTF-8')) {
            return $out + ['state' => 'unread', 'reason' => 'encoding'];
        }
        $textSha = hash('sha256', $text);
        if ($textSha === $sha) {
            return $out + ['state' => 'same'] + $this->metaNote($item, $id, $kind, $server);
        }
        if (isset($server['deleted'][$id])) {
            return $out + ['state' => 'refused', 'reason' => 'deleted'];
        }
        if ($draft === null) {
            return $out + ['state' => 'refused', 'reason' => 'gone'];
        }
        if ($serverKind !== $kind || ($kind === 'entry' && ($now['type'] ?? null) !== $type)) {
            return $out + ['state' => 'refused', 'reason' => 'kind'];
        }
        // Put back already (the same zip a second time): nothing to do.
        if ($draft['sha'] === $textSha) {
            return $out + ['state' => 'same', 'reason' => 'already'] + $this->metaNote($item, $id, $kind, $server);
        }
        // A page's file is named by its address: one whose name is not the address of the page the
        // manifest ties it to is not written there (a manifest made to write one page's file over
        // another; review 2026-12-10). Taken out again after an address changed, it is named anew.
        if (($kind === 'page' || $kind === 'other') && ($fileAddress = substr($file, strlen('pages/'), -strlen('.wge')) . '.html') !== ($out['path'] ?? null)) {
            return $out + ['state' => 'refused', 'reason' => 'moved', 'fileAddress' => $fileAddress];
        }
        $problem = $this->problemOf($kind, $type, $text, $server['copy']['langs'], $id);
        if ($problem !== null) {
            return $out + ['state' => 'error', 'error' => $problem];
        }
        if (!hash_equals($sha, $draft['sha'])) {
            return $out + ['state' => 'conflict'];
        }
        return $out + ['state' => 'change', '_file' => $file, '_norm' => $norm, '_sha' => $textSha, '_revision' => $draft['revision'], '_refs' => $this->refsIn($id, $text)] + $this->metaNote($item, $id, $kind, $server);
    }

    /**
     * The titles and such the manifest says that the server does not (site-export.md §4.4): never put
     * back, said so. Only what the manifest gives as a string is looked at; but a title for search
     * results and noindex (wp-import.md §12.9), written only when set, are none when it leaves them out
     * (a zip made before them says the site's differ, when the site has them).
     */
    private function metaNote(array $item, string $id, string $kind, array $server): array
    {
        if (!in_array($kind, ['page', 'other', 'post'], true) || !isset($server['meta'][$id])) {
            return [];
        }
        $m = $server['meta'][$id];
        $differ = [];
        // A post's featured picture (blog.md §15) too: said, never put back, as the rest.
        foreach (['title', 'description', 'date', 'path', 'featured'] as $key) {
            if (is_string($item[$key] ?? null) && ($m[$key] ?? null) !== null && $item[$key] !== (string) $m[$key] && !($key === 'path' && (string) $m[$key] === '')) {
                $differ[] = $key;
            }
        }
        // A title for search results and "not shown in search engines" (wp-import.md §12.9): written only
        // when set, so one the manifest leaves out is none.
        if ((is_string($item['seoTitle'] ?? null) ? $item['seoTitle'] : '') !== (string) ($m['seo_title'] ?? '')) {
            $differ[] = 'seoTitle';
        }
        if (($item['noindex'] ?? false) !== ((int) ($m['noindex'] ?? 0) === 1)) {
            $differ[] = 'noindex';
        }
        return $differ === [] ? [] : ['meta' => $differ];
    }

    /**
     * What is wrong with a source of $kind (a page's, read by the parser; a thing's, by its type), or
     * null. Where the site takes parts of its own (nocode-plugins.md §2.4), a part people made $id is
     * held to a definition's rules, and any other page may not mark a slot: as Api refuses them.
     */
    private function problemOf(string $kind, string $type, string $text, ?array $langs, string $id = ''): ?array
    {
        if (strlen($text) > self::MAX_SOURCE) {
            return ['code' => 'too-large'];
        }
        if ($kind === 'entry') {
            $declared = $this->data?->type($type);
            if ($declared === null) {
                return ['code' => 'no-type', 'field' => $type];
            }
            return Data::checkEntry($declared, $text, array_slice($langs ?? [], 1));
        }
        try {
            $doc = $this->format->parse($text);
        } catch (SourceError $e) {
            return ['code' => $e->errorCode, 'line' => $e->sourceLine, 'column' => $e->sourceColumn, 'message' => (string) preg_replace('/^\S+ \(\d+:\d+\) /', '', $e->getMessage())];
        }
        if ($this->api->takesParts()) {
            $parts = new Parts($this->format);
            $problem = $kind === 'part' && Site::isUserPart($id) ? $parts->definitionProblem($doc) : $parts->pageProblem($doc);
            if ($problem !== null) {
                return $problem;
            }
        }
        // A layout held to the rules of its kind, any other source to having none of a layout's own
        // parts (source-format.md §14.2), as Api refuses them.
        return (new Templates($this->format))->templateProblem($doc, $kind === 'part' ? $this->api->layoutKind($id) : null);
    }

    /** A file the manifest does not name: what it makes, or why it makes nothing (§4.3). */
    private function judgeNew(string $file, array $entry, \Closure $read, array $server, array &$taken): array
    {
        $copy = $server['copy'];
        $out = ['file' => $file];
        if ($file === self::README || in_array($file, self::SETTINGS, true)) {
            return $out + ['kind' => 'settings', 'state' => 'kept', 'reason' => 'settings'];
        }
        $what = null;
        if (preg_match('#^pages/((?:[^/]+/){0,3}[^/]+)\.wge$#D', $file, $m) === 1) {
            $what = ['page', $m[1] . '.html'];
        } elseif (preg_match('#^posts/([^/]+)\.wge$#D', $file, $m) === 1) {
            $what = ['post', $m[1]];
        } elseif (preg_match('#^parts/([^/]+)\.wge$#D', $file, $m) === 1) {
            $what = ['part', Site::PART_PREFIX . $m[1]];
        } elseif (preg_match('#^data/([^/]+)/([^/]+)\.json$#D', $file, $m) === 1) {
            $what = ['entry', Data::PREFIX . $m[1] . '-' . $m[2], $m[1]];
        }
        if ($what === null) {
            return $out + ['state' => 'unread', 'reason' => 'unknown'];
        }
        $out['kind'] = $what[0];
        // Can the site have one, and is its name of the right form (before its content is read)?
        $why = match ($what[0]) {
            'page' => !$copy['site'] ? 'not-site' : (!Site::validPath($what[1]) ? 'path' : (in_array(explode('/', $what[1])[0], array_slice($copy['langs'] ?? [], 1), true) ? 'translation' : (isset($server['paths'][$what[1]]) ? 'path-taken' : null))),
            'post' => !$copy['blog'] ? 'not-blog' : (preg_match(self::PAGE_ID, $what[1]) !== 1 || $what[1] === 'top' || str_starts_with($what[1], Site::PART_PREFIX) || Data::reserved($what[1]) ? 'id' : (isset($taken[$what[1]]) ? 'exists' : null)),
            // A part people make too, where the site takes them (nocode-plugins.md §2.6).
            'part' => !in_array($what[1], $this->partsAllowed($copy), true) && !($copy['site'] && $this->api->takesParts() && Site::isUserPart($what[1])) ? 'part' : (isset($taken[$what[1]]) ? 'exists' : null),
            'entry' => $this->data === null || !$copy['site'] || $this->data->type($what[2]) === null ? 'no-type' : ($this->data->entryOf($what[1]) === null ? 'id' : (isset($taken[$what[1]]) ? 'exists' : null)),
        };
        if ($why !== null && !in_array($why, ['path-taken', 'exists'], true)) {
            return $out + ['state' => 'refused', 'reason' => $why];
        }
        if ($entry['usize'] > self::MAX_SOURCE) {
            return $out + ['state' => 'unread', 'reason' => 'too-large'];
        }
        $text = self::normalize($read($file), false, false);
        if (!mb_check_encoding($text, 'UTF-8')) {
            return $out + ['state' => 'unread', 'reason' => 'encoding'];
        }
        $textSha = hash('sha256', $text);
        if ($why !== null) {
            // Made by putting this zip back before (the same zip a second time): nothing to do.
            $there = (string) ($what[0] === 'page' ? $server['paths'][$what[1]] : $what[1]);
            return ($server['drafts'][$there]['sha'] ?? null) === $textSha ? $out + ['state' => 'same', 'reason' => 'already', 'id' => $there] + self::label($there, $what[0], $server) : $out + ['state' => 'refused', 'reason' => $why];
        }
        $problem = $this->problemOf($what[0], $what[2] ?? '', $text, $copy['langs'], $what[1]);
        if ($problem !== null) {
            return $out + ['state' => 'error', 'error' => $problem];
        }
        $made = ['state' => 'new', '_file' => $file, '_norm' => [false, false], '_sha' => $textSha];
        if ($what[0] === 'page') {
            $id = self::pageIdFor($what[1], $taken);
            $made += ['id' => $id, 'path' => $what[1], 'title' => $this->titleIn($text, basename($what[1], '.html'))];
        } elseif ($what[0] === 'post') {
            $made += ['id' => $what[1], 'title' => $this->titleIn($text, $what[1]), 'date' => (new \DateTimeImmutable('@' . intdiv(($this->now)(), 1000)))->setTimezone(new \DateTimeZone($this->timeZone))->format('Y-m-d')];
        } elseif ($what[0] === 'entry') {
            $made += ['id' => $what[1], 'title' => Data::titleOf($this->data->type($what[2]), $text)];
        } else {
            $made += ['id' => $what[1]];
        }
        $taken[$made['id']] = true;
        return $out + $made + ['_refs' => $this->refsIn($made['id'], $text)];
    }

    /** The parts a site may have: its header and footer, each other language's, and the page for addresses not found where there is one. */
    private function partsAllowed(array $copy): array
    {
        $parts = [Site::HEADER, Site::FOOTER];
        foreach (array_slice($copy['langs'] ?? [], 1) as $lang) {
            array_push($parts, Site::partIn(Site::HEADER, $lang), Site::partIn(Site::FOOTER, $lang));
        }
        if ($copy['site'] && Site::rootOf($this->siteUrl) !== null) {
            $parts[] = Site::NOT_FOUND;
        }
        // The layouts, where the site takes them (classic-theme-import.md §3.7): parts/post.wge and the others.
        if ($copy['site']) {
            foreach (Site::LAYOUT_KINDS as $kind) {
                foreach ([null, ...array_slice($copy['langs'] ?? [], 1)] as $lang) {
                    if ($this->api->layoutKind(Site::layoutId($kind, $lang)) !== null) {
                        $parts[] = Site::layoutId($kind, $lang);
                    }
                }
            }
        }
        return $copy['site'] || $copy['blog'] ? $parts : [];
    }

    /**
     * A picture or a PDF: there already; or new when something uses it ($used: what a file put back
     * or a page of the site links to, refsIn) and it is named by its content, as the editor's are
     * (Api::saveMedia). One nothing uses is not added (review 2026-12-10).
     */
    private function judgeMedia(string $file, array $entry, \Closure $read, array $used): array
    {
        $out = ['file' => $file, 'kind' => 'media'];
        preg_match(self::MEDIA_FILE, $file, $m);
        if (is_file($this->siteDir . '/' . $file)) {
            return $out + ['state' => 'same'];
        }
        if (!isset($used[$m[1] . '.' . $m[2]])) {
            return $out + ['state' => 'kept', 'reason' => 'unused'];
        }
        if ($entry['usize'] > Api::MAX_IMAGE) {
            return $out + ['state' => 'unread', 'reason' => 'too-large'];
        }
        $bytes = $read($file);
        $type = $m[2] === 'pdf' ? Api::documentType($bytes) : Api::imageType($bytes);
        if ($type !== $m[2] || substr(hash('sha256', $bytes), 0, 16) !== $m[1]) {
            return $out + ['state' => 'unread', 'reason' => 'media'];
        }
        return $out + ['state' => 'new', '_file' => $file, '_sha' => hash('sha256', $bytes)];
    }

    /**
     * The pictures and PDFs a source links to, as the parser reads it (second review 2026-12-10): in
     * a page's, part's or post's source, the attributes of type url or embed (an Image's src and
     * href, a Link's, Button's and NavLink's, an Embed's src) whose whole value is ../media/<name>;
     * in a thing's, its fields of type image. One a caption links (render.caption.href: a Quote's
     * cite) only when the caption's words are there (its source), as the page shows it as a link then
     * alone (third review 2026-12-11). A name in a text, a heading, a comment or any other attribute
     * links nothing; nor does a source that does not read (as Api would not take it). $id tells a
     * thing (data-<type>-<name>) from the rest.
     *
     * @return list<string>
     */
    private function refsIn(string $id, string $source): array
    {
        $names = [];
        $entry = $this->data?->entryOf($id);
        if ($entry !== null) {
            $type = $this->data->type($entry[0]);
            $doc = json_decode($source, true);
            $fields = is_array($doc) && is_array($doc['fields'] ?? null) ? $doc['fields'] : [];
            foreach ($type['fields'] ?? [] as $name => $field) {
                if (($field['type'] ?? null) === 'image' && is_string($fields[$name] ?? null) && preg_match(self::MEDIA_REF, $fields[$name], $m) === 1) {
                    $names[$m[1]] = true;
                }
            }
            return array_map('strval', array_keys($names));
        }
        try {
            $doc = $this->format->parse($source);
        } catch (SourceError) {
            return [];
        }
        $this->linksIn($doc, $names);
        return array_map('strval', array_keys($names));
    }

    /** @param array<string, true> $names the pictures and PDFs $node and those in it link to, added */
    private function linksIn(\WebGenEngine\Source\Node $node, array &$names): void
    {
        if ($this->linkAttrs === null) {
            // A caption's link (Renderer::renderFramed) is written only when the caption's own attribute
            // has words; without them the address is an attribute of the tag (<blockquote cite>), seen
            // by no one, and uses nothing.
            $this->linkAttrs = [];
            foreach ($this->format->schema()['components'] ?? [] as $component) {
                $caption = $component['render']['caption'] ?? null;
                foreach ($component['attributes'] ?? [] as $attribute) {
                    if (in_array($attribute['type'] ?? null, ['url', 'embed'], true)) {
                        $this->linkAttrs[$component['name']][$attribute['name']] = is_array($caption) && ($caption['href'] ?? null) === $attribute['name'] ? (string) $caption['attr'] : null;
                    }
                }
            }
        }
        foreach ($this->linkAttrs[$node->type] ?? [] as $attribute => $wordsIn) {
            if ($wordsIn !== null && (!is_string($node->props[$wordsIn] ?? null) || $node->props[$wordsIn] === '')) {
                continue;
            }
            if (is_string($node->props[$attribute] ?? null) && preg_match(self::MEDIA_REF, $node->props[$attribute], $m) === 1) {
                $names[$m[1]] = true;
            }
        }
        foreach ($node->children ?? [] as $child) {
            $this->linksIn($child, $names);
        }
    }

    /** A new page's id from its path, as the editor makes one (posts-core.mjs pageIdFor). */
    public static function pageIdFor(string $path, array $taken): string
    {
        $base = rtrim(substr(str_replace('/', '-', (string) preg_replace('/\.html$/D', '', $path)), 0, 56), '-');
        if ($base === 'index') {
            $base = 'top';
        }
        if (str_starts_with($base, Site::PART_PREFIX) || str_starts_with($base, Data::PREFIX)) {
            $base = substr('page-' . $base, 0, 56);
        }
        $id = $base;
        for ($n = 2; isset($taken[$id]); $n++) {
            $id = "{$base}-{$n}";
        }
        return $id;
    }

    /** A new page's title: its first heading's words, else $fallback. */
    private function titleIn(string $source, string $fallback): string
    {
        $doc = $this->format->parse($source);
        $heading = self::first($doc, 'Heading');
        $words = $heading === null ? '' : trim((string) preg_replace('/\s+/u', ' ', self::words($heading)));
        $words = (string) preg_replace('/[\x00-\x1f\x7f]/', '', $words);
        return $words === '' ? $fallback : mb_substr($words, 0, 120);
    }

    private static function first(\WebGenEngine\Source\Node $node, string $type): ?\WebGenEngine\Source\Node
    {
        foreach ($node->children ?? [] as $child) {
            if ($child->type === $type) {
                return $child;
            }
            $found = self::first($child, $type);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    private static function words(\WebGenEngine\Source\Node $node): string
    {
        if ($node->type === 'text') {
            return (string) $node->value;
        }
        return implode('', array_map(self::words(...), $node->children ?? []));
    }

    /**
     * A text file as it is compared and put back (site-export.md §4.5): without a BOM unless the
     * server's had one ($baseBom), and with LF where every line end is CRLF unless the server's had a
     * CR ($baseCr) (an editor that writes Windows' line ends, the file otherwise as it was).
     */
    private static function normalize(string $text, bool $baseBom, bool $baseCr): string
    {
        if (str_starts_with($text, self::BOM) && !$baseBom) {
            $text = substr($text, 3);
        }
        if (str_contains($text, "\r\n") && preg_match('/(?<!\r)\n|\r(?!\n)/', $text) !== 1 && !$baseCr) {
            $text = str_replace("\r\n", "\n", $text);
        }
        return $text;
    }

    /**
     * What the check says: each file without what is kept to write it (the keys starting "_"), its
     * name said safely (Zip::display: a name with a direction mark, say, as codes).
     */
    private static function said(array $plan): array
    {
        $items = [];
        foreach ($plan['items'] as $it) {
            $it = array_filter($it, static fn (string $k): bool => !str_starts_with($k, '_'), ARRAY_FILTER_USE_KEY);
            $it['file'] = Zip::display((string) $it['file']);
            $items[] = $it;
        }
        return ['plan' => $plan['hash'], 'of' => $plan['of'], 'exported' => $plan['exported'], 'items' => $items];
    }

    // ------------------------------------------------------------ putting it back (site-export.md §4.1)

    /**
     * Writes what $plan says, one file at a time through Api, as the editor saves: things, parts,
     * pages and posts, then the pictures and PDFs. Each file is opened from the zip again and must be
     * what the check judged. Each is done whole or not at all; one refused is said with why, and the
     * rest go on (all of it is drafts: nothing on the site changes but the pictures added). A picture
     * is added only when a file put back that uses it was written, or a page of the site uses it
     * (second review 2026-12-10: one only a refused file used would sit in the site's folder unseen).
     * $record is told of each file Api was asked to write, as soon as it answers.
     *
     * @param (\Closure(string, int): void)|null $record
     */
    private function apply(array $plan, array $headers, ?\Closure $record = null): array
    {
        $headers = ['x-wge-request' => '1', 'content-type' => 'application/json', 'host' => $headers['host'] ?? '', 'x-svc-actor' => $headers['x-svc-actor'] ?? ''];
        $call = function (string $path, array $body) use ($headers): array {
            return $this->api->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $headers);
        };
        $read = $plan['read'];
        $order = ['entry', 'part', 'page', 'other', 'post', 'media'];
        $todo = array_values(array_filter($plan['items'], static fn (array $it): bool => in_array($it['state'], ['change', 'new'], true)));
        usort($todo, static fn (array $a, array $b): int => [array_search($a['kind'], $order, true), $a['file']] <=> [array_search($b['kind'], $order, true), $b['file']]);
        $results = [];
        $written = [];
        foreach ($todo as $it) {
            $result = ['file' => Zip::display((string) $it['file']), 'kind' => $it['kind']] + array_intersect_key($it, ['id' => true, 'title' => true, 'path' => true]);
            if ($it['kind'] === 'media' && !$it['_server'] && array_filter($it['_by'], static fn (string $f): bool => isset($written[$f])) === []) {
                $results[] = $result + ['state' => 'failed', 'reason' => 'not-used'];
                continue;
            }
            $bytes = $read($it['_file']);
            $text = $it['kind'] === 'media' ? $bytes : self::normalize($bytes, ...$it['_norm']);
            $bytes = null;
            if (hash('sha256', $text) !== $it['_sha']) {
                $results[] = $result + ['state' => 'failed', 'reason' => 'changed'];
                continue;
            }
            if ($it['kind'] === 'media') {
                $api = '/api/media';
                [$status, $body] = $call($api, ['data' => base64_encode($text), 'kind' => str_ends_with($it['file'], '.pdf') ? 'document' : 'image']);
                $ok = $status === 200 && ($body['src'] ?? null) === '../' . $it['file'];
            } elseif ($it['state'] === 'change') {
                $api = '/api/pages/' . $it['id'] . '/draft';
                [$status, $body] = $call($api, ['source' => $text, 'baseRevision' => $it['_revision']]);
                $ok = $status === 200;
            } else {
                $load = ['initialSource' => $text] + match ($it['kind']) {
                    'page' => ['meta' => ['title' => $it['title'], 'path' => $it['path']]],
                    'post' => ['meta' => ['title' => $it['title'], 'date' => $it['date']]],
                    'entry' => ['create' => true],
                    default => [],
                };
                $api = '/api/pages/' . $it['id'] . '/load';
                [$status, $body] = $call($api, $load);
                // A part opens as it is when someone made it meanwhile: only one that is now what was sent was made here.
                $ok = $status === 200 && ($body['draft']['source'] ?? null) === $text && ($body['draft']['revision'] ?? null) === 0;
            }
            $text = null;
            // The way of Api and its status, for the record of changes: told now, before the next file.
            $result += ['api' => $api, 'status' => $ok ? 200 : ($status === 200 ? 409 : $status)];
            if ($record !== null) {
                $record($api, $result['status']);
            }
            if ($ok) {
                $written[$it['_file']] = true;
            }
            $results[] = $result + ($ok ? ['state' => 'done'] : ['state' => 'failed', 'reason' => is_string($body['reason'] ?? null) ? $body['reason'] : 'failed'] + (isset($body['code']) ? ['error' => array_intersect_key($body, ['code' => true, 'line' => true, 'column' => true, 'field' => true])] : []));
        }
        $done = count(array_filter($results, static fn (array $r): bool => $r['state'] === 'done'));
        return ['results' => $results, 'done' => $done, 'failed' => count($results) - $done];
    }
}
