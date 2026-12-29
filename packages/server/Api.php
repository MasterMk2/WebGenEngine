<?php
// The save API: JSON over HTTP in front of PageStore, plus writing the public page when
// a version goes live. Publishing writes static HTML and CSS, so the public site runs no
// PHP (R6). handle() takes the request as plain values and returns [status, body], so
// the tests call it without a web server. Spec: docs/design/server.md, and for the list of
// pages, titles, images and the blog's contents page docs/design/blog.md.

declare(strict_types=1);

namespace WebGenEngine\Server;

// Links that show a page's draft to someone not signed in (PreviewLinks, editor-ux.md §3.15).
require_once __DIR__ . '/PreviewLinks.php';
// Last year still written in the pages, for a new year's site (YearCheck, editor-ux.md §3.18).
require_once __DIR__ . '/YearCheck.php';
// The words of its answers, in the language of the request (Words, admin-english.md §30).
require_once __DIR__ . '/Words.php';

use PDO;
use WebGenEngine\Source\Displays;
use WebGenEngine\Source\Document;
use WebGenEngine\Source\EditError;
use WebGenEngine\Source\HtmlSanitizer;
use WebGenEngine\Source\Node;
use WebGenEngine\Source\PartError;
use WebGenEngine\Source\Parts;
use WebGenEngine\Source\RenderError;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceError;
use WebGenEngine\Source\SourceFormat;
use WebGenEngine\Source\TemplateError;
use WebGenEngine\Source\Templates;

final class Api
{
    private const PAGE_ID = '[a-z0-9][a-z0-9-]{0,63}';
    private const MAX_SOURCE = 2_000_000;
    private const MAX_TITLE = 120;
    /** A description for search results and sharing; longer ones are cut there anyway. */
    private const MAX_DESCRIPTION = 300;
    /** A blog post's featured picture (blog.md §15): the name of a picture uploaded to media/, never a PDF. */
    private const FEATURED = '/^[0-9a-f]{16}\.(?:jpg|png|gif|webp)$/D';
    /** An image's or a PDF's bytes at most; the editor makes photos smaller before it sends them.
     *  As base64 in JSON this is about 3.4 MB, so it passes a relay in front that allows 4 MB. */
    public const MAX_IMAGE = 2_500_000;
    /**
     * The most pixels a picture sent may say it has (media.md §10.2 の 7): 40 million, about 160 MB once
     * a browser that shows it opens it. What the editor sends is 4,000 px a side at most (16 million);
     * only a GIF goes as it is.
     */
    public const MAX_PIXELS = 40_000_000;

    /** A site's map for search engines, at the site's root (site.md §4.1). */
    private const SITEMAP = 'sitemap.xml';
    private const TITLES = ['top' => 'トップページ', Site::NOT_FOUND => 'ページが見つかりません'];
    /** What a layout is called where pages are listed (a part's users, the layouts): by its kind, and another language's by it (words/<language>/api.json). */
    private const LAYOUT_WORDS = ['post' => 'api.layout.post', 'posts' => 'api.layout.posts', 'page' => 'api.layout.page', 'front' => 'api.layout.front'];
    private const LANG_WORDS = ['ja' => 'api.lang.ja', 'en' => 'api.lang.en'];
    /** Rewrites a blog's parts' pictures for its contents page (relink), made when first needed. */
    private ?Site $blogLinks = null;
    /** The blog in the site's main language (blogOut), made when first needed. */
    private ?Blog $blogInLang = null;
    /** Expands the site's own parts in its pages (source-format.md §13), made when first needed. */
    private ?Parts $partsApi = null;
    /** What reads and checks the layouts (templates()), and the tags of the parts that belong in them only. */
    private ?Templates $templatesApi = null;
    /** @var list<string>|null */
    private ?array $layoutOnly = null;
    /** Whether page_layout is there (a page set to be written without a layout), read once. */
    private ?bool $layoutTable = null;
    /** Whether post_titles is there (a post's title moved to the posts' layout), read once with it. */
    private ?bool $titlesTable = null;
    /** Whether part_meta is there (made with the first part, nocode-plugins.md §2.6); null until asked. */
    private ?bool $partMetaThere = null;
    /** Whether part_problems is there (made with the first page a part does not go into as written, §2.5); asked until it is. */
    private bool $partProblemsThere = false;
    /** For the tests only: how many part definitions publishedParts read and parsed in this process (a count, nothing else). */
    public static int $partsParsed = 0;
    /** A part's name to show and each slot's: one line of 40 characters at most, as plugin.json's (§4.2). */
    private const MAX_PART_LABEL = 40;
    private const MAX_PART_SLOTS = 50;
    /** The slots' names a part keeps as published once (noteUsedSlots): 4 parts' worth of MAX_PART_SLOTS. */
    private const MAX_USED_SLOTS = 200;
    /** The parts of the plugins that are on, by name (nocode-plugins.md §4.5), read once a request; null until needed. */
    private ?array $pluginPartsNow = null;
    /** The displays of the plugins that are on, by name (display-templates.md §3), read once a request; null until needed. */
    private ?array $pluginDisplaysNow = null;
    /**
     * Each display a list names, by its name and the list's type, as checked once (usableDisplay): its
     * definition read and the fields it takes, or null when it cannot be used. Forgotten with the above.
     *
     * @var array<string, ?array{def: Document, fields: array<string, string>, declaration: array<string, array<string, mixed>>}>
     */
    private array $displaysUsable = [];
    private ?Displays $displaysApi = null;
    /** @var array<string, list<string>>|null the attributes of type url, by component (relativeIn) */
    private ?array $urlAttrs = null;
    /** The plugins' scripts that are on, read once (plugins.md §8); null until needed. */
    private ?array $scriptFiles = null;
    /** Whether they were copied into the site in this request. */
    private bool $scriptsCopied = false;
    /** The pages (or what else) this request could not write again, each left as it was (rebuildUnit). @var list<string> */
    private array $notWritten = [];
    /** The files this request could not write whole (writeAtomically), each left as it was: their paths in the site's folder. @var list<string> */
    private array $notSaved = [];
    /** Where they are written in the site: never a page's path, which starts with a letter or digit. */
    private const SCRIPTS_DIR = '_wge/plugins/';
    /**
     * Whether the files that set Google Analytics and Google Tag Manager up were written in this
     * request, by their path (none: not yet tried).
     *
     * @var array<string, bool>
     */
    private array $googleWritten = [];
    /** The blog's categories and tags (taxonomy.md), made when first needed. */
    private ?Taxonomy $taxonomy = null;
    /** What they are and which posts have them, read once until they change (termsNow). */
    private ?array $termsNow = null;
    /** The published posts and the terms with any, as the layouts' boxes see them (blogNow), forgotten with termsNow. */
    private ?array $blogNow = null;
    /** The old addresses' 301 lines as the last syncRedirects() left them (redirectLines), null before. */
    private ?array $redirectLinesNow = null;
    /**
     * Asked before a ping publishes the pages whose time has come (catchUp): what lets it go on once it
     * is done, or null to leave them to the next ping or cron (a server on its own's entry, edition-
     * rename.md §9.7: the editions' lock held, and the site still where it was opened). Null: as before.
     *
     * @var (\Closure(): (\Closure(): void)|null)|null
     */
    private ?\Closure $catchUpGuard = null;

    /** The guard catchUp asks first (see $catchUpGuard); null: none, as before. */
    public function guardCatchUp(?\Closure $guard): void
    {
        $this->catchUpGuard = $guard;
    }

    public function __construct(
        private readonly PDO $db,
        private readonly string $siteDir,
        private readonly SourceFormat $format,
        private readonly Renderer $renderer,
        private readonly ?\Closure $now = null,
        /** @var list<string>|null Host headers to accept, such as "127.0.0.1:8766"; null accepts any */
        private readonly ?array $hosts = null,
        /** Where the published site is seen, when it is not under ../site/ (Front.php, server.md §6) */
        private readonly ?string $siteUrl = null,
        /** With a blog, "top" is its contents page, made from the published posts (blog.md) */
        private readonly ?Blog $blog = null,
        /** With a site, each page is written where its path says, and only files WGE wrote are touched (site.md) */
        private readonly ?Site $site = null,
        /** The site's data types (data.md): things kept one by one and listed in the pages; a site's only.
         *  With plugins, these are what Plugins::resolve gives, made again when one is turned on or off. */
        private ?Data $data = null,
        /** The plugins the operator put in WGE_DATA/plugins/ (plugins.md); a site's only */
        private readonly ?Plugins $plugins = null,
        /**
         * Where a page's contact form sends, given the page's id and the form's attributes (forms.md
         * §3); null where none can be sent (a front): the forms then say so (rendering.md §7.15)
         *
         * @var (\Closure(string, array<string, string>): ?string)|null
         */
        private readonly ?\Closure $formAction = null,
        /** Pages published at a set time (operations.md §2); null: no such ways, as before */
        private readonly ?Schedules $schedules = null,
        /** Cron's record, for its state (operations.md §1); null: none */
        private readonly ?Cron $cron = null,
        /** The site's backups, listed, taken and put back by admins (operations.md §3); null: none */
        private readonly ?Backups $backups = null,
        /** The site's design, drafted and published by admins (design.md); null: no such ways, as before */
        private readonly ?Design $design = null,
        /**
         * No contact form is written here (behind a front, which makes no way in for what a form
         * sends, forms.md §8): a draft, a new page or a publish whose source has one is refused (422
         * "form-closed"). Pages published with one before are written again as before, as forms that
         * cannot send (rendering.md §7.15).
         */
        private readonly bool $noForms = false,
        /**
         * The edition this serves (editions.md §6): id, label and state, said by ping; null where the
         * server keeps no editions, as before.
         *
         * @var array{id: string, label: string, state: string}|null
         */
        private readonly ?array $edition = null,
        /**
         * An edition being prepared (editions.md §5): every page says noindex, and no sitemap.xml nor
         * feed is written (a sitemap written before is taken away). False: as before.
         */
        private readonly bool $noindex = false,
        /**
         * A past edition (editions.md §9): written in a folder of the site without its blog, whose
         * posts went with the live site (§9.1); it is only read. False: as before.
         */
        private readonly bool $past = false,
        /**
         * First folders the site's pages may not use: the past editions' places in the site
         * (editions.md §5). None: as before.
         *
         * @var list<string>
         */
        private readonly array $reserved = [],
        /**
         * The pages a switch put at the site's root for those moved to a past edition's folder
         * (editions.md §9.2): given only to the Api that writes at the root (the live edition), which
         * may write over one that is as it was put, its row then gone. Null: as before.
         */
        private readonly ?MovedPages $moved = null,
        /**
         * Search Console's token (docs/design/analytics.md), for the site's top page: its head says
         * it (google-site-verification). Null: none, as before.
         */
        private readonly ?string $verification = null,
        /**
         * Google Analytics' measurement ID (analytics.md): each page loads Google's tag and the site's
         * file that sets it up (Site::ANALYTICS_FILE). The entry gives it only where the site's own
         * scripts may run (standalone.md §8.3). Null: none, as before.
         */
        private readonly ?string $analytics = null,
        /**
         * Google Tag Manager's container ID (docs/design/tag-manager.md): each page loads the site's file
         * that sets its queue up (Site::TAG_MANAGER_FILE), then the container, as Google Analytics is
         * loaded and where it would be (never with it: Editions::checkSettings). Null: none, as before.
         */
        private readonly ?string $tagManager = null,
        /**
         * The uploaded files listed to be chosen again, and taken away when unused (media.md): GET
         * /api/media and POST /api/media/<file>/delete, and the uploads' own names noted. Null: no
         * such ways (GET /api/media is 405), and an upload's name is not read, as before.
         */
        private readonly ?Media $media = null,
        /**
         * Old addresses sent on to where their pages are now (redirects.md): from a WordPress import and
         * from a published page's path that changed; the pages put at them written with the site's
         * pages, and GET /api/redirects and POST /api/redirects/delete. Null: none, as before.
         */
        private readonly ?Redirects $redirects = null,
        /**
         * The published pages written again a step at a time (Rewrites, site.md §3.2): the pages a post's
         * change asks for that a request does not write in its time are left to cron
         * (classic-theme-import.md §8.3 の 6). Null: all written at once, as before.
         */
        private readonly ?Rewrites $rewrites = null,
        /**
         * What waits for the answer to be out (the entry's, mail.md §22.3): the day's backup taken on
         * opening the editor while cron has stopped goes there, so that a long copy never turns the
         * ping into the server's error (operations.md §3.2). Null: done before the answer, as before.
         */
        private readonly ?Outbox $outbox = null,
        /**
         * Raw HTML of admins (rendering.md §7.23): the operator allowed it, where the site is apart from
         * the editor's origin (the entry says so). With a site of pages only; false: every Html is
         * sanitized, as before.
         */
        private readonly bool $rawHtml = false,
        /**
         * Links that show a page's draft to someone not signed in (PreviewLinks, editor-ux.md §3.15):
         * GET and POST /api/pages/<id>/preview-links, and preview() for the server in front to answer
         * {base}/preview/<token>/… with. Given only by Standalone's entry, at the root: a front has no
         * way in for them (it would have to relay them), nor an edition. False: none, as before.
         */
        private readonly bool $previewLinks = false,
        /**
         * The live edition at the site's root of a server on its own (standalone-editions.md §2.4):
         * it writes the site's .htaccess, so its old addresses go on there while past editions are
         * kept in folders beside it ($reserved, whose addresses it never sends on). False: as before
         * (behind a front, where the server keeps editions, none goes out).
         */
        private readonly bool $atRoot = false,
        /**
         * The site is an edition seen at an address of its own (editions.md §14.11, standalone-
         * editions.md §0.6, §0.7): its 301 lines, from that host's "/", go to its own folder's
         * .htaccess (the entry and Standalone write them there, never in the site's top's), which only
         * Apache reads; so the pages put at the old addresses that are neither a folder nor a page's
         * file are put as a folder's too (Redirects::stubOf's $asFolder), for a web server that reads
         * no .htaccess. False: as before.
         */
        private readonly bool $siteAway = false,
    ) {
        // A translation's language, its original and the original's version it was last published
        // from (i18n.md §2). Made only for a site with languages, so other databases stay as they were.
        if ($this->langs() !== null) {
            $this->db->exec('CREATE TABLE IF NOT EXISTS page_lang (
                id TEXT PRIMARY KEY REFERENCES pages(id),
                lang TEXT NOT NULL,
                "of" TEXT NOT NULL REFERENCES pages(id),
                based_on INTEGER
            )');
        }
    }

    // ------------------------------------------------------------ pages in two languages (i18n.md)

    /** The site's languages, the main one first; null for a site in one language (and for a blog). */
    private function langs(): ?array
    {
        return $this->site?->langs();
    }

    /**
     * The language of the blog's pages: the site's main one (i18n.md §1), else Japanese as before. The
     * blog is not translated (i18n.md, out of its range); its pages and own words follow the site
     * (rendering.md §7.22).
     */
    private function blogLang(): string
    {
        return $this->langs()[0] ?? 'ja';
    }

    /** The blog that writes its pages, in blogLang(). */
    private function blogOut(): Blog
    {
        return $this->blogInLang ??= $this->blog->withLang($this->blogLang());
    }

    /**
     * A site's or a blog's header or footer, and with languages each language's own (i18n.md §5); and
     * a part the site's people made (nocode-plugins.md §2.6), where the site takes them.
     */
    private function isPart(string $pageId): bool
    {
        return Site::isPart($pageId) || ($this->langs() !== null && $this->site->isLangPart($pageId)) || $this->isUserPart($pageId) || $this->layoutKind($pageId) !== null;
    }

    /** @return array{lang: string, of: string, based_on: int|null}|null a translation's row; null for a page in the main language */
    private function translationOf(string $pageId): ?array
    {
        $q = $this->db->prepare('SELECT lang, "of", based_on FROM page_lang WHERE id = ?');
        $q->execute([$pageId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['lang' => (string) $row['lang'], 'of' => (string) $row['of'], 'based_on' => $row['based_on'] === null ? null : (int) $row['based_on']];
    }

    /** A site's page's language: its translation's, else the main one. */
    private function langOf(string $pageId): string
    {
        return $this->translationOf($pageId)['lang'] ?? $this->langs()[0];
    }

    /** What the list and the meta say of a site's page's language (i18n.md §2.1); nothing without languages. */
    private function langFields(string $pageId): array
    {
        if ($this->langs() === null) {
            return [];
        }
        $t = $this->translationOf($pageId);
        return $t === null ? ['lang' => $this->langs()[0]] : ['lang' => $t['lang'], 'of' => $t['of'], 'stale' => $this->isStale($pageId, $t)];
    }

    // Whether a translation on the site is behind its original: the original published a newer version
    // after the translation was published (or was published only after it, based_on null). A
    // translation that is not published, or whose original is not, is behind nothing (i18n.md §2).
    private function isStale(string $pageId, array $t): bool
    {
        $q = $this->db->prepare('SELECT published FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        $own = $q->fetchColumn();
        $q->execute([$t['of']]);
        $original = $q->fetchColumn();
        if ($own === null || $own === false || $original === null || $original === false) {
            return false;
        }
        return $t['based_on'] === null || (int) $original > $t['based_on'];
    }

    /** Whether load's meta names a translation's language or original, on a site with languages. */
    private function wantsTranslation(mixed $meta): bool
    {
        return $this->langs() !== null && is_array($meta) && (array_key_exists('lang', $meta) || array_key_exists('of', $meta));
    }

    // A page a translation may be of: a site's page in the main language that is there and not deleted.
    private function translatable(mixed $pageId): bool
    {
        if (!is_string($pageId) || preg_match('#^' . self::PAGE_ID . '$#D', $pageId) !== 1 || $this->isPart($pageId) || $this->isEntryId($pageId)
            || $this->isNotFoundId($pageId) || $this->isPost($pageId) || $this->isDeleted($pageId) || $this->translationOf($pageId) !== null) {
            return false;
        }
        $q = $this->db->prepare('SELECT 1 FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        return $q->fetchColumn() !== false;
    }

    /**
     * A new translation (i18n.md §2): its language is one of the site's others, its original a page
     * in the main language, it has a path, and its original has no translation in that language yet
     * (deleted ones count: they may be restored). The checks and the writes share one write lock,
     * so two people making the same translation at once make one.
     */
    private function loadTranslation(PageStore $store, string $pageId, string $source, array $meta): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $refused = $this->refuseTranslation($pageId, $meta);
            if ($refused !== null) {
                $this->db->exec('ROLLBACK');
                return $refused;
            }
            $state = $store->load($source);
            $this->setMeta($pageId, $meta['title'], $meta['date'] ?? '', $meta['description'] ?? '', $meta['path']);
            $this->db->prepare('INSERT INTO page_lang (id, lang, "of", based_on) VALUES (?, ?, ?, NULL)')->execute([$pageId, $meta['lang'], $meta['of']]);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return self::reply(200, ['ok' => true] + $state + ['meta' => $this->metaOf($pageId)]);
    }

    private function refuseTranslation(string $pageId, array $meta): ?array
    {
        // An id that has its title already is another page, as for any new page.
        if ($this->metaOf($pageId) !== null) {
            return self::reply(409, ['ok' => false, 'reason' => 'exists']);
        }
        // The site's first page and a page others are translations of stay in the main language.
        $q = $this->db->prepare('SELECT 1 FROM page_lang WHERE "of" = ?');
        $q->execute([$pageId]);
        $lang = $meta['lang'] ?? null;
        if (!is_string($lang) || !in_array($lang, array_slice($this->langs(), 1), true) || $pageId === 'top' || $q->fetchColumn() !== false) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid', 'field' => 'lang']);
        }
        if (($meta['of'] ?? null) === $pageId || !$this->translatable($meta['of'] ?? null)) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid', 'field' => 'of']);
        }
        if (!array_key_exists('path', $meta)) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid-path']);
        }
        $q = $this->db->prepare('SELECT 1 FROM page_lang WHERE "of" = ? AND lang = ?');
        $q->execute([$meta['of'], $lang]);
        if ($q->fetchColumn() !== false) {
            return self::reply(409, ['ok' => false, 'reason' => 'exists']);
        }
        return $this->checkPathFree($pageId, $meta['path']);
    }

    /**
     * The pages of $pageId's pair that are on the site, by language in the site's order, each at the
     * path it is written at: $path for $pageId itself, which is being written there.
     *
     * @return array<string, string>
     */
    private function livePair(string $pageId, string $path): array
    {
        $ids = [];
        foreach ($this->pairOf($pageId) as $lang => $id) {
            $at = $id === $pageId ? $path : $this->livePath($id);
            if ($at !== null) {
                $ids[$lang] = $at;
            }
        }
        return $ids;
    }

    /** @return array<string, string> the original and its translations (deleted ones left out), by language in the site's order */
    private function pairOf(string $pageId): array
    {
        $original = $this->translationOf($pageId)['of'] ?? $pageId;
        $ids = [$this->langs()[0] => $original];
        $q = $this->db->prepare('SELECT id, lang FROM page_lang WHERE "of" = ? AND id NOT IN (SELECT id FROM deleted_pages)');
        $q->execute([$original]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ids[(string) $r['lang']] ??= (string) $r['id'];
        }
        $pair = [];
        foreach ($this->langs() as $lang) {
            if (isset($ids[$lang])) {
                $pair[$lang] = $ids[$lang];
            }
        }
        return $pair;
    }

    // The head's links to the same page in the other languages (i18n.md §3): only with the site's URL
    // and another language on the site; the main language's page is also the one for any other.
    private function alternates(array $live): array
    {
        if (count($live) < 2 || $this->siteUrl === null || preg_match('#^https?://[^\s"<>]+$#D', $this->siteUrl) !== 1) {
            return [];
        }
        $base = rtrim($this->siteUrl, '/') . '/';
        $list = [];
        foreach ($live as $lang => $path) {
            $list[] = ['lang' => $lang, 'href' => $base . Site::addressOf($path)];
        }
        if (isset($live[$this->langs()[0]])) {
            $list[] = ['lang' => 'x-default', 'href' => $base . Site::addressOf($live[$this->langs()[0]])];
        }
        return ['alternates' => $list];
    }

    // What the language switch of a page in $lang, $depth folders down, holds (i18n.md §4): the pair's
    // other languages on the site as links relative to the page, its own named only, or not at all
    // when the switch says current="hidden". Nothing (an empty switch) when no other language is on
    // the site.
    private function langSwitch(array $live, string $lang, int $depth, string $indent, array $props = []): ?string
    {
        if (count($live) < 2) {
            return null;
        }
        $up = str_repeat('../', $depth);
        $out = '';
        foreach ($live as $l => $path) {
            if ($l === $lang && ($props['current'] ?? null) === 'hidden') {
                continue;
            }
            $name = Site::LANG_NAMES[$l];
            $out .= $indent . '  ' . ($l === $lang
                ? '<span class="wge-lang-current" lang="' . $l . '">' . $name . '</span>'
                : '<a class="wge-lang-link" href="' . str_replace(['&', '<', '>', '"'], ['&amp;', '&lt;', '&gt;', '&quot;'], Site::relative('/' . Site::addressOf($path), $up)) . '" hreflang="' . $l . '" lang="' . $l . '">' . $name . '</a>') . "\n";
        }
        return $out;
    }

    // After a page of a pair is published, moved or taken back: the pair's other pages on the site
    // again, as their links to it (the head's and the language switch's) changed.
    private function rewritePartners(string $pageId): void
    {
        if ($this->langs() === null || $this->isPart($pageId) || $this->isPost($pageId) || $this->isEntryId($pageId)) {
            return;
        }
        // With data types, a page of a pair is also where the lists in the other languages link
        // their things to (i18n.md §6): every page again, as after a thing is published.
        if ($this->hasData() && count($this->pairOf($pageId)) > 1) {
            $this->rewriteAll();
            return;
        }
        foreach ($this->pairOf($pageId) as $id) {
            if ($id === $pageId || $this->livePath($id) === null) {
                continue;
            }
            try {
                $source = (new PageStore($this->db, $id, $this->now))->publishedSource();
            } catch (PageNotLoaded) {
                continue;
            }
            if ($source !== null) {
                $this->writeSitePage($id, $source, false);
            }
        }
    }

    // The header or footer for a page in $lang: the language's own when it is published, else the
    // main language's (i18n.md §5); with the language it is written in (null without languages), which
    // the page's element says when it is not the page's (rendering.md §7.22).
    /** @return array{0: ?Document, 1: ?string} */
    private function partFor(string $part, ?string $lang, int|string $depth): array
    {
        if ($lang !== null && $lang !== $this->langs()[0]) {
            $own = $this->partOf(Site::partIn($part, $lang), $depth);
            if ($own !== null) {
                return [$own, $lang];
            }
        }
        return [$this->partOf($part, $depth), $lang === null ? null : $this->langs()[0]];
    }

    // ------------------------------------------------------------ the site's own parts (nocode-plugins.md §2.6)

    /**
     * Whether the site keeps parts its people make (共通パーツ): a site's, not behind a front, where a
     * source with <Part> stays refused (nocode-plugins.md §8 の 14). Elsewhere (a blog alone, the
     * first way) it is refused too (part-closed).
     */
    public function takesParts(): bool
    {
        return $this->site !== null && !$this->noForms;
    }

    private function isUserPart(string $pageId): bool
    {
        return $this->takesParts() && Site::isUserPart($pageId);
    }

    // ------------------------------------------------------------ raw HTML of admins (rendering.md §7.23)

    /** Why an Html's content is not trusted, by rawProblem()'s code, in the admin's words (words/<language>/api.json). */
    private const RAW_PROBLEMS = [
        'tag' => 'api.raw.tag',
        'comment' => 'api.raw.comment',
        'raw-text' => 'api.raw.raw-text',
        'script-comment' => 'api.raw.script-comment',
        'plaintext' => 'api.raw.plaintext',
        'foreign' => 'api.raw.foreign',
        'select' => 'api.raw.select',
        'template' => 'api.raw.template',
        'noscript' => 'api.raw.noscript',
    ];

    /** raw_html made in this request (rawHtmlTable), once. */
    private bool $rawTableMade = false;

    /** Whether raw_html is there, looked at once (rawKept, while raw HTML is off): null before. */
    private ?bool $rawTableThere = null;

    /** Raw HTML is on: the operator allowed it (rawHtml), and there is a site of pages. */
    private function rawHtmlOn(): bool
    {
        return $this->rawHtml && $this->site !== null;
    }

    /** Whether a page's Html may go out as written: a page or a post of the site, never a part, a layout, a header or footer. */
    private function rawHtmlFor(string $pageId): bool
    {
        return $this->rawHtmlOn() && !$this->isPart($pageId);
    }

    private function rawHtmlTable(): void
    {
        if ($this->rawTableMade) {
            return;
        }
        $this->rawTableMade = true;
        $this->db->exec('CREATE TABLE IF NOT EXISTS raw_html (
            page TEXT NOT NULL,
            hash TEXT NOT NULL,
            content TEXT NOT NULL,
            actor TEXT NOT NULL,
            at INTEGER NOT NULL,
            PRIMARY KEY (page, hash)
        )');
    }

    /**
     * The contents an admin trusted for $pageId (oldest first) that go out as written now: none while the
     * operator has raw HTML off, or for a part. The trusts are let go as the page changes either way.
     *
     * @return list<string>
     */
    private function rawTrusted(string $pageId): array
    {
        $kept = $this->rawKept($pageId);
        return $this->rawHtmlFor($pageId) ? $kept : [];
    }

    /**
     * The trusts kept for $pageId (oldest first): each a row whose content is its hash's, and in the page's
     * draft or its published version; the others taken away. Whether the operator has raw HTML on or not
     * (the review of #277, low 1): a content an admin changed and published while it was off must not come
     * back as written when it is on again. Nothing is made where the table never was.
     *
     * @return list<string>
     */
    private function rawKept(string $pageId): array
    {
        if (!$this->rawTableMade) {
            if (!$this->rawHtmlFor($pageId)) {
                $this->rawTableThere ??= $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'raw_html'")->fetchColumn() !== false;
                if (!$this->rawTableThere) {
                    return [];
                }
            }
            $this->rawHtmlTable();
        }
        $q = $this->db->prepare('SELECT hash, content FROM raw_html WHERE page = ? ORDER BY at, hash');
        $q->execute([$pageId]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        // A trust lasts while its content is in the page's draft or its published version: one an admin
        // changed or took out, once that is saved and published, is let go, and never comes back by a
        // writer putting the old content back (the advisor's review of D13).
        $q = $this->db->prepare('SELECT draft_source FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        $draft = (string) $q->fetchColumn();
        // Closed before the DELETE below: an open read makes it fail at once on another's write lock (operations.md §8.2).
        $q->closeCursor();
        $sources = [$draft, (string) (new PageStore($this->db, $pageId, $this->now))->publishedSource()];
        $present = [];
        foreach ($sources as $source) {
            try {
                $present = array_merge($present, $source === '' ? [] : self::rawContents($this->format->parse($source)));
            } catch (SourceError) {
                // A source not read keeps what it had (taken out only when it is read and has it not).
                return array_values(array_map(static fn (array $r): string => (string) $r['content'], $rows));
            }
        }
        $out = [];
        $gone = [];
        foreach ($rows as $row) {
            $content = is_string($row['content']) ? $row['content'] : '';
            if (!hash_equals((string) $row['hash'], hash('sha256', $content)) || !in_array($content, $present, true)) {
                $gone[] = (string) $row['hash'];
                continue;
            }
            $out[] = $content;
        }
        foreach ($gone as $hash) {
            $this->db->prepare('DELETE FROM raw_html WHERE page = ? AND hash = ?')->execute([$pageId, $hash]);
        }
        return $out;
    }

    /**
     * What renderPage takes as trustRaw for a page (rendering.md §7.23.4): its trusted contents found in
     * its own Html ($own, read before its layout and parts were put in), each only while no part or
     * layout put in ($doc, the whole) has the same content: the parts' Html are never written as they are
     * (§7.20), so neither is a page's own of the same content then.
     *
     * @param list<string> $own
     * @return list<string>
     */
    private function rawFor(string $pageId, array $own, Node $doc): array
    {
        $trusted = $this->rawTrusted($pageId);
        if ($trusted === []) {
            return [];
        }
        $all = array_count_values(self::rawContents($doc));
        $mine = array_count_values($own);
        return array_values(array_filter($trusted, static fn (string $c): bool => isset($mine[$c]) && ($all[$c] ?? 0) === $mine[$c]));
    }

    /** How many Html of a page's version go out as written: their contents trusted, and closed. */
    private function rawCountIn(string $pageId, int $versionId): int
    {
        $trusted = $this->rawTrusted($pageId);
        if ($trusted === []) {
            return 0;
        }
        $source = (new PageStore($this->db, $pageId, $this->now))->getVersion($versionId);
        try {
            $contents = $source === null ? [] : self::rawContents($this->format->parse($source));
        } catch (SourceError) {
            return 0;
        }
        return count(array_filter($contents, static fn (string $c): bool => in_array($c, $trusted, true) && HtmlSanitizer::rawProblem($c) === null));
    }

    /** The contents of the Html blocks of $node and below. @return list<string> */
    private static function rawContents(Node $node): array
    {
        $out = $node->raw !== null && $node->type !== 'comment' ? [$node->raw] : [];
        foreach ($node->children ?? [] as $child) {
            array_push($out, ...self::rawContents($child));
        }
        return $out;
    }

    /**
     * POST /api/pages/{id}/raw-html {content, trust}: an admin (Standalone's ROUTES) trusts an Html's
     * content of the page to go out as written, or takes that back. Trusted: one in the draft as an Html's
     * content, and that ends closed (HtmlSanitizer::rawProblem). Taken back: the published page is written
     * again at once, so that it is not on the site until the next publish.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function rawHtmlChange(PageStore $store, string $pageId, array $input, array $headers): array
    {
        $content = $input['content'] ?? null;
        $trust = $input['trust'] ?? null;
        if (!is_string($content) || $content === '' || strlen($content) > self::MAX_SOURCE || !is_bool($trust)) {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        $this->rawHtmlTable();
        $hash = hash('sha256', $content);
        if (!$trust) {
            $q = $this->db->prepare('DELETE FROM raw_html WHERE page = ? AND hash = ?');
            $q->execute([$pageId, $hash]);
            $rewritten = false;
            if ($q->rowCount() > 0 && ($published = $store->publishedSource()) !== null) {
                $this->writeSite($pageId, $published);
                $rewritten = true;
            }
            return self::reply(200, ['ok' => true, 'trusted' => $this->rawTrusted($pageId), 'rewritten' => $rewritten]);
        }
        $q = $this->db->prepare('SELECT draft_source FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        $draft = $q->fetchColumn();
        // Closed before the trust is written (operations.md §8.2).
        $q->closeCursor();
        try {
            $inDraft = is_string($draft) && in_array($content, self::rawContents($this->format->parse($draft)), true);
        } catch (SourceError) {
            $inDraft = false;
        }
        if (!$inDraft) {
            return self::reply(409, ['ok' => false, 'reason' => 'raw-html-not-in-draft', 'message' => Words::say('api.raw.not-in-draft')]);
        }
        if (($problem = HtmlSanitizer::rawProblem($content)) !== null) {
            return self::reply(422, ['ok' => false, 'reason' => 'raw-html-open', 'problem' => $problem, 'message' => isset(self::RAW_PROBLEMS[$problem]) ? Words::say(self::RAW_PROBLEMS[$problem]) : $problem]);
        }
        $this->db->prepare('INSERT OR REPLACE INTO raw_html (page, hash, content, actor, at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$pageId, $hash, $content, self::actorOf($headers), $this->now !== null ? ($this->now)() : (int) floor(microtime(true) * 1000)]);
        // The published version has it too: written again now, so that what the site shows follows the
        // trust at once, as it does when one is taken back (not at whatever writing comes next).
        $rewritten = false;
        $published = $store->publishedSource();
        try {
            if ($published !== null && in_array($content, self::rawContents($this->format->parse($published)), true)) {
                $this->writeSite($pageId, $published);
                $rewritten = true;
            }
        } catch (SourceError) {
            // Not read: left as it is, as any writing of it would.
        }
        return self::reply(200, ['ok' => true, 'trusted' => $this->rawTrusted($pageId), 'rewritten' => $rewritten]);
    }

    private function parts(): Parts
    {
        return $this->partsApi ??= new Parts($this->format);
    }

    private function hasPartMeta(): bool
    {
        return $this->partMetaThere ??= $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'part_meta'")->fetchColumn() !== false;
    }

    /**
     * A part's name to show and its slots' (nocode-plugins.md §2.6): {label, slots: [{name, label}]}.
     * Without its row, its name and none.
     *
     * @return array{label: string, slots: list<array{name: string, label: string}>}
     */
    private function partMetaOf(string $pageId): array
    {
        $row = false;
        if ($this->hasPartMeta()) {
            $q = $this->db->prepare('SELECT label, slots FROM part_meta WHERE id = ?');
            $q->execute([$pageId]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
        }
        $slots = $row === false ? [] : json_decode((string) $row['slots'], true);
        return ['label' => $row === false ? Site::partName($pageId) : (string) $row['label'], 'slots' => is_array($slots) ? $slots : []];
    }

    /**
     * A label of one line, 1–40 characters, holding to a plugin's words (Plugins::wordsProblem: nothing
     * that turns or hides the words around it, no C1, no line separator, something to see; the review of
     * E3b, L-1): the lists and the screens' sentences show it, and a sidebar's is read aloud on the site.
     * `$kept`: the label the part has already, taken again as it is (one made before this rule).
     */
    private static function partLabelOk(mixed $label, ?string $kept = null): bool
    {
        return is_string($label) && mb_check_encoding($label, 'UTF-8') && trim($label) !== '' && mb_strlen($label) <= self::MAX_PART_LABEL && preg_match('/[\x00-\x1f\x7f]/', $label) !== 1
            && ($label === $kept || Plugins::wordsProblem($label) === null);
    }

    /**
     * {label, slots?}: a label, and the slots' names (each a name a source writes, once) with theirs.
     * `$kept`: the part's names now (partMetaOf), whose labels are taken again as they are.
     */
    private function checkPartMeta(mixed $meta, ?array $kept = null): ?array
    {
        if (!is_array($meta) || !self::partLabelOk($meta['label'] ?? null, $kept['label'] ?? null) || array_diff(array_keys($meta), ['label', 'slots']) !== []) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid', 'field' => 'label']);
        }
        $keptSlots = array_column($kept['slots'] ?? [], 'label', 'name');
        $slots = $meta['slots'] ?? [];
        $names = [];
        $ok = is_array($slots) && array_is_list($slots) && count($slots) <= self::MAX_PART_SLOTS;
        foreach ($ok ? $slots : [] as $s) {
            $name = is_array($s) ? ($s['name'] ?? null) : null;
            // A slot's name as a source writes it (an ident, SourceFormat::IDENT and MAX_IDENT).
            if (!is_array($s) || count($s) !== 2 || !is_string($name) || strlen($name) > SourceFormat::MAX_IDENT || preg_match(SourceFormat::IDENT, $name) !== 1 || isset($names[$name]) || !self::partLabelOk($s['label'] ?? null, is_string($keptSlots[$name] ?? null) ? $keptSlots[$name] : null)) {
                $ok = false;
                break;
            }
            $names[$name] = true;
        }
        return $ok ? null : self::reply(422, ['ok' => false, 'reason' => 'invalid', 'field' => 'slots']);
    }

    // The table is made with the first part, so a site that makes none keeps its database as it was.
    private function setPartMeta(string $pageId, string $label, array $slots): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS part_meta (
            id TEXT PRIMARY KEY REFERENCES pages(id),
            label TEXT NOT NULL,
            slots TEXT NOT NULL
        )');
        $this->partMetaThere = true;
        $this->db->prepare('INSERT INTO part_meta (id, label, slots) VALUES (?, ?, ?) ON CONFLICT(id) DO UPDATE SET label = excluded.label, slots = excluded.slots')
            ->execute([$pageId, $label, json_encode(array_values($slots), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    /**
     * Keeps the names of the slots a part's version $source has, as one is published (nocode-plugins.md
     * §3.5; the review of #224, low 1): a page may fill one of them, a draft page too (the impact reads
     * published pages only), so a slot made later on the part's page never takes one again (the editor's
     * slotNamesTaken, from "usedSlots"). The last MAX_USED_SLOTS of a part, by when each was last
     * published. The table is made with the first part published, as part_meta is.
     */
    private function noteUsedSlots(string $pageId, string $source): void
    {
        try {
            $doc = $this->format->parse($source);
        } catch (SourceError) {
            return;
        }
        $names = [];
        $walk = static function (array $list) use (&$walk, &$names): void {
            foreach ($list as $n) {
                if ($n->type === 'text' || $n->type === 'comment') {
                    continue;
                }
                if (is_string($n->props['slot'] ?? null)) {
                    $names[$n->props['slot']] = true;
                }
                if ($n->children !== null) {
                    $walk($n->children);
                }
            }
        };
        $walk($doc->children);
        if ($names === []) {
            return;
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS part_used_slots ( id TEXT NOT NULL, slot TEXT NOT NULL, used_at INTEGER NOT NULL, PRIMARY KEY (id, slot) )');
        $at = $this->now !== null ? ($this->now)() : (int) floor(microtime(true) * 1000);
        $put = $this->db->prepare('INSERT INTO part_used_slots (id, slot, used_at) VALUES (?, ?, ?) ON CONFLICT(id, slot) DO UPDATE SET used_at = excluded.used_at');
        foreach (array_keys($names) as $name) {
            $put->execute([$pageId, (string) $name, $at]);
        }
        // Past the limit, the ones published longest ago go (a page filling one of those is long left behind).
        $q = $this->db->prepare('SELECT slot FROM part_used_slots WHERE id = ? ORDER BY used_at DESC, slot');
        $q->execute([$pageId]);
        $old = array_slice($q->fetchAll(PDO::FETCH_COLUMN), self::MAX_USED_SLOTS);
        $drop = $this->db->prepare('DELETE FROM part_used_slots WHERE id = ? AND slot = ?');
        foreach ($old as $name) {
            $drop->execute([$pageId, (string) $name]);
        }
    }

    /** The slots' names a part's published versions had (noteUsedSlots), sorted; [] where none is kept. */
    private function usedSlotsOf(string $pageId): array
    {
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'part_used_slots'")->fetchColumn() === false) {
            return [];
        }
        $q = $this->db->prepare('SELECT slot FROM part_used_slots WHERE id = ? ORDER BY slot');
        $q->execute([$pageId]);
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Whether taking back the publish $versionId of $pageId takes it off the site: it is the live one,
     * and with $unpublish, or with no version before it to go back to. Any other is "not-live" anyway.
     */
    private function takesOff(string $pageId, int $versionId, bool $unpublish): bool
    {
        $q = $this->db->prepare("SELECT v.previous FROM versions v JOIN pages p ON p.id = v.page AND p.published = v.id WHERE v.page = ? AND v.id = ? AND v.kind = 'publish'");
        $q->execute([$pageId, $versionId]);
        $row = $q->fetch(PDO::FETCH_NUM);
        return $row !== false && ($unpublish || $row[0] === null);
    }

    /** The source of the version taking back the live publish $versionId of $pageId goes to; null for none (or not live). */
    private function versionBefore(string $pageId, int $versionId): ?string
    {
        $q = $this->db->prepare("SELECT b.source FROM versions v JOIN pages p ON p.id = v.page AND p.published = v.id JOIN versions b ON b.page = v.page AND b.id = v.previous WHERE v.page = ? AND v.id = ? AND v.kind = 'publish'");
        $q->execute([$pageId, $versionId]);
        $source = $q->fetchColumn();
        return is_string($source) ? $source : null;
    }

    // A new part (load): made with its source, and its row of names (its own name when none is given).
    // Opened again, as it is; the names given then are not taken (POST …/meta changes them).
    private function loadPart(PageStore $store, string $pageId, string $source, mixed $meta): array
    {
        // (A part opened again keeps its names: those sent are checked against them, as POST …/meta does.)
        if ($meta !== null && ($problem = $this->checkPartMeta($meta, $this->isLoaded($pageId) ? $this->partMetaOf($pageId) : null)) !== null) {
            return $problem;
        }
        // A plugin that is on has a part of that name (nocode-plugins.md §4.2): pages naming it mean
        // the plugin's, so none of the site's is made (the zip of the site's source comes here too).
        $plugin = $this->isLoaded($pageId) ? null : ($this->pluginParts()[Site::partName($pageId)] ?? null);
        if ($plugin !== null) {
            return self::reply(409, ['ok' => false, 'reason' => 'part-plugin', 'plugin' => $plugin['plugin'],
                'message' => Words::say('api.part.plugin-has-other', ['name' => Site::partName($pageId), 'plugin' => $plugin['pluginName']])]);
        }
        $state = $store->load($source);
        $q = $this->hasPartMeta() ? $this->db->prepare('SELECT 1 FROM part_meta WHERE id = ?') : null;
        $q?->execute([$pageId]);
        if ($q === null || $q->fetchColumn() === false) {
            $this->setPartMeta($pageId, is_array($meta) ? $meta['label'] : Site::partName($pageId), is_array($meta) ? ($meta['slots'] ?? []) : []);
        }
        return self::reply(200, ['ok' => true] + $state + ['meta' => $this->partMetaOf($pageId)]);
    }

    // POST …/meta of a part: its names (nothing on the site changes).
    private function partMeta(string $pageId, array $input): array
    {
        if (!$this->isLoaded($pageId)) {
            throw new PageNotLoaded("page {$pageId} is not loaded");
        }
        if ($this->isDeleted($pageId)) {
            throw new PageDeleted("page {$pageId} is deleted");
        }
        if (($problem = $this->checkPartMeta($input, $this->partMetaOf($pageId))) !== null) {
            return $problem;
        }
        $this->setPartMeta($pageId, $input['label'], $input['slots'] ?? []);
        return self::reply(200, ['ok' => true, 'meta' => $this->partMetaOf($pageId)]);
    }

    /**
     * The pages that use each part, by its name (nocode-plugins.md §2.6): for each page, whether its
     * draft, its published version or a version waiting for its time names it. A page's header and
     * footer are pages here too. The one way the server counts them: deleting a part and taking it
     * off the site are refused by it, and the list shows it. Deleted pages are not counted (one
     * restored is refused at its publish if its part is gone). A part's own source names none.
     * Templates (classic-theme-import.md §3.7.4) count here when they come: a part a template uses,
     * for every page the template writes.
     *
     * @return array<string, array<string, array{draft: bool, published: bool, scheduled: bool}>>
     */
    private function partUsers(): array
    {
        $users = [];
        $note = function (string $id, string $source, string $where) use (&$users): void {
            if (!str_contains($source, '<Part') || $this->isUserPart($id) || $this->isEntryId($id)) {
                return;
            }
            try {
                $doc = $this->format->parse($source);
            } catch (SourceError) {
                return;
            }
            foreach ($this->parts()->partNames($doc) as $name) {
                $users[$name][$id] ??= ['draft' => false, 'published' => false, 'scheduled' => false];
                $users[$name][$id][$where] = true;
            }
        };
        $q = $this->db->query('SELECT p.id, p.draft_source, v.source FROM pages p LEFT JOIN versions v ON v.page = p.id AND v.id = p.published WHERE p.id NOT IN (SELECT id FROM deleted_pages)');
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $note((string) $r[0], (string) $r[1], 'draft');
            if ($r[2] !== null) {
                $note((string) $r[0], (string) $r[2], 'published');
            }
        }
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schedules'")->fetchColumn() !== false) {
            $q = $this->db->query('SELECT page, source FROM schedules WHERE failed IS NULL AND page NOT IN (SELECT id FROM deleted_pages)');
            while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
                $note((string) $r[0], (string) $r[1], 'scheduled');
            }
        }
        return $users;
    }

    /**
     * The pages that use the part $pageId, as a refusal lists them: [{id, title}], those on the site
     * (published or waiting for their time) only when $live.
     *
     * @return list<array{id: string, title: string}>
     */
    private function partUsedBy(string $pageId, bool $live): array
    {
        $out = [];
        foreach ($this->partUsers()[Site::partName($pageId)] ?? [] as $id => $where) {
            if (!$live || $where['published'] || $where['scheduled']) {
                $out[] = ['id' => (string) $id, 'title' => (string) ($this->metaOf((string) $id)['title'] ?? (self::TITLES[$id] ?? $this->layoutTitle((string) $id) ?? $id))];
            }
        }
        return $out;
    }

    /**
     * GET /api/pages/<part>/impact (nocode-plugins.md §2.6, v1's A7): before a part's draft is published,
     * the pages on the site it would be written into (published, or waiting for their time), and those
     * whose Fills would not fit it as it is now: a Fill for a slot it no longer has ("part-unused": not
     * shown), one its slot no longer takes ("part-fill": the slot's own content shown), or a page it
     * could not be put in at all ("kept", with the reason: the page stays as it was). Judged as the
     * pages would be written again (lenient), with the site's other parts as published, from each page's
     * published version (one only waiting for its time is listed, not judged). Nothing is written.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function partImpact(string $pageId): array
    {
        $name = Site::partName($pageId);
        $q = $this->db->prepare('SELECT draft_source FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        $draft = $q->fetchColumn();
        // Closed: the plugins' parts read below may write what they keep (operations.md §8.2).
        $q->closeCursor();
        if (!is_string($draft)) {
            return self::reply(404, ['ok' => false, 'reason' => 'not-loaded']);
        }
        try {
            $def = $this->format->parse($draft);
        } catch (SourceError) {
            $def = null;
        }
        $pages = [];
        $unfit = [];
        // The site's other parts the pages name, as published, each read once for all of them (the review
        // of #204; read as written, nothing changes them: an expansion copies them). The part itself is its draft.
        $others = [];
        $read = [$name => true];
        foreach ($this->partUsers()[$name] ?? [] as $id => $where) {
            $id = (string) $id;
            if (!$where['published'] && !$where['scheduled']) {
                continue;
            }
            $title = $this->titleOfPage($id);
            $pages[] = ['id' => $id, 'title' => $title];
            $source = $where['published'] ? (new PageStore($this->db, $id, $this->now))->publishedSource() : null;
            if ($def === null || $source === null) {
                continue;
            }
            try {
                $doc = $this->format->parse($source);
            } catch (SourceError) {
                continue;
            }
            $names = array_values(array_filter($this->parts()->partNames($doc), static fn (string $n): bool => !isset($read[$n])));
            if ($names !== []) {
                $others += $this->publishedParts($names, null)[0];
                $read += array_fill_keys($names, true);
            }
            $notices = [];
            try {
                $this->parts()->expand($doc, [$name => $def] + $others, true, $notices);
            } catch (PartError $e) {
                if ($e->part === $name) {
                    $unfit[] = ['id' => $id, 'title' => $title, 'code' => 'kept', 'reason' => $e->errorCode, 'slot' => $e->slot];
                }
                continue;
            }
            foreach ($notices as $n) {
                if ($n['part'] === $name && in_array($n['code'], ['part-unused', 'part-fill'], true)) {
                    $unfit[] = ['id' => $id, 'title' => $title, 'code' => $n['code'], 'slot' => $n['slot']];
                }
            }
        }
        return self::reply(200, ['ok' => true, 'pages' => $pages, 'unfit' => $unfit]);
    }

    /**
     * The published pages the site's parts did not go into as written when they were last written
     * (nocode-plugins.md §2.5, v1's A8), as that writing noted them (notePartProblems). A page one of
     * its parts could not be put in at all ("kept": the part gone or taken off the site, or too large; its
     * header's or footer's too, which are listed by their own ids as well) was left as its file was; one
     * whose Fill its slot did not take ("part-fill") shows the slot's own content. Said in the list of
     * pages (GET /api/pages "partProblems"), so that whatever wrote the pages again (a part published, a
     * plugin turned off, --rebuild, cron) is seen. Only read: no page is expanded here (the review of
     * #204: writers open the list too, and judging each page there made it as slow as the site is
     * large). A page last written before the table was there says nothing until it is written again. A
     * Fill for a slot the part no longer has is not said here: the editor says it on the page.
     *
     * @return list<array{id: string, title: string, code: string, part: string, slot: ?string, reason?: string}>
     */
    private function partProblems(): array
    {
        if (!$this->hasPartProblems()) {
            return [];
        }
        $out = [];
        $q = $this->db->query('SELECT r.id, r.problems FROM part_problems r JOIN pages p ON p.id = r.id WHERE p.published IS NOT NULL AND r.id NOT IN (SELECT id FROM deleted_pages) ORDER BY r.id');
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $id = (string) $r[0];
            $title = null;
            foreach (json_decode((string) $r[1], true) ?: [] as $p) {
                if (is_array($p)) {
                    $out[] = ['id' => $id, 'title' => $title ??= $this->titleOfPage($id)] + $p;
                }
            }
        }
        return $out;
    }

    private function hasPartProblems(): bool
    {
        return $this->partProblemsThere = $this->partProblemsThere || $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'part_problems'")->fetchColumn() !== false;
    }

    /**
     * What writing $id (a page, a post, a header or footer) found of its parts, for the list
     * (partProblems): each {code, part, slot} of a Fill its slot did not take, or the one {code: "kept",
     * reason, part, slot} of a part that could not be put in at all; [] when they went in as written.
     * Read by its key first and written only when it changed, so writing every page again writes nothing
     * where nothing changed; the table is made with the first problem, so a site that has none keeps its
     * database as it was. It follows the files (as site_files): a restore keeps it, the pages written
     * again then note theirs.
     *
     * @param list<array<string, mixed>> $problems
     */
    private function notePartProblems(string $id, array $problems): void
    {
        if (!$this->takesParts()) {
            return;
        }
        if (!$this->hasPartProblems()) {
            if ($problems === []) {
                return;
            }
            $this->db->exec('CREATE TABLE IF NOT EXISTS part_problems (
                id TEXT PRIMARY KEY,
                problems TEXT NOT NULL,
                at INTEGER NOT NULL
            )');
            $this->partProblemsThere = true;
        }
        $q = $this->db->prepare('SELECT problems FROM part_problems WHERE id = ?');
        $q->execute([$id]);
        $was = $q->fetchColumn();
        $q->closeCursor();
        $now = $problems === [] ? false : json_encode($problems, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($was === $now) {
            return;
        }
        if ($now === false) {
            $this->db->prepare('DELETE FROM part_problems WHERE id = ?')->execute([$id]);
            return;
        }
        $this->db->prepare('INSERT INTO part_problems (id, problems, at) VALUES (?, ?, ?) ON CONFLICT(id) DO UPDATE SET problems = excluded.problems, at = excluded.at')
            ->execute([$id, $now, $this->nowMs()]);
    }

    /** A part that could not be put in at all, as notePartProblems notes it: the page keeps the file it had. */
    private static function keptProblem(PartError $e): array
    {
        return ['code' => 'kept', 'reason' => $e->errorCode, 'part' => $e->part, 'slot' => $e->slot];
    }

    /**
     * The parts people made, for the list (GET /api/pages "userParts", only when there is one): each
     * with its names, whether it is published, its published source (which the editor expands pages
     * with, as it draws the header around them) and how many pages use it.
     *
     * @return list<array<string, mixed>>
     */
    private function listUserParts(): array
    {
        $out = [];
        $users = null;
        foreach ($this->db->query("SELECT id, published, draft_saved_at FROM pages WHERE id LIKE 'part-%' AND id NOT IN (SELECT id FROM deleted_pages) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (string) $row['id'];
            if (!$this->isUserPart($id)) {
                continue;
            }
            $users ??= $this->partUsers();
            $uses = $users[Site::partName($id)] ?? [];
            // The slots' names it published once (noteUsedSlots), where any is kept: not given again.
            $used = $this->usedSlotsOf($id);
            $out[] = ['id' => $id, 'name' => Site::partName($id)] + $this->partMetaOf($id) + ($used === [] ? [] : ['usedSlots' => $used]) + [
                'published' => $row['published'] !== null,
                'savedAt' => $row['draft_saved_at'] === null ? null : (int) $row['draft_saved_at'],
                'source' => $row['published'] === null ? null : (new PageStore($this->db, $id, $this->now))->publishedSource(),
                'uses' => count($uses),
                'usesLive' => count(array_filter($uses, static fn (array $w): bool => $w['published'] || $w['scheduled'])),
            ];
        }
        return $out;
    }

    /**
     * The published versions of the parts $names names that are on the site, read, with their
     * addresses made relative for a page $depth folders down (null: as written, for a check). And
     * those there but never published, which a publish names apart (part-unpublished).
     *
     * @param list<string> $names
     * @return array{0: array<string, Document>, 1: array<string, true>}
     */
    private function publishedParts(array $names, int|string|null $depth): array
    {
        $defs = [];
        $unpublished = [];
        foreach ($names as $name) {
            $id = Site::PART_PREFIX . $name;
            if (!$this->isUserPart($id)) {
                continue;
            }
            // A plugin's part (nocode-plugins.md §4.5): its definition as the plugin has it now, the
            // site's own never of the same name (Plugins::resolve).
            $plugin = $this->pluginParts()[$name] ?? null;
            if ($plugin !== null) {
                // Read now, and only as it was checked (its hash); else as a part that is not there.
                $source = Plugins::partSource($plugin);
                if ($source === null) {
                    continue;
                }
                self::$partsParsed++;
                try {
                    $def = $this->format->parse($source);
                } catch (SourceError) {
                    continue;
                }
                if ($depth !== null) {
                    $this->site->relink($def, $depth);
                }
                $defs[$name] = $def;
                continue;
            }
            try {
                $source = (new PageStore($this->db, $id, $this->now))->publishedSource();
            } catch (PageNotLoaded) {
                // Not made, or deleted (PageDeleted is one).
                continue;
            }
            if ($source === null) {
                $unpublished[$name] = true;
                continue;
            }
            self::$partsParsed++;
            try {
                $def = $this->format->parse($source);
            } catch (SourceError) {
                continue;
            }
            if ($depth !== null) {
                $this->site->relink($def, $depth);
            }
            $defs[$name] = $def;
        }
        return [$defs, $unpublished];
    }

    /**
     * A page, or its header or footer, with its Parts expanded to be written $depth folders down
     * (nocode-plugins.md §2.5): the parts' published versions, their addresses made relative as the
     * page's own (Site::relink, which the page had already). Written again after a part changed, a
     * Fill that no longer fits keeps the part's own content (lenient, logged); a part that is not
     * there throws PartError, and the page keeps the file it had (the writers catch it). What it found is
     * noted for $owner (the page, post, header or footer being written; notePartProblems), the list's:
     * with the lists in it, its parts' too, that name a display that cannot be used (display-templates.md
     * §3), in the same one write.
     */
    private function expandIn(Document $doc, int|string $depth, ?string $owner = null): Document
    {
        if (!$this->takesParts()) {
            return $doc;
        }
        $names = $this->parts()->partNames($doc);
        if ($names === []) {
            if ($owner !== null) {
                $this->notePartProblems($owner, $this->displayProblemsIn($doc));
            }
            return $doc;
        }
        [$defs] = $this->publishedParts($names, $depth);
        $notices = [];
        try {
            $out = $this->parts()->expandParts($doc, $defs, true, $notices);
        } catch (PartError $e) {
            if ($owner !== null) {
                $this->notePartProblems($owner, [self::keptProblem($e)]);
            }
            throw $e;
        }
        $problems = [];
        foreach ($notices as $n) {
            if ($n['code'] === 'part-fill') {
                error_log('wge: ' . $n['message']);
                $problems[] = ['code' => 'part-fill', 'part' => $n['part'], 'slot' => $n['slot']];
            }
        }
        if ($owner !== null) {
            $this->notePartProblems($owner, [...$problems, ...$this->displayProblemsIn($out)]);
        }
        return $out;
    }

    /**
     * What a part's people may not save or publish (nocode-plugins.md §2.4, §2.5), where the site takes
     * parts: a part's source against a definition's rules; a page's slot (saving or publishing); and
     * publishing a page whose Parts cannot be expanded as the site's parts are now (strict: a Fill
     * that does not fit is refused). Each with its code as the reason, its line and column.
     */
    private function partProblem(string $pageId, ?string $source, string $doing): ?array
    {
        if ($source === null) {
            return null;
        }
        $userPart = $this->isUserPart($pageId);
        if (!$userPart && !str_contains($source, '<Part') && !str_contains($source, 'slot=')) {
            return null;
        }
        try {
            $doc = $this->format->parse($source);
        } catch (SourceError) {
            return null;
        }
        $problem = $userPart ? $this->parts()->definitionProblem($doc) : $this->parts()->pageProblem($doc);
        if ($problem !== null) {
            return self::reply(422, ['ok' => false, 'reason' => $problem['code']] + $problem);
        }
        if ($userPart || $doing !== 'publish') {
            return null;
        }
        $names = $this->parts()->partNames($doc);
        if ($names === []) {
            return null;
        }
        [$defs, $unpublished] = $this->publishedParts($names, null);
        try {
            $this->parts()->expandParts($doc, $defs);
        } catch (PartError $e) {
            $code = $e->errorCode === 'part-missing' && isset($unpublished[$e->part]) ? 'part-unpublished' : $e->errorCode;
            $message = $code === 'part-unpublished'
                ? Words::say('api.part.unpublished', ['label' => $this->partMetaOf(Site::PART_PREFIX . $e->part)['label']])
                : (string) preg_replace('/^\S+ (?:\(\d+:\d+\) )?/', '', $e->getMessage());
            return self::reply(422, ['ok' => false, 'reason' => $code, 'code' => $code, 'part' => $e->part, 'line' => $e->sourceLine, 'column' => $e->sourceColumn, 'message' => $message] + ($e->slot === null ? [] : ['slot' => $e->slot]));
        }
        return null;
    }

    // ------------------------------------------------------------ layouts (classic-theme-import.md §3.7, source-format.md §14)

    /**
     * The kind of layout $pageId is (post, posts, page, front; Site::layoutKind), where the site takes
     * layouts: where it takes parts of its own (a site not behind a front, §8.3 の 8), the post's and
     * the list's only with its blog. Null for any other id, and everywhere else.
     */
    public function layoutKind(string $pageId): ?string
    {
        if (!$this->takesParts() || !str_starts_with($pageId, Site::PART_PREFIX)) {
            return null;
        }
        $kind = $this->site->layoutKind($pageId);
        return ($kind === 'post' || $kind === 'posts') && !$this->withBlog() ? null : $kind;
    }

    /** What the screens call a language of the site's, in the language of now; one with no word, its code. */
    private static function langShown(string $lang): string
    {
        return isset(self::LANG_WORDS[$lang]) ? Words::say(self::LANG_WORDS[$lang]) : $lang;
    }

    /** What the layout $pageId is called: レイアウト（記事）, レイアウト（ページ・英語）; null for any other id. */
    private function layoutTitle(string $pageId): ?string
    {
        $kind = $this->layoutKind($pageId);
        if ($kind === null) {
            return null;
        }
        $lang = $this->site->layoutLang($pageId);
        $kind = Words::say(self::LAYOUT_WORDS[$kind]);
        return $lang === null ? Words::say('api.layout.title', ['kind' => $kind]) : Words::say('api.layout.title-lang', ['kind' => $kind, 'lang' => self::langShown($lang)]);
    }

    /** The published layout $id, its addresses made relative for a page $depth folders down (as a page's); null when none. */
    private function layoutOf(string $id, int|string $depth): ?Document
    {
        if ($this->layoutKind($id) === null) {
            return null;
        }
        try {
            $source = (new PageStore($this->db, $id, $this->now))->publishedSource();
        } catch (PageNotLoaded) {
            // Never made, or deleted.
            return null;
        }
        if ($source === null) {
            return null;
        }
        try {
            $doc = $this->format->parse($source);
        } catch (SourceError) {
            return null;
        }
        $this->site->relink($doc, $depth);
        return $doc;
    }

    /**
     * Whether a new post is written in the posts' layout (published): its title is then the layout's
     * PostTitle, and the import of WordPress's posts writes no heading 1 of it in its text, as the
     * editor's new post does not (classic-theme-import.md §8.3 の 2, §3.7.8). False on a site that
     * cannot have layouts (a blog alone, the front's step before).
     */
    public function postsInLayout(): bool
    {
        return $this->layoutOf(Site::layoutId('post'), 2) !== null;
    }

    /** Whether the page $pageId is written without a layout ("layout": "none" in its meta). */
    private function layoutOff(string $pageId): bool
    {
        $this->layoutTable ??= $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'page_layout'")->fetchColumn() !== false;
        if (!$this->layoutTable) {
            return false;
        }
        $q = $this->db->prepare("SELECT 1 FROM page_layout WHERE id = ? AND layout = 'none'");
        $q->execute([$pageId]);
        return $q->fetchColumn() !== false;
    }

    // A page's "layout" (meta): "none", written without one; "auto", with the one of its kind. The table
    // is made the first time one is set to none, so a site that never does keeps its database as it was.
    private function setLayout(string $pageId, string $layout): void
    {
        if ($layout === 'auto') {
            if ($this->layoutOff($pageId)) {
                $this->db->prepare('DELETE FROM page_layout WHERE id = ?')->execute([$pageId]);
            }
            return;
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS page_layout (
            id TEXT PRIMARY KEY REFERENCES pages(id),
            layout TEXT NOT NULL
        )');
        $this->layoutTable = true;
        $this->db->prepare('INSERT INTO page_layout (id, layout) VALUES (?, ?) ON CONFLICT(id) DO UPDATE SET layout = excluded.layout')->execute([$pageId, $layout]);
    }

    /**
     * The layout a site's page is written in (§3.7.4): the top page's (part-front), else a page's
     * (part-page); in another language than the main one, that language's own only (part-page-en), so
     * that a layout's words in the main language never show on it (§8.3 の 5). None for the page for
     * addresses not found, a thing of a data type, a page set to none, and where there are no layouts.
     */
    private function pageLayout(string $pageId, ?string $lang, int|string $depth): ?Document
    {
        if (!$this->takesParts() || $this->isNotFoundId($pageId) || $this->isEntryId($pageId) || $this->layoutOff($pageId)) {
            return null;
        }
        $other = $lang !== null && $lang !== $this->langs()[0] ? $lang : null;
        $top = $pageId === 'top' || ($other !== null && ($this->translationOf($pageId)['of'] ?? null) === 'top');
        foreach ($top ? ['front', 'page'] : ['page'] as $kind) {
            $layout = $this->layoutOf(Site::layoutId($kind, $other), $depth);
            if ($layout !== null) {
                return $layout;
            }
        }
        return null;
    }

    /**
     * $doc in $layout, the layout's Content the page; null for a list's, which has no page of its own.
     * A post's ($title its title) leaves out the heading its text starts with when it says the title,
     * which the layout's PostTitle writes (titleAt). TemplateError when the layout cannot take it.
     */
    private function inLayout(Document $layout, ?Document $doc, ?string $title = null): Document
    {
        if ($title !== null && $doc !== null && ($at = self::titleAt($doc, $title)) !== null) {
            $this->format->remove($doc, $at);
        }
        return $this->templates()->expandTemplate($layout, $doc);
    }

    /**
     * The heading 1 a post's own text starts with: first in it, or first in its first section or group
     * (as the editor's new post and a WordPress import write it, Section > Stack > Heading). Its path,
     * when its words are $title (the post's, from its meta; spaces at the ends and runs of them aside),
     * or with $title null whatever they are; null otherwise.
     *
     * @return list<int>|null
     */
    private static function titleAt(Node $doc, ?string $title = null): ?array
    {
        $path = [];
        $node = $doc;
        for ($level = 0; $level < 3; $level++) {
            $first = null;
            foreach ($node->children ?? [] as $i => $child) {
                if ($child->type !== 'comment') {
                    $first = [$i, $child];
                    break;
                }
            }
            if ($first === null) {
                return null;
            }
            [$i, $child] = $first;
            $path[] = $i;
            if ($child->type === 'Heading' && ($child->props['level'] ?? null) === '1') {
                return $title === null || self::wordsIn($child) === self::wordsIn(null, $title) ? $path : null;
            }
            if (!in_array($child->type, ['Section', 'Stack'], true)) {
                return null;
            }
            $node = $child;
        }
        return null;
    }

    /** Whether $node holds a heading 1 anywhere in it: a Heading of level 1, or an <h1> in an Html box. */
    private static function hasHeading1(Node $node): bool
    {
        foreach ($node->children ?? [] as $child) {
            if ($child->type === 'Heading' && ($child->props['level'] ?? null) === '1') {
                return true;
            }
            if (is_string($child->raw ?? null) && preg_match('/<h1[\s>\/]/i', $child->raw) === 1) {
                return true;
            }
            if (self::hasHeading1($child)) {
                return true;
            }
        }
        return false;
    }

    /** The words of $node's text (or $text), spaces at the ends left off and each run of them one. */
    private static function wordsIn(?Node $node, string $text = ''): string
    {
        $collect = static function (Node $n) use (&$collect): string {
            if ($n->type === 'text') {
                return (string) $n->value;
            }
            return implode('', array_map($collect, $n->children ?? []));
        };
        return trim((string) preg_replace('/\s+/u', ' ', $node === null ? $text : $collect($node)));
    }

    /**
     * $source without the heading that says the post's $title (titleAt), the rest as it was written;
     * null when it has none, or when it does not read (before or after).
     */
    private function withoutTitle(string $source, string $title): ?string
    {
        try {
            $doc = $this->format->parse($source);
            $at = self::titleAt($doc, $title);
            if ($at === null) {
                return null;
            }
            $this->format->remove($doc, $at);
            $moved = $this->format->serialize($doc);
            // What is published must read back (a section left empty is still a section).
            $this->format->parse($moved);
            return $moved;
        } catch (SourceError | EditError) {
            return null;
        }
    }

    /**
     * The posts' titles moved out of their text (classic-theme-import.md §8.3 の 2) when the posts'
     * layout is published: each published post whose text starts with a heading 1 saying its title is
     * published again without it, a version of its own (the revision of the one it replaces, so that a
     * publish set for a later draft still goes out), so that taking it back puts the title back; its
     * draft too when it is the published version (one being written is left as it is). The layout's
     * PostTitle writes the title, from the post's meta. Recorded in post_titles (made the first time),
     * so that the blog's own frame writes the title when the post is written without a layout again. A
     * heading that says other words stays in the text as the post's title, and PostTitle is left empty
     * for it. A post published later, with its heading, is not changed (its editor goes on from what it
     * sent): written in the layout, the heading is left out all the same (inLayout).
     */
    private function moveTitles(): void
    {
        if ($this->layoutOf(Site::layoutId('post'), 2) === null) {
            return;
        }
        // Read and worked out first; then all in one write (one sync to the disk, and all or none).
        $moves = [];
        foreach (array_column($this->listPages(true, 'post'), 'id') as $id) {
            if (!$this->isPost($id) || $this->layoutOff($id)) {
                continue;
            }
            try {
                $published = (new PageStore($this->db, $id, $this->now))->publishedSource();
            } catch (PageNotLoaded) {
                continue;
            }
            $title = $this->metaOf($id)['title'] ?? null;
            $moved = $published === null || $title === null ? null : $this->withoutTitle($published, $title);
            if ($moved !== null) {
                $moves[$id] = [$published, $moved];
            }
        }
        if ($moves === []) {
            return;
        }
        $this->inOneWrite(function () use ($moves): void {
            $this->db->exec('CREATE TABLE IF NOT EXISTS post_titles (
                id TEXT PRIMARY KEY REFERENCES pages(id),
                version INTEGER NOT NULL,
                at INTEGER NOT NULL
            )');
            $note = $this->db->prepare('INSERT INTO post_titles (id, version, at) VALUES (?, ?, ?) ON CONFLICT(id) DO UPDATE SET version = excluded.version, at = excluded.at');
            foreach ($moves as $id => [$from, $moved]) {
                $version = (new PageStore($this->db, (string) $id, $this->now))->replaceLive($from, $moved);
                if ($version !== null) {
                    $note->execute([(string) $id, $version['id'], $this->nowMs()]);
                }
            }
        });
        // Made now (titleMoved reads again whether it is there).
        $this->titlesTable = null;
    }

    /** Whether the post $pageId had its title moved out of its text (moveTitles). */
    private function titleMoved(string $pageId): bool
    {
        $this->titlesTable ??= $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'post_titles'")->fetchColumn() !== false;
        if (!$this->titlesTable) {
            return false;
        }
        $q = $this->db->prepare('SELECT 1 FROM post_titles WHERE id = ?');
        $q->execute([$pageId]);
        return $q->fetchColumn() !== false;
    }

    /** After $pageId was published: the posts' layout moves the posts' titles (moveTitles). */
    private function afterPublished(string $pageId): void
    {
        if ($pageId === Site::layoutId('post') && $this->layoutKind($pageId) === 'post') {
            $this->moveTitles();
        }
    }

    /**
     * The renderer for a page $depth folders down, $toBlog the way from it to the blog's folder: its
     * links to the blog and the feed (BlogLink), and the boxes of the blog's parts filled
     * (Renderer::withBlog): the post's own ($context "post") on a post, the list's ("list") on the
     * contents page and a category's or tag's, the latest posts and the categories and tags anywhere.
     * As it was where the site has no blog.
     */
    private function blogIn(Renderer $renderer, int|string $depth, string $toBlog, array $context = []): Renderer
    {
        if (!$this->withBlog()) {
            return $renderer;
        }
        return $renderer->withBlogLinks($toBlog, $this->blog->hasFeed() ? $toBlog . 'feed.xml' : null)
            ->withBlog(fn (string $type, array $props, string $indent): ?string => $this->blogBox($type, $props, $indent, $depth, $toBlog, $context));
    }

    /** The lines a box of the blog's holds on a page (blogIn); null leaves it empty. */
    private function blogBox(string $type, array $props, string $indent, int|string $depth, string $toBlog, array $context): ?string
    {
        $post = $context['post'] ?? null;
        $list = $context['list'] ?? null;
        // The blog's words in its language (the site's main one, rendering.md §7.22).
        $lang = $this->blogLang();
        switch ($type) {
            case 'PostTitle':
                return $post === null || $post['title'] === null ? null : Blog::titleBox($post['title'], $indent);
            case 'PostDate':
                return $post === null || $post['date'] === '' ? null : Blog::dateBox($post['date'], $indent, $lang);
            case 'PostTerms':
                $terms = $post === null ? null : $this->frameTerms($post['id']);
                return $terms === null ? null : Blog::termsBox((string) ($props['kind'] ?? ''), $terms[($props['kind'] ?? '') === 'tags' ? 'tags' : 'categories'], $indent, $lang);
            case 'PostPager':
                if ($post === null) {
                    return null;
                }
                [$newer, $older] = $this->neighboursOf($post['id']);
                return Blog::pagerBox($newer, $older, $toBlog, $indent, $lang);
            case 'ListTitle':
                return $list === null ? null : $this->blogOut()->listTitleBox($list['term'], $indent);
            case 'PostList':
                // The list's page's posts, and under them the way to its other pages (blog.md §14).
                return $list === null ? null : Blog::postsBox($list['posts'], $toBlog, $props, $indent, $lang) . (Blog::listPagerBox($list['page'] ?? 1, $list['pages'] ?? 1, $indent, $lang) ?? '');
            case 'RecentPosts':
                $count = (int) ($props['count'] ?? '5');
                $titles = ($props['view'] ?? 'titles') === 'titles';
                $posts = $this->postsSeenFrom($depth, $count > 0 ? $count : 5, !$titles);
                return $titles ? Blog::titlesBox($posts, $toBlog, $indent) : ($posts === [] ? null : Blog::postsBox($posts, $toBlog, $props, $indent, $lang));
            case 'TermList':
                $kind = ($props['kind'] ?? '') === 'tags' ? 'tag' : 'category';
                return Blog::termListBox($kind === 'tag' ? 'tags' : 'categories', $this->blogNow()['terms'][$kind], $toBlog, $list['current'] ?? null, $indent, $lang);
        }
        return null;
    }

    /**
     * The blog as the boxes of every page written now see it, read once (as termsNow, and forgotten
     * with it): its published posts newest first, as the contents page lists them, and the categories
     * and tags that have one ({id, name, href}, the href from the blog's folder). The pictures are read
     * as a box needs them (postsSeenFrom), each post's once.
     *
     * @return array{posts: list<array{id: string, title: string, date: string, description: string}>, terms: array{category: list<array{id: int, name: string, href: string}>, tag: list<array{id: int, name: string, href: string}>}, images: array<string, string|null>}
     */
    private function blogNow(): array
    {
        if ($this->blogNow !== null) {
            return $this->blogNow;
        }
        $posts = array_map(static fn (array $p): array => ['id' => $p['id'], 'title' => $p['title'], 'date' => $p['date'] ?? '1970-01-01', 'description' => $p['description']], $this->listPages(true, 'post'));
        $of = $this->termPosts(array_column($posts, 'id'));
        $terms = ['category' => [], 'tag' => []];
        foreach ($terms as $kind => $none) {
            foreach ($this->termsNow()[$kind] as $t) {
                if (($of[$t['id']] ?? []) !== []) {
                    $terms[$kind][] = ['id' => $t['id'], 'name' => $t['name'], 'href' => self::termAddress($t)];
                }
            }
        }
        return $this->blogNow = ['posts' => $posts, 'terms' => $terms, 'images' => []];
    }

    /**
     * The latest $count published posts (blogNow), each with its picture as seen from a page $depth
     * folders down when $images (the site's media, ../media/… from the contents page, one folder down).
     *
     * @return list<array{id: string, title: string, date: string, description: string, image: string|null}>
     */
    private function postsSeenFrom(int|string $depth, int $count, bool $images): array
    {
        $out = [];
        foreach (array_slice($this->blogNow()['posts'], 0, $count) as $p) {
            $image = null;
            if ($images) {
                if (!array_key_exists($p['id'], $this->blogNow['images'])) {
                    $this->blogNow['images'][$p['id']] = $this->contentsImage($p['id']);
                }
                $image = $this->blogNow['images'][$p['id']];
                if ($image !== null && str_starts_with($image, '../')) {
                    $image = Site::up($depth) . substr($image, 3);
                }
            }
            $out[] = $p + ['image' => $image];
        }
        return $out;
    }

    /** Whether a published page, part or layout lists the blog's posts or its categories and tags (RecentPosts, TermList). */
    private function listsBlog(): bool
    {
        return $this->withBlog() && $this->db->query("SELECT 1 FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published
            WHERE p.id NOT IN (SELECT id FROM deleted_pages) AND (instr(v.source, '<RecentPosts') > 0 OR instr(v.source, '<TermList') > 0) LIMIT 1")->fetchColumn() !== false;
    }

    /**
     * After the blog's posts or their categories and tags changed: where a published page, part or
     * layout lists them, the site's pages again (§8.3 の 6: at once), and the posts too unless the
     * caller writes them anyway. Nothing where none lists them. With Rewrites (a site on its own), the
     * request writes what its time allows (Rewrites::REQUEST_SECONDS) and leaves the rest, so that a site
     * of many pages answers in time (site.md §3.3): to cron where it runs, else to the editors' requests
     * (GET /api/ping, where Rewrites has the version running), even while a unit waits for its files to
     * be written (the others go on). Where none would write the rest (the front, or no cron and no
     * version), or the rest cannot be noted, all at once, as before.
     */
    private function rewriteBlogLists(bool $posts): void
    {
        if (!$this->listsBlog()) {
            return;
        }
        $later = $this->rewrites !== null && (($this->cron !== null && Cron::stateOf($this->db, $this->nowMs()) === 'ok') || $this->rewrites->onRequests());
        if (!$later) {
            $this->rewriteAll();
            if ($posts) {
                $this->rewritePosts();
            }
            return;
        }
        $units = array_map(static fn (string $id): string => 'page:' . $id, $this->sitePageIds());
        foreach ($posts ? array_column($this->listPages(true, 'post'), 'id') : [] as $id) {
            $units[] = 'post:' . $id;
        }
        $until = microtime(true) + $this->rewrites->requestSeconds();
        $most = $this->rewrites->requestUnits();
        foreach ($units as $i => $unit) {
            if (microtime(true) >= $until || ($most !== null && $i >= $most)) {
                $rest = array_slice($units, $i);
                try {
                    $this->rewrites->add('blog-lists', $rest);
                } catch (\Throwable $e) {
                    error_log('wge: the pages to write again could not be noted, written now: ' . $e->getMessage());
                    foreach ($rest as $left) {
                        $this->rebuildUnit($left);
                    }
                }
                return;
            }
            $this->rebuildUnit($unit);
        }
    }

    /**
     * Whether the site uses the layouts or their parts, so that its style.css has base.css's "@layout"
     * rules (Renderer::withLayoutStyles, rendering.md §7.21): a layout published, or a published page
     * or part with a sidebar, the latest posts, the categories, a link to the blog or two columns at a
     * ratio. A comment that writes one counts too: a rule more. Never otherwise, so a site without
     * them keeps its stylesheet as it was.
     */
    public static function layoutsUsed(PDO $db): bool
    {
        if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'versions'")->fetchColumn() === false) {
            return false;
        }
        // The layouts' rows by their ids, each language's too (never a part people made, part-page-top).
        $layouts = [];
        foreach (Site::LAYOUT_KINDS as $kind) {
            $layouts[] = Site::layoutId($kind);
            foreach ($kind === 'page' || $kind === 'front' ? array_keys(Site::LANG_NAMES) : [] as $lang) {
                $layouts[] = Site::layoutId($kind, $lang);
            }
        }
        $ids = 'p.id IN (' . implode(', ', array_map(static fn (string $id): string => "'{$id}'", $layouts)) . ')';
        $uses = implode(' OR ', array_map(static fn (string $s): string => "instr(v.source, '{$s}') > 0", ['<Aside', '<RecentPosts', '<TermList', '<BlogLink', 'sizes="']));
        return $db->query("SELECT 1 FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published
            WHERE p.id NOT IN (SELECT id FROM deleted_pages) AND ({$ids} OR {$uses}) LIMIT 1")->fetchColumn() !== false;
    }

    /**
     * The layouts made (GET /api/pages "layouts", only when there is one): each with its kind, its
     * language when it is another's, whether it is published, when its draft was saved and its
     * published source (the editor draws a page in it).
     *
     * @return list<array<string, mixed>>
     */
    private function listLayouts(): array
    {
        $out = [];
        foreach ($this->db->query("SELECT id, published, draft_saved_at FROM pages WHERE id LIKE 'part-%' AND id NOT IN (SELECT id FROM deleted_pages) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (string) $row['id'];
            $kind = $this->layoutKind($id);
            if ($kind === null) {
                continue;
            }
            $lang = $this->site->layoutLang($id);
            $out[] = ['id' => $id, 'kind' => $kind] + ($lang === null ? [] : ['lang' => $lang]) + ['title' => $this->layoutTitle($id)] + [
                'published' => $row['published'] !== null,
                'savedAt' => $row['draft_saved_at'] === null ? null : (int) $row['draft_saved_at'],
                'source' => $row['published'] === null ? null : (new PageStore($this->db, $id, $this->now))->publishedSource(),
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------ plugins (plugins.md)

    private function hasPlugins(): bool
    {
        return $this->plugins !== null && $this->site !== null;
    }

    /**
     * GET /api/plugins lists them; POST …/enable with the rights shown to the admin turns one on,
     * POST …/disable turns it off. A change makes the site's types again and writes every page
     * again, so the lists of data show (or no longer show) the plugin's things at once. Turning off
     * one whose parts pages use may first copy them to the site ({copy: true}, nocode-plugins.md §4.5).
     */
    private function plugin(string $method, ?string $id, ?string $action, string $body, array $headers): array
    {
        if ($id === null) {
            return $method === 'GET'
                ? self::reply(200, ['ok' => true, 'plugins' => $this->pluginList()])
                : self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        if ($method !== 'POST') {
            return self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        [$problem, $input] = self::postInput($body, $headers);
        if ($problem !== null) {
            return $problem;
        }
        if ($action === 'disable' && array_key_exists('copy', $input) && $input['copy'] !== true) {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        // One change of which plugins are on at a time, judged with the folders as they are now, not as
        // this request read them when it began (Plugins::locked, as adding one from the screen does; the
        // review of 2026-12-11): a version added meanwhile is seen.
        [$status, $answer] = $this->plugins->locked(function () use ($id, $action, $input): array {
            $this->pluginsRead();
            if ($action === 'disable' && array_key_exists('copy', $input)) {
                return $this->copyPartsAndDisable($id);
            }
            $forgotten = [];
            $refused = $action === 'enable'
                ? $this->plugins->enable($id, $input['permissions'] ?? null, $this->now !== null ? ($this->now)() : (int) floor(microtime(true) * 1000))
                : $this->plugins->disable($id, $forgotten);
            if ($refused !== null) {
                return $refused;
            }
            $this->pluginsChanged();
            $list = $this->pluginList();
            return [200, ['ok' => true, 'plugins' => $list] + ($action === 'disable' ? ['offToo' => self::offToo($forgotten, $list)] : [])];
        });
        return self::reply($status, $answer);
    }

    /**
     * The plugins whose approvals turning one off forgot (Plugins::disable; the review of #150), as the
     * check before an update says them: each id with its name, so the screen can say they are off.
     *
     * @param list<string> $ids
     * @param list<array<string, mixed>> $list the plugins as pluginList() gives them
     * @return list<array{id: string, name: string}>
     */
    private static function offToo(array $ids, array $list): array
    {
        $names = array_column($list, 'name', 'id');
        return array_map(static fn (string $one): array => ['id' => $one, 'name' => (string) ($names[$one] ?? $one)], $ids);
    }

    /**
     * After the plugins changed (one turned on or off, added, updated or deleted from the screen):
     * the site's types, scripts and parts as they are now, the pictures the parts of those that are
     * on use put in the site's media/, and every page written again.
     */
    public function pluginsChanged(): void
    {
        if (!$this->hasPlugins()) {
            return;
        }
        $this->pluginsRead();
        $this->rebuildSite();
    }

    /**
     * After the plugins' folders were read again (Plugins::reread, PluginFiles under its lock): what
     * this request had of them is forgotten (their parts, types and scripts), nothing written.
     */
    public function pluginsRead(): void
    {
        if (!$this->hasPlugins()) {
            return;
        }
        $this->pluginPartsNow = null;
        $this->pluginDisplaysNow = null;
        $this->displaysUsable = [];
        $this->data = $this->plugins->resolve()['data'];
        $this->scriptFiles = null;
        $this->scriptsCopied = false;
    }

    /**
     * The plugins as GET /api/plugins lists them (plugins.md §3): those that are on with parts say,
     * for each part, how many pages use it (and on the site), and which pages use any of them, for
     * the check before turning one off (nocode-plugins.md §4.5). Without parts, rows as before.
     *
     * @return list<array<string, mixed>>
     */
    public function pluginList(): array
    {
        $list = $this->plugins->resolve()['list'];
        $users = null;
        foreach ($list as $i => $row) {
            if (($row['state'] ?? null) !== 'on' || !isset($row['parts']) || !$this->takesParts()) {
                continue;
            }
            $users ??= $this->partUsers();
            $pages = [];
            foreach ($row['parts'] as $j => $part) {
                $uses = $users[$part['name']] ?? [];
                $list[$i]['parts'][$j] += ['uses' => count($uses), 'usesLive' => count(array_filter($uses, static fn (array $w): bool => $w['published'] || $w['scheduled']))];
                foreach ($uses as $page => $where) {
                    $pages[(string) $page] = ($pages[(string) $page] ?? false) || $where['published'] || $where['scheduled'];
                }
            }
            $list[$i]['pages'] = [];
            foreach ($pages as $page => $live) {
                $list[$i]['pages'][] = ['id' => $page, 'title' => $this->titleOfPage($page), 'live' => $live];
            }
        }
        // How many drafts the forms' rules made in each plugin's types that no one has looked at yet
        // (nocode-plugins.md §5.9; the review of ⑤b, 中-1): said before it is turned off or deleted, as
        // they stay unseen (and uncounted) while its types are gone. Only for those that have some.
        $typeIds = array_values(array_unique(array_merge([], ...array_map(static fn (array $row): array => array_column($row['types'] ?? [], 'id'), $list))));
        $drafts = $this->ruleDraftsByType($typeIds);
        foreach ($drafts === [] ? [] : $list as $i => $row) {
            $n = array_sum(array_map(static fn (array $t): int => $drafts[$t['id']] ?? 0, $row['types'] ?? []));
            if ($n > 0) {
                $list[$i]['ruleDrafts'] = $n;
            }
        }
        // The rules an admin turned off one by one on the rules' screen (nocode-plugins.md §5.10): each says
        // "off", for the plugins' screen to say so beside what the plugin declares. The list is the admins'
        // (Standalone::ROUTES), as the rules' screen is. Where what is turned off cannot be read (a table of
        // that name this did not make), none is said: the list still answers.
        try {
            $offs = $this->plugins->ruleOffs();
        } catch (\Throwable) {
            $offs = [];
        }
        foreach ($offs === [] ? [] : $list as $i => $row) {
            foreach ($row['rules'] ?? [] as $j => $rule) {
                if (is_string($rule['id'] ?? null) && isset($offs[$row['id']][$rule['id']])) {
                    $list[$i]['rules'][$j]['off'] = true;
                }
            }
        }
        return $list;
    }

    /** The most drafts of one type counted for the list (more is said as this many: no more need be read). */
    private const RULE_DRAFTS_SHOWN = 10_000;

    /**
     * The drafts the forms' rules made (FormRules' rule_entries, rules.md §3.3) not published nor in the
     * bin, of each of the plugins' data types $typeIds (only those: none asked without plugins' types).
     * Each read by the range of its page ids (data-<type>-…), which the key's index finds, and up to
     * RULE_DRAFTS_SHOWN (the second review of ⑤b, 情報: an expression on every id read all the table).
     *
     * @param list<string> $typeIds
     * @return array<string, int>
     */
    private function ruleDraftsByType(array $typeIds): array
    {
        if ($typeIds === [] || $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'rule_entries'")->fetchColumn() === false) {
            return [];
        }
        $q = $this->db->prepare('SELECT COUNT(*) FROM (SELECT 1 FROM rule_entries e JOIN pages p ON p.id = e.page
            WHERE e.page >= ? AND e.page < ? AND p.published IS NULL AND e.page NOT IN (SELECT id FROM deleted_pages) LIMIT ' . self::RULE_DRAFTS_SHOWN . ') AS drafts');
        $out = [];
        foreach ($typeIds as $type) {
            // data-<type>- up to data-<type>. ("." comes after "-"): the drafts of that type alone.
            $q->execute([Data::PREFIX . $type . '-', Data::PREFIX . $type . '.']);
            $out[(string) $type] = (int) $q->fetchColumn();
        }
        return $out;
    }

    /** A page's title as the lists say it (a header or footer by its name, a part by the name it shows). */
    private function titleOfPage(string $pageId): string
    {
        return $this->describeForMedia($pageId)['title'];
    }

    /**
     * The parts of the plugins that are on, by name (Plugins::resolve, nocode-plugins.md §4.5): none
     * without plugins, or where the site takes no parts of its own (behind a front, §8 の 14).
     *
     * @return array<string, array<string, mixed>>
     */
    private function pluginParts(): array
    {
        if (!$this->hasPlugins() || !$this->takesParts()) {
            return [];
        }
        return $this->pluginPartsNow ??= $this->plugins->resolve()['parts'];
    }

    // ------------------------------------------------------------ the plugins' displays (display-templates.md)

    /**
     * The displays of the plugins that are on, by name (Plugins::resolve): none without plugins, or where
     * the site takes no parts (behind a front: a plugin with displays does not read there, §4).
     *
     * @return array<string, array<string, mixed>>
     */
    private function pluginDisplays(): array
    {
        if (!$this->hasPlugins() || !$this->takesParts()) {
            return [];
        }
        return $this->pluginDisplaysNow ??= $this->plugins->resolve()['displays'];
    }

    private function displays(): Displays
    {
        return $this->displaysApi ??= new Displays($this->format);
    }

    /**
     * The display $name for a list of the type $typeId, when it can be used (display-templates.md §2.3,
     * §3): a plugin that is on has it, for that very type, which the site declares; its definition reads
     * as it was checked (its hash) and keeps a display's rules with the type's fields as they are now.
     * Checked once a request for each name and type (the definition read once, every thing filled from
     * it); null otherwise, and the list is written as if it named none (and the page says so,
     * displayProblemsIn).
     *
     * @return array{def: Document, fields: array<string, string>, declaration: array<string, array<string, mixed>>}|null
     */
    private function usableDisplay(string $name, string $typeId): ?array
    {
        $key = $name . "\0" . $typeId;
        if (array_key_exists($key, $this->displaysUsable)) {
            return $this->displaysUsable[$key];
        }
        $display = $this->pluginDisplays()[$name] ?? null;
        $type = $this->hasData() ? $this->data->type($typeId) : null;
        return $this->displaysUsable[$key] = $this->fitDisplay($name, $display, $typeId, $type, true);
    }

    /**
     * usableDisplay's check, of a display as a plugin has it ($display, null for none) and the type as
     * declared ($type, null for none): what writes with it, or null. $log: one that does not fit is logged.
     *
     * @return array{def: Document, fields: array<string, string>, declaration: array<string, array<string, mixed>>}|null
     */
    private function fitDisplay(string $name, ?array $display, string $typeId, ?array $type, bool $log): ?array
    {
        if ($display === null || $display['type'] !== $typeId || $type === null || ($source = Plugins::partSource($display)) === null) {
            return null;
        }
        try {
            $def = $this->format->parse($source);
            $problem = $this->displays()->displayProblem($def, $display['fields'], $type['fields']);
            if ($problem === null) {
                return ['def' => $def, 'fields' => $display['fields'], 'declaration' => $type['fields']];
            }
            if ($log) {
                error_log('wge: the display ' . $name . ' of the plugin ' . $display['plugin'] . ' does not fit the type ' . $typeId . ' now: ' . $problem['message']);
            }
        } catch (SourceError) {
            // As one not there.
        }
        return null;
    }

    /**
     * The lists (Collection) of the published pages that the types $after (null: none) and the plugins'
     * displays $afterDisplays (Plugins::resolve's, by name) would write as empty frames, or without the
     * display they name, and that the types and displays now ($before, $beforeDisplays) do not: for the look
     * of putting a version of the types back (site-settings.md §6.2.3). Only a list that is not an empty frame
     * now, said once, with one reason: the empty frame's (Data::emptyListWhy: type, group, table, logos) when
     * it would be written as one; else "display", when its display can be used now and not then. By page in
     * the order of their ids, each page's lists in their order. Things of data types and pages that cannot be
     * read are passed over. Reads, writes nothing.
     *
     * Bounded (the review of #312: the look read every such page whole, twice, and kept every list): the ids
     * are read first, then each page once, its lists looked at with both; the first $limit lists are kept and
     * all are counted ("total"). Once $seconds have gone by, the pages left are not read ("complete": false,
     * and the total is of the pages read).
     *
     * @param array<string, array<string, mixed>> $beforeDisplays
     * @param array<string, array<string, mixed>> $afterDisplays
     * @return array{lists: list<array{id: string, title: string, type: string, reason: string, display?: string}>, total: int, complete: bool}
     */
    public function listsLostWith(?Data $before, array $beforeDisplays, ?Data $after, array $afterDisplays, int $limit = 20, float $seconds = 5.0): array
    {
        if ($this->site === null) {
            return ['lists' => [], 'total' => 0, 'complete' => true];
        }
        $started = hrtime(true);
        // Behind a front a display is never used (pluginDisplays): the lists are written as naming none.
        if (!$this->takesParts()) {
            $beforeDisplays = $afterDisplays = [];
        }
        $ids = $this->db->query("SELECT p.id FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published
            WHERE p.id NOT LIKE 'data-%' AND p.id NOT IN (SELECT id FROM deleted_pages) AND instr(v.source, '<Collection') > 0 ORDER BY p.id")->fetchAll(PDO::FETCH_COLUMN);
        $read = $this->db->prepare('SELECT v.source, m.title FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published LEFT JOIN page_meta m ON m.id = p.id WHERE p.id = ?');
        // Whether a display fits, checked once a look for each side, name and type (fitDisplay parses it).
        $fits = [];
        $usable = function (string $side, string $name, string $typeId, ?Data $data, array $displays) use (&$fits): bool {
            return $fits[$side . "\0" . $name . "\0" . $typeId] ??= $this->fitDisplay($name, $displays[$name] ?? null, $typeId, $data?->type($typeId), false) !== null;
        };
        $lists = [];
        $total = 0;
        $complete = true;
        $last = count($ids) - 1;
        foreach ($ids as $i => $id) {
            $read->execute([(string) $id]);
            $r = $read->fetch(PDO::FETCH_ASSOC);
            $read->closeCursor();
            try {
                $doc = is_array($r) ? $this->format->parse((string) $r['source']) : null;
            } catch (SourceError) {
                $doc = null;
            }
            if ($doc !== null) {
                $title = mb_substr((string) $r['title'], 0, 200);
                $walk = function (array $nodes) use (&$walk, &$lists, &$total, $id, $title, $limit, $before, $beforeDisplays, $after, $afterDisplays, $usable): void {
                    foreach ($nodes as $n) {
                        if ($n->type === 'Collection') {
                            $props = array_filter($n->props, 'is_string');
                            $typeId = $props['type'] ?? '';
                            $name = $props['display'] ?? null;
                            $was = $name !== null && $usable('before', $name, $typeId, $before, $beforeDisplays);
                            $will = $name !== null && $usable('after', $name, $typeId, $after, $afterDisplays);
                            $whyNow = $before === null ? 'type' : $before->emptyListWhy($props, $was);
                            $whyThen = $after === null ? 'type' : $after->emptyListWhy($props, $will);
                            // Only a list not written as an empty frame now; an empty frame says more than its
                            // display not being used, so the list is said once.
                            $reason = $whyNow !== null ? null : ($whyThen ?? ($was && !$will ? 'display' : null));
                            if ($reason !== null) {
                                if (count($lists) < $limit) {
                                    $lists[] = ['id' => (string) $id, 'title' => $title, 'type' => $typeId, 'reason' => $reason] + ($name === null ? [] : ['display' => $name]);
                                }
                                $total++;
                            }
                        } elseif ($n->type !== 'text' && $n->type !== 'comment' && $n->children !== null) {
                            $walk($n->children);
                        }
                    }
                };
                $walk($doc->children);
                $walk = null;
            }
            unset($r, $doc);
            if ($i < $last && (hrtime(true) - $started) / 1e9 >= $seconds) {
                $complete = false;
                break;
            }
        }
        return ['lists' => $lists, 'total' => $total, 'complete' => $complete];
    }

    /**
     * What writes each thing of a list with the display it names (Data::render's $display), or null when
     * it names none or one that cannot be used (usableDisplay). Each thing: the definition filled with its
     * values (Displays::fillDisplay: its words as words, a picture only an uploaded one, an address only as
     * the data takes it), its addresses then made relative to the page as a card's are ($relative, after:
     * the data's ../media/… and /… are what fillDisplay takes), written by the renderer as any source.
     */
    private function displayWriter(array $props, \Closure $relative, string $lang): ?\Closure
    {
        $name = $props['display'] ?? null;
        $usable = is_string($name) && is_string($props['type'] ?? null) ? $this->usableDisplay($name, $props['type']) : null;
        if ($usable === null) {
            return null;
        }
        return function (array $values, string $title, int $level, string $indent) use ($usable, $relative, $lang): string {
            $doc = $this->displays()->fillDisplay($usable['def'], $usable['fields'], $values, $usable['declaration'], $level, $title);
            $this->relativeIn($doc, $relative);
            return $this->renderer->renderFragment($doc, $indent, false, $lang);
        };
    }

    /** Rewrites, in place, each address of $node and below it (the attributes of type url) by $relative. */
    private function relativeIn(Node $node, \Closure $relative): void
    {
        if ($this->urlAttrs === null) {
            $this->urlAttrs = [];
            foreach ($this->format->schema()['components'] as $c) {
                foreach ($c['attributes'] ?? [] as $a) {
                    if (($a['type'] ?? null) === 'url') {
                        $this->urlAttrs[$c['name']][] = $a['name'];
                    }
                }
            }
        }
        foreach ($this->urlAttrs[$node->type] ?? [] as $attr) {
            if (is_string($node->props[$attr] ?? null)) {
                $node->props[$attr] = $relative($node->props[$attr]);
            }
        }
        foreach ($node->children ?? [] as $child) {
            $this->relativeIn($child, $relative);
        }
    }

    /**
     * The lists of $doc (a page, a post, a header or footer, as written) that name a display that cannot
     * be used (usableDisplay), each display once, as notePartProblems keeps them: {code: display-missing,
     * display}. Those lists are written as if they named none (display-templates.md §3).
     *
     * @return list<array{code: string, display: string}>
     */
    private function displayProblemsIn(Document $doc): array
    {
        $out = [];
        $walk = function (array $list) use (&$walk, &$out): void {
            foreach ($list as $n) {
                if ($n->type === 'Collection' && is_string($n->props['display'] ?? null)) {
                    $name = $n->props['display'];
                    if (!isset($out[$name]) && $this->usableDisplay($name, (string) ($n->props['type'] ?? '')) === null) {
                        $out[$name] = ['code' => 'display-missing', 'display' => $name];
                    }
                } elseif ($n->type !== 'text' && $n->type !== 'comment' && $n->children !== null) {
                    $walk($n->children);
                }
            }
        };
        $walk($doc->children);
        return array_values($out);
    }

    /**
     * The parts of the plugins that are on, for the editor (GET /api/pages "pluginParts", only when
     * there is one): each with its names, its definition, the plugin it is of, and how many pages
     * use it. The editor places them as the site's own and never opens one to edit (§4.1).
     *
     * @return list<array<string, mixed>>
     */
    private function listPluginParts(): array
    {
        $out = [];
        $users = null;
        foreach ($this->pluginParts() as $name => $part) {
            // Read as it was checked (its hash), or left out: the editor draws it as one not there.
            $source = Plugins::partSource($part);
            if ($source === null) {
                continue;
            }
            $users ??= $this->partUsers();
            $uses = $users[$name] ?? [];
            $out[] = [
                'name' => (string) $name,
                'label' => $part['label'],
                'slots' => $part['slots'],
                'source' => $source,
                'plugin' => ['id' => $part['plugin'], 'name' => $part['pluginName']],
                'uses' => count($uses),
                'usesLive' => count(array_filter($uses, static fn (array $w): bool => $w['published'] || $w['scheduled'])),
            ];
        }
        return $out;
    }

    /**
     * The pages that use any of the parts $names, for the check before a plugin is updated from the
     * screen without them (PluginFiles): each with its title and whether it is on the site.
     *
     * @param list<string> $names
     * @return list<array{id: string, title: string, live: bool}>
     */
    public function pagesUsingParts(array $names): array
    {
        if ($names === [] || !$this->takesParts()) {
            return [];
        }
        $users = $this->partUsers();
        $pages = [];
        foreach ($names as $name) {
            foreach ($users[$name] ?? [] as $page => $where) {
                $pages[(string) $page] = ($pages[(string) $page] ?? false) || $where['published'] || $where['scheduled'];
            }
        }
        $out = [];
        foreach ($pages as $page => $live) {
            $out[] = ['id' => (string) $page, 'title' => $this->titleOfPage((string) $page), 'live' => $live];
        }
        return $out;
    }

    /**
     * The parts the site's people made, as an export offers them (PluginFiles, nocode-plugins.md
     * §4.3): each with its names, whether it is published, and its published source (null: never).
     *
     * @return list<array<string, mixed>>
     */
    public function userPartsForExport(): array
    {
        return $this->takesParts() ? $this->listUserParts() : [];
    }

    /**
     * A site's own part as taking a plugin into the site judges it (nocode-plugins.md §4.9): null when
     * the site takes no parts or the name is not one a site part may have; else whether it is there
     * (loaded), in the bin, its draft's revision and source, and whether it is published.
     *
     * @return array{loaded: bool, deleted: bool, revision: int, source: ?string, published: bool}|null
     */
    public function partDraft(string $name): ?array
    {
        $id = Site::PART_PREFIX . $name;
        if (!$this->takesParts() || !$this->isUserPart($id)) {
            return null;
        }
        $q = $this->db->prepare('SELECT draft_source, draft_revision, published FROM pages WHERE id = ?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['loaded' => false, 'deleted' => false, 'revision' => 0, 'source' => null, 'published' => false];
        }
        return ['loaded' => true, 'deleted' => $this->isDeleted($id), 'revision' => (int) $row['draft_revision'], 'source' => is_string($row['draft_source']) ? $row['draft_source'] : null, 'published' => $row['published'] !== null];
    }

    /**
     * POST /api/plugins/{id}/disable with {copy: true} (nocode-plugins.md §4.5, §8 の 6 A): each part
     * of the plugin becomes the site's own part of the same name, published with the plugin's
     * definition and names, and the plugin is turned off, in one write; then every page is written
     * again, as each now names the site's part with the same definition: the published pages come
     * out as they were. Refused (and the plugin stays on) when a page of one of those names is there,
     * in the bin too.
     */
    private function copyPartsAndDisable(string $id): array
    {
        if (!$this->takesParts()) {
            return self::reply(404, ['ok' => false, 'reason' => 'not-found']);
        }
        $parts = array_filter($this->pluginParts(), static fn (array $p): bool => $p['plugin'] === $id);
        // The definitions as they were checked (read now); one that is not is not copied, as it is not used.
        $sources = array_filter(array_map(static fn (array $p): ?string => Plugins::partSource($p), $parts), 'is_string');
        $parts = array_intersect_key($parts, $sources);
        $copied = [];
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $taken = array_values(array_filter(array_keys($parts), fn (int|string $name): bool => $this->isLoaded(Site::PART_PREFIX . $name)));
            if ($taken !== []) {
                $this->db->exec('ROLLBACK');
                return self::reply(409, ['ok' => false, 'reason' => 'part-exists', 'parts' => array_map('strval', $taken)]);
            }
            $forgotten = [];
            $refused = $this->plugins->disable($id, $forgotten);
            if ($refused !== null) {
                $this->db->exec('ROLLBACK');
                return self::reply($refused[0], $refused[1]);
            }
            foreach ($parts as $name => $part) {
                $pageId = Site::PART_PREFIX . $name;
                (new PageStore($this->db, $pageId, $this->now))->importPublished($sources[$name]);
                $this->setPartMeta($pageId, $part['label'], $part['slots']);
                $this->noteUsedSlots($pageId, $sources[$name]);
                $copied[] = (string) $name;
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            $this->partMetaThere = null;
            throw $e;
        }
        $this->pluginsChanged();
        $list = $this->pluginList();
        return self::reply(200, ['ok' => true, 'copied' => $copied, 'plugins' => $list, 'offToo' => self::offToo($forgotten, $list)]);
    }

    /**
     * Puts the pictures and PDFs the parts and displays of the plugins that are on use in the site's
     * media/, as one sent from the editor (saveMedia: named by their hash, told by their bytes): checked
     * again as they are read, so a file changed in the plugin's folder since is not put.
     */
    private function addPluginMedia(): void
    {
        $done = [];
        foreach ([...array_values($this->pluginParts()), ...array_values($this->pluginDisplays())] as $part) {
            foreach (array_keys($part['media']) as $name) {
                $name = (string) $name;
                if (isset($done[$name]) || is_file($this->siteDir . '/media/' . $name)) {
                    continue;
                }
                $done[$name] = true;
                $path = $part['dir'] . '/media/' . $name;
                $bytes = is_link($part['dir'] . '/media') || is_link($path) || !is_file($path) ? null : @file_get_contents($path);
                if (Plugins::mediaProblem($name, $bytes === false ? null : $bytes) !== null) {
                    error_log('wge: the picture ' . $name . ' of the plugin ' . $part['plugin'] . ' is not there as it was checked; not put in media/');
                    continue;
                }
                // Held to what mediaProblem held it to, so only the folder (full, say) is left to refuse
                // it: said in the log and in what --rebuild says it could not write (the review of #260, low 2).
                [$status] = $this->saveMedia(['data' => base64_encode((string) $bytes), 'kind' => str_ends_with($name, '.pdf') ? 'document' : 'image']);
                if ($status !== 200) {
                    error_log('wge: the picture ' . $name . ' of the plugin ' . $part['plugin'] . ' could not be put in media/ (' . $status . ')');
                    $this->notWritten[] = 'media/' . $name;
                }
            }
        }
    }

    /**
     * The scripts of the plugins that are on, each with where it goes in the site, its hash for the
     * page (integrity) and a version for caches. A file that cannot be read is left out.
     *
     * @return list<array{path: string, on: string, bytes: string, integrity: string, v: string}>
     */
    private function scriptFiles(): array
    {
        if ($this->scriptFiles !== null) {
            return $this->scriptFiles;
        }
        $files = [];
        foreach ($this->hasPlugins() ? $this->plugins->resolve()['scripts'] : [] as $s) {
            // WGE's own come with the bytes checked against what WGE ships (plugins.md §9).
            $bytes = $s['bytes'] ?? @file_get_contents($s['path']);
            if ($bytes === false) {
                error_log('wge: cannot read the script ' . $s['plugin'] . '/' . $s['file']);
                continue;
            }
            $files[] = [
                'path' => self::SCRIPTS_DIR . $s['plugin'] . '/' . $s['file'],
                'on' => $s['on'],
                'bytes' => $bytes,
                'integrity' => 'sha384-' . base64_encode(hash('sha384', $bytes, true)),
                'v' => substr(hash('sha256', $bytes), 0, 16),
            ];
        }
        return $this->scriptFiles = $files;
    }

    /**
     * Copies the scripts that are on into the site, and removes those that are not any more (only
     * files WGE wrote are touched, site.md §4). Once a request is enough.
     */
    private function copyScripts(): void
    {
        if ($this->site === null || $this->scriptsCopied) {
            return;
        }
        $this->scriptsCopied = true;
        $wanted = [];
        foreach ($this->scriptFiles() as $f) {
            $wanted[$f['path']] = true;
            $this->writeOwned($f['path'], '', $f['bytes']);
        }
        $q = $this->db->prepare("SELECT path FROM site_files WHERE page = '' AND substr(path, 1, ?) = ?");
        $q->execute([strlen(self::SCRIPTS_DIR), self::SCRIPTS_DIR]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $path) {
            if (!isset($wanted[(string) $path])) {
                $this->removeOwned((string) $path);
            }
        }
    }

    /**
     * What a page loads of the plugins' scripts (rendering.md §7.9): those for pages with a list of
     * data, when it has one, those for pages with a menu that folds (Nav narrow="menu", plugins.md
     * §8.4), when it or its header or footer has one, and those for all pages (§8.6: every page this
     * asks for). Nothing ([]) otherwise, so a page is as before. Plugins::MAX_PAGE_SCRIPTS at most (the
     * renderer takes no more): Plugins::resolve() keeps the scripts of the plugins on within it (one past
     * it waits, plugins.md §8.6.1 の 5), so the cut below is a guard only, logged if ever reached.
     */
    private function pageScripts(Document $doc, int|string $depth, ?Document ...$parts): array
    {
        $menu = self::has($doc, self::isMenu(...)) || array_filter($parts, static fn (?Document $p): bool => $p !== null && self::has($p, self::isMenu(...))) !== [];
        $collection = self::hasCollection($doc);
        $files = array_values(array_filter($this->scriptFiles(), static fn (array $f): bool => ($f['on'] === 'collection' && $collection) || ($f['on'] === 'nav' && $menu) || $f['on'] === 'all'));
        if ($files === []) {
            return [];
        }
        if (count($files) > Plugins::MAX_PAGE_SCRIPTS) {
            error_log('wge: a page loads ' . Plugins::MAX_PAGE_SCRIPTS . ' of the plugins\' scripts at most; left out: ' . implode(', ', array_column(array_slice($files, Plugins::MAX_PAGE_SCRIPTS), 'path')));
            $files = array_slice($files, 0, Plugins::MAX_PAGE_SCRIPTS);
        }
        $this->copyScripts();
        $up = Site::up($depth);
        return [
            'source' => $this->scriptSource(),
            'files' => array_map(static fn (array $f): array => ['src' => $up . $f['path'] . '?v=' . $f['v'], 'integrity' => $f['integrity']], $files),
        ];
    }

    // The site's folder of scripts when its address is known (scripts from elsewhere on it are not
    // let in either); else this origin.
    private function scriptSource(): string
    {
        if ($this->siteUrl !== null) {
            $source = rtrim($this->siteUrl, '/') . '/' . self::SCRIPTS_DIR;
            if (Renderer::validScriptSource($source)) {
                return $source;
            }
        }
        return "'self'";
    }

    // ------------------------------------------------------------ Search Console, Google Analytics and Google Tag Manager (analytics.md, tag-manager.md)

    /**
     * What a page $depth folders down says of Google (rendering.md §5): Search Console's token on the
     * site's top page ($top), and Google Analytics or Google Tag Manager on every page. None on pages
     * not for everyone (an edition being prepared, only searched away from, or private: editions.md
     * §5.1), nor the token in a past edition's folder (not the site's top). [] without them: the page
     * as before.
     *
     * @return array<string, mixed>
     */
    private function googleHead(int|string $depth, bool $top): array
    {
        if ($this->noindex) {
            return [];
        }
        $head = [];
        if ($top && !$this->past && $this->verification !== null) {
            $head['verification'] = $this->verification;
        }
        // Only once the site's file is there: a page never loads one WGE could not write.
        if ($this->analytics !== null && $this->writeGoogleFile(Site::ANALYTICS_FILE, Site::ANALYTICS_HEADER, Site::analyticsScript($this->analytics))) {
            $head['analytics'] = Site::analyticsHead($this->analytics, $depth);
        }
        if ($this->tagManager !== null && $this->writeGoogleFile(Site::TAG_MANAGER_FILE, Site::TAG_MANAGER_HEADER, Site::tagManagerScript())) {
            $head['tagManager'] = Site::tagManagerHead($this->tagManager, $depth);
        }
        return $head;
    }

    // ------------------------------------------------------------ structured data (rendering.md §5.1)

    /**
     * What the site's top page ($top) says of itself for search engines: that it is the site's
     * (WebSite; its name and address are the head's). Not in a past edition's folder (not the site's
     * top). The renderer writes it only with the site's URL and name, and never with noindex.
     *
     * @return array<string, mixed>
     */
    private function siteData(bool $top): array
    {
        return $top && !$this->past ? ['structuredData' => ['type' => 'WebSite']] : [];
    }

    /**
     * What a post of the blog says of itself for search engines (BlogPosting): its date, the time its
     * live version was published when that is a later day than its date (in the site's time zone), and
     * the way to the blog's contents ($blogUrl), as the post's own link back does. [] without the
     * blog's URL or a date: the post as before.
     *
     * @return array<string, mixed>
     */
    private function postData(string $pageId, string $date, ?string $blogUrl): array
    {
        // Only values the renderer takes: a value it refuses would keep the post from being written.
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($this->blog === null || $this->blog->title() === '' || $blogUrl === null || preg_match('#^https?://[^\s"<>]+$#D', $blogUrl) !== 1 || $day === false || $day->format('Y-m-d') !== $date) {
            return [];
        }
        $data = ['type' => 'BlogPosting', 'datePublished' => $date];
        // When the live version was published: stored with it, so writing the post again (another post
        // published, a header changed, --rebuild) never changes it. A post published the day it is
        // dated, or before (dated ahead), says only its date.
        $q = $this->db->prepare('SELECT v.at FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published WHERE p.id = ?');
        $q->execute([$pageId]);
        $at = $q->fetchColumn();
        if ($at !== false && $at !== null) {
            // The site's time zone; without publishing at a set time (Schedules.php not loaded), its default.
            $when = (new \DateTimeImmutable('@' . intdiv((int) $at, 1000)))->setTimezone(new \DateTimeZone($this->schedules?->timeZone() ?? 'Asia/Tokyo'));
            if ($when->format('Y-m-d') > $date) {
                $data['dateModified'] = $when->format('Y-m-d\TH:i:sP');
            }
        }
        $data['breadcrumb'] = [['name' => $this->blog->title(), 'url' => rtrim($blogUrl, '/') . '/']];
        // The post's author and publisher, the site (rendering.md §5.1.3.1): by the name its <title> is
        // given (a blog alone's; a site's in the blog's language, its main one: blogLang), its top the address.
        $name = $this->titleName($this->blogLang());
        if ($name !== '' && $this->siteUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $this->siteUrl) === 1) {
            $data['publisher'] = ['name' => $name, 'url' => rtrim($this->siteUrl, '/') . '/'];
        }
        return ['structuredData' => $data];
    }

    /**
     * Writes a file that sets Google Analytics or Google Tag Manager up ($path, whose first line is
     * $header), once a request: in a site of pages as a file of its ledger (site.md §4: never over one
     * WGE did not write), elsewhere (a blog alone) as its style.css is. Whether it is there.
     */
    private function writeGoogleFile(string $path, string $header, string $bytes): bool
    {
        if (isset($this->googleWritten[$path])) {
            return $this->googleWritten[$path];
        }
        if ($this->site !== null) {
            return $this->googleWritten[$path] = $this->writeOwned($path, '', $bytes);
        }
        $file = $this->siteDir . '/' . $path;
        if (file_exists($file) && !str_starts_with((string) @file_get_contents($file, false, null, 0, strlen($header)), $header)) {
            error_log('wge: not writing ' . $path . ': a file WGE did not write is there');
            return $this->googleWritten[$path] = false;
        }
        return $this->googleWritten[$path] = $this->writeAtomically($file, $bytes);
    }

    /**
     * When every page is written again (rebuildSite): each file is written again with the first page
     * that loads it (a site with nothing published gets none, and stays one whose kind may change,
     * site-settings.md §3.2), or taken away when its setting is off or the pages are not for everyone
     * (only one WGE wrote).
     */
    private function syncGoogleFiles(): void
    {
        $this->googleWritten = [];
        foreach ([[Site::ANALYTICS_FILE, Site::ANALYTICS_HEADER, $this->analytics], [Site::TAG_MANAGER_FILE, Site::TAG_MANAGER_HEADER, $this->tagManager]] as [$path, $header, $on]) {
            if ($on !== null && !$this->noindex) {
                continue;
            }
            if ($this->site !== null) {
                $this->removeOwned($path);
                continue;
            }
            $file = $this->siteDir . '/' . $path;
            if (is_file($file) && str_starts_with((string) @file_get_contents($file, false, null, 0, strlen($header)), $header)) {
                unlink($file);
                if ((scandir(dirname($file)) ?: []) === ['.', '..']) {
                    rmdir(dirname($file));
                }
            }
        }
    }

    private static function hasCollection(Node $node): bool
    {
        return self::has($node, static fn (Node $n): bool => $n->type === 'Collection');
    }

    // The page at $path marked in the menus that ask for it (Nav current="auto", rendering.md §7.13).
    private static function markCurrentIn(?string $path, int|string $depth, ?Document ...$docs): void
    {
        foreach ($docs as $doc) {
            if ($doc !== null) {
                Site::markCurrent($doc, $path, $depth);
            }
        }
    }

    private static function isMenu(Node $node): bool
    {
        return $node->type === 'Nav' && ($node->props['narrow'] ?? null) === 'menu';
    }

    /** Whether $node or a node in it is as $is says. */
    private static function has(Node $node, \Closure $is): bool
    {
        if ($is($node)) {
            return true;
        }
        foreach ($node->children ?? [] as $child) {
            if (self::has($child, $is)) {
                return true;
            }
        }
        return false;
    }

    // A page's contact forms send where formAction says, made from the page's id (forms.md §3).
    private function formsIn(Renderer $renderer, string $pageId): Renderer
    {
        return $this->formAction === null ? $renderer : $renderer->withFormAction(fn (array $props): ?string => ($this->formAction)($pageId, $props));
    }

    // ------------------------------------------------------------ data (data.md)

    /** Whether things of data types are kept: a site with types declared. */
    private function hasData(): bool
    {
        return $this->data !== null && $this->site !== null;
    }

    /** [type, key] when $pageId is a thing of a declared type (data.md §3), else null. */
    private function entryOf(string $pageId): ?array
    {
        return $this->hasData() ? $this->data->entryOf($pageId) : null;
    }

    /**
     * Whether $pageId is kept for things: never a page nor a post once types are declared. Without
     * the declaration (types.json taken away), a thing already kept is still left out of the pages,
     * the posts, the blog's contents, its feed and the sitemap, and is not opened: its content is
     * JSON, which starts with "{" and so can never be a page's source (data.md §7).
     */
    private function isEntryId(string $pageId): bool
    {
        if (!Data::reserved($pageId)) {
            return false;
        }
        if ($this->hasData()) {
            return true;
        }
        $q = $this->db->prepare('SELECT draft_source FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        $source = $q->fetchColumn();
        return is_string($source) && str_starts_with(ltrim($source, "\u{FEFF} \t\r\n"), '{');
    }

    // A thing's content must read back against its type, as a page's source must (checkSource).
    private function checkEntrySource(string $type, mixed $source): ?array
    {
        if (!is_string($source) || strlen($source) > self::MAX_SOURCE || !mb_check_encoding($source, 'UTF-8')) {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        // Translations in the site's other languages (i18n.md §6); none without languages.
        $problem = Data::checkEntry($this->data->type($type), $source, array_slice($this->langs() ?? [], 1));
        return $problem === null ? null : self::reply(422, ['ok' => false, 'reason' => 'invalid'] + $problem);
    }

    /**
     * The things (deleted ones left out), each with its draft's content: of one type, or all of
     * them, in the declared order of the types and each type's own order.
     *
     * @return list<array{id: string, type: string, key: string, values: array<string, mixed>, source: string, title: string, published: int|null, savedAt: int|null}>
     */
    private function entryRows(?string $only = null): array
    {
        $rows = $this->db->query("SELECT id, draft_source, published, draft_saved_at FROM pages WHERE id LIKE 'data-%' AND id NOT IN (SELECT id FROM deleted_pages)")->fetchAll(PDO::FETCH_ASSOC);
        $byType = [];
        foreach ($rows as $r) {
            $of = $this->data->entryOf((string) $r['id']);
            if ($of === null || ($only !== null && $of[0] !== $only)) {
                continue;
            }
            $type = $this->data->type($of[0]);
            $byType[$of[0]][] = [
                'id' => (string) $r['id'],
                'type' => $of[0],
                'key' => $of[1],
                'values' => Data::valuesOf((string) $r['draft_source']),
                'source' => (string) $r['draft_source'],
                'title' => Data::titleOf($type, (string) $r['draft_source']),
                'published' => $r['published'] === null ? null : (int) $r['published'],
                'savedAt' => $r['draft_saved_at'] === null ? null : (int) $r['draft_saved_at'],
            ];
        }
        $all = [];
        foreach ($this->data->typeIds() as $id) {
            array_push($all, ...$this->data->sorted($id, $byType[$id] ?? []));
        }
        return $all;
    }

    /**
     * With languages, each says the languages its draft lacks a translation in (i18n.md §6).
     *
     * @return list<array{id: string, type: string, key: string, title: string, published: bool, savedAt: int|null, untranslated?: list<string>}>
     */
    private function listEntries(): array
    {
        $others = array_slice($this->langs() ?? [], 1);
        return array_map(fn (array $e): array => ['id' => $e['id'], 'type' => $e['type'], 'key' => $e['key'], 'title' => $e['title'], 'published' => $e['published'] !== null, 'savedAt' => $e['savedAt']]
            + ($this->langs() !== null ? ['untranslated' => Data::untranslated($this->data->type($e['type']), $e['source'], $others)] : []), $this->entryRows());
    }

    /** @return list<array{id: string, type: string, key: string, title: string, deletedAt: int}> */
    private function listDeletedEntries(): array
    {
        $rows = $this->db->query("SELECT d.id, d.at, p.draft_source FROM deleted_pages d JOIN pages p ON p.id = d.id WHERE d.id LIKE 'data-%' ORDER BY d.at DESC, d.id")->fetchAll(PDO::FETCH_ASSOC);
        $list = [];
        foreach ($rows as $r) {
            $of = $this->data->entryOf((string) $r['id']);
            if ($of !== null) {
                $list[] = ['id' => (string) $r['id'], 'type' => $of[0], 'key' => $of[1], 'title' => Data::titleOf($this->data->type($of[0]), (string) $r['draft_source']), 'deletedAt' => (int) $r['at']];
            }
        }
        return $list;
    }

    /**
     * The published things of a type, in its order, with their published content: what a
     * Collection lists (data.md §4).
     *
     * @return list<array{id: string, values: array<string, mixed>}>
     */
    private function publishedEntries(string $type): array
    {
        if (!$this->data->has($type)) {
            return [];
        }
        $q = $this->db->prepare("SELECT p.id, v.source FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published
            WHERE p.id LIKE ? ESCAPE '!' AND p.id NOT IN (SELECT id FROM deleted_pages)");
        $q->execute([str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Data::PREFIX . $type . '-') . '%']);
        $things = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $of = $this->data->entryOf((string) $r['id']);
            if ($of !== null && $of[0] === $type) {
                $things[] = ['id' => (string) $r['id'], 'values' => Data::valuesOf((string) $r['source']), 'tr' => Data::translationsOf((string) $r['source'])];
            }
        }
        return $this->data->sorted($type, $things);
    }

    // The renderer for a page $depth folders down, written at $path (null for a post): with types
    // declared, each Collection in it is filled with its published things, their pictures and links
    // made relative to the page, and a link to a thing listed on this page is its anchor alone
    // (data.md §9.4). The published things of each type are read once for the page. A site's page in
    // $lang (with languages, i18n.md §6, §7) has the list's words in its language, and a page in
    // another language than the main one its values and links in that language where they are.
    private function rendererAt(int|string $depth, ?string $path = null, ?string $lang = null): Renderer
    {
        if (!$this->hasData()) {
            return $this->renderer;
        }
        $up = Site::up($depth);
        $read = [];
        $published = function (string $type) use (&$read): array {
            return $read[$type] ??= $this->publishedEntries($type);
        };
        $translate = $lang !== null && $lang !== $this->langs()[0] ? $lang : null;
        $relative = static fn (string $value): string => Site::relative($value, $up);
        return $this->renderer->withCollection(fn (array $props, string $indent): ?string => $this->data->render(
            $props,
            $published,
            $indent,
            $relative,
            $path,
            lang: $lang ?? 'ja',
            translate: $translate,
            pageIn: $translate === null ? null : fn (string $page): string => $this->translatedPath($page, $translate),
            // A plugin's display the list names (display-templates.md §3): only when it can be used.
            display: isset($props['display']) ? $this->displayWriter($props, $relative, $lang ?? 'ja') : null,
        ));
    }

    /**
     * Where a link to the page written at $path goes from a page in $lang (i18n.md §6): that page's
     * translation in $lang when it is on the site, else $path. The page is the one on the site at
     * $path, else one that goes there when published: one not deleted first, then a deleted one,
     * whose translation may still be on the site (§2).
     */
    private function translatedPath(string $path, string $lang): string
    {
        $q = $this->db->prepare("SELECT page FROM site_files WHERE path = ? AND page != ''");
        $q->execute([$path]);
        $pages = $q->fetchAll(PDO::FETCH_COLUMN);
        if ($pages === []) {
            $q = $this->db->prepare('SELECT id FROM page_meta WHERE path = ? ORDER BY id IN (SELECT id FROM deleted_pages), id');
            $q->execute([$path]);
            $pages = $q->fetchAll(PDO::FETCH_COLUMN);
        }
        $q = $this->db->prepare('SELECT id FROM page_lang WHERE "of" = ? AND lang = ? AND id NOT IN (SELECT id FROM deleted_pages)');
        foreach ($pages as $page) {
            $q->execute([(string) $page, $lang]);
            $translation = $q->fetchColumn();
            $live = $translation === false ? null : $this->livePath((string) $translation);
            if ($live !== null) {
                return $live;
            }
        }
        return $path;
    }

    // After a thing is published or taken back: every published page and post again, since any of
    // them may list it (as after the header or footer, site.md §5).
    private function rewriteForData(): void
    {
        $this->rewriteAll();
        if ($this->withBlog()) {
            $this->rewritePosts();
        }
    }

    /** The header and footer (site.md §5): a site's, and since 2026-11-25 a blog's too (blog.md §8). */
    private function hasParts(): bool
    {
        return $this->site !== null || $this->blog !== null;
    }

    // A blog's parts are written in pages one folder down (its posts) and in its contents page;
    // only their pictures are rewritten for the contents page (Site::relink, blog.md §8).
    private function relink(Node $doc, int|string $depth): void
    {
        if ($this->site !== null) {
            $this->site->relink($doc, $depth);
            return;
        }
        $this->blogLinks ??= new Site($this->blog->title(), $this->format->schema());
        $this->blogLinks->relink($doc, $depth, false);
    }

    /**
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(string $method, string $path, string $body, array $headers): array
    {
        // Read again for each request: another may have changed them.
        $this->termsNow = null;
        $this->pluginPartsNow = null;
        $this->pluginDisplaysNow = null;
        $this->displaysUsable = [];
        $this->blogNow = null;
        $this->layoutTable = null;
        $this->titlesTable = null;
        $this->notSaved = [];
        // The language its editor names (x-wge-lang, admin-english.md §4.3), where it names one; else
        // what the entry set for this request (its cookie's, its browser's).
        $named = Words::langOf($headers[Words::HEADER] ?? null);
        $said = $named === null ? null : Words::speak(Words::in($named));
        try {
            $reply = $this->route($method, $path, $body, $headers);
            // Done, but a file of the site could not be written whole (the folder full, say): each is
            // left as it was, and the answer says which (the editor says so after a publish). What was
            // done (a version published) stays done: publishing again writes them.
            if ($this->notSaved !== [] && $reply[0] < 300 && ($reply[1]['ok'] ?? null) === true) {
                $reply[1]['unsaved'] = Rewrites::names($this->notSaved);
            }
            return $reply;
        } catch (PageDeleted) {
            // Restored from the list of deleted pages, it opens again (blog.md §2).
            return self::reply(404, ['ok' => false, 'reason' => 'deleted']);
        } catch (PageNotLoaded) {
            // Every page is created by load first.
            return self::reply(404, ['ok' => false, 'reason' => 'not-loaded']);
        } catch (\PDOException) {
            return self::reply(500, ['ok' => false, 'reason' => 'storage']);
        } finally {
            if ($named !== null) {
                Words::speak($said);
            }
        }
    }

    private function route(string $method, string $path, string $body, array $headers): array
    {
        // A site that points its own name at 127.0.0.1 (DNS rebinding) would be same-origin
        // with this API and could send the headers checked below; its Host header gives it away.
        if ($this->hosts !== null && !in_array(strtolower($headers['host'] ?? ''), $this->hosts, true)) {
            return self::reply(403, ['ok' => false, 'reason' => 'forbidden']);
        }
        if ($method === 'GET' && $path === '/api/ping') {
            // Pages whose time has come, while cron has stopped or never ran (operations.md §1.2).
            $this->catchUp();
            return self::reply(200, ['ok' => true] + ($this->siteUrl !== null ? ['siteUrl' => $this->siteUrl] : []) + ($this->blog !== null ? ['blog' => true, 'blogTitle' => $this->blog->title()] : [])
                + ($this->site !== null ? ['site' => true, 'siteName' => $this->site->name()] : []) + ($this->hasParts() ? ['parts' => true] : [])
                + ($this->hasData() ? ['types' => $this->data->forEditor()] : []) + ($this->hasPlugins() ? ['plugins' => true] : [])
                + ($this->langs() !== null ? ['langs' => $this->langs()] : []) + ($this->edition !== null ? ['edition' => $this->edition] : [])
                // The site's time zone, for the editor's "today" (a new post's date; site-settings.md §12).
                + ($this->schedules !== null ? ['timeZone' => $this->schedules->timeZone()] : [])
                // Raw HTML of admins, where the operator allowed it (rendering.md §7.23).
                + ($this->rawHtmlOn() ? ['rawHtml' => true] : [])
                // Links that show a draft to someone not signed in (editor-ux.md §3.15).
                + ($this->previewLinks && $this->site !== null ? ['previewLinks' => true] : []));
        }
        // The plugins and turning them on and off (plugins.md §3). Without a plugins folder, these are not here.
        if ($this->hasPlugins() && preg_match('#^/api/plugins(?:/(' . Plugins::ID . ')/(enable|disable))?$#D', $path, $m) === 1) {
            return $this->plugin($method, $m[1] ?? null, $m[2] ?? null, $body, $headers);
        }
        // The pages' schedules and cron's state (operations.md). Without them, these are not here.
        if ($this->schedules !== null && $path === '/api/schedules') {
            return $method === 'GET' ? $this->listSchedules() : self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        // The drafts not yet on the site, to publish together (editor-ux.md §3.17).
        if ($path === '/api/unpublished') {
            return $method === 'GET' ? self::reply(200, ['ok' => true, 'pages' => $this->listUnpublished()]) : self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        // Last year's year, its 令和 and the 第N回 still in the pages, for a new year's site (editor-ux.md §3.18).
        if (preg_match('#^/api/year-check/(\d{4})$#D', $path, $m) === 1) {
            return $method === 'GET' ? self::reply(200, ['ok' => true, 'year' => (int) $m[1], 'pages' => $this->yearCheck((int) $m[1])]) : self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        if ($this->cron !== null && $path === '/api/cron') {
            return $method === 'GET' ? self::reply(200, ['ok' => true] + $this->cron->status()) : self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        if ($this->backups !== null && $path === '/api/backups') {
            return $method === 'GET' ? $this->listBackups() : $this->takeBackup($body, $headers);
        }
        if ($this->backups !== null && preg_match('#^/api/backups/(' . Backups::ID . ')/restore$#D', $path, $m) === 1) {
            return $method === 'POST' ? $this->restoreBackup($m[1], $body, $headers) : self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        // The site's design: its fonts, drafted, published and taken back (design.md §5).
        if ($this->design !== null && preg_match('#^/api/design(?:/(draft|publish|undo-publish))?$#D', $path, $m) === 1) {
            return $this->designWay($method, $m[1] ?? null, $body, $headers);
        }
        if ($method === 'GET' && $path === '/api/pages') {
            // The header and footer are listed apart from the pages (site.md §5, blog.md §8).
            // Things of data types too, apart from both (data.md §3.1).
            $entries = $this->hasData() ? ['entries' => $this->listEntries()] : [];
            // The page for addresses not found too, apart from the pages, once it is made (site.md §11).
            $entries += $this->listNotFound();
            // The parts people made, apart from the header and footer, once there is one (nocode-plugins.md §2.6).
            $userParts = $this->takesParts() ? $this->listUserParts() : [];
            $entries += $userParts === [] ? [] : ['userParts' => $userParts];
            // The parts of the plugins that are on, once there is one (nocode-plugins.md §4.5).
            $pluginParts = $this->listPluginParts();
            $entries += $pluginParts === [] ? [] : ['pluginParts' => $pluginParts];
            // The styles of the plugins that are on, as style.css ends with them, for the preview (plugins.md §12.3).
            $pluginStyles = $this->hasPlugins() ? $this->plugins->styles() : [];
            $entries += $pluginStyles === [] ? [] : ['pluginStyles' => $pluginStyles];
            // The layouts, apart from both, once there is one (classic-theme-import.md §3.7.5).
            $layouts = $this->takesParts() ? $this->listLayouts() : [];
            $entries += $layouts === [] ? [] : ['layouts' => $layouts];
            // The published pages their parts do not go into as written, once there is one (nocode-plugins.md §2.5).
            $problems = $this->takesParts() ? $this->partProblems() : [];
            $entries += $problems === [] ? [] : ['partProblems' => $problems];
            if ($this->withBlog()) {
                return self::reply(200, ['ok' => true, 'pages' => $this->listPages(false, 'post'), 'sitePages' => $this->listPages(false, 'page'), 'parts' => $this->listParts()] + $entries);
            }
            return self::reply(200, ['ok' => true, 'pages' => $this->listPages(false)] + ($this->hasParts() ? ['parts' => $this->listParts()] : []) + $entries);
        }
        if ($method === 'GET' && $path === '/api/deleted-pages') {
            $entries = $this->hasData() ? ['entries' => $this->listDeletedEntries()] : [];
            if ($this->withBlog()) {
                $deleted = $this->listDeleted();
                return self::reply(200, ['ok' => true, 'pages' => array_values(array_filter($deleted, fn (array $p): bool => $this->isPost($p['id']))), 'sitePages' => array_values(array_filter($deleted, fn (array $p): bool => !$this->isPost($p['id'])))] + $entries);
            }
            return self::reply(200, ['ok' => true, 'pages' => $this->listDeleted()] + $entries);
        }
        // Requests to publish and their answers, the latest of each page (review.md §3).
        if ($method === 'GET' && $path === '/api/reviews') {
            // Each with how many Html of the version asked for go out as written (rendering.md §7.23.5).
            // A thing whose type is not declared now is not opened (data.md §7), so its request,
            // which no one could answer, is left out until the type is back (review.md §4.7).
            $reviews = array_map(fn (array $r): array => $r + (($n = $this->rawCountIn((string) $r['page'], (int) $r['version'])) > 0 ? ['rawHtml' => $n] : []),
                array_values(array_filter((new Reviews($this->db, $this->now))->list(self::actorOf($headers)),
                    fn (array $r): bool => $this->entryOf((string) $r['page']) !== null || !$this->isEntryId((string) $r['page']))));
            return self::reply(200, ['ok' => true, 'reviews' => $reviews]);
        }
        if ($path === '/api/media') {
            // The uploaded files, newest first, with where each is used (media.md §3).
            if ($method === 'GET' && $this->media !== null) {
                return self::reply(200, ['ok' => true, 'files' => $this->media->list($this->describeForMedia(...)), 'deletable' => $this->edition === null]);
            }
            if ($method !== 'POST') {
                return self::reply(405, ['ok' => false, 'reason' => 'method']);
            }
            [$problem, $input] = self::postInput($body, $headers);
            return $problem ?? $this->saveMedia($input);
        }
        // An uploaded file nothing uses, taken away (media.md §2.4). Never where the server keeps
        // editions: their folders share and copy the files, which one edition's data cannot see.
        if ($this->media !== null && preg_match('#^/api/media/(' . Media::FILE . ')/delete$#D', $path, $m) === 1) {
            if ($method !== 'POST') {
                return self::reply(405, ['ok' => false, 'reason' => 'method']);
            }
            [$problem] = self::postInput($body, $headers);
            if ($problem !== null) {
                return $problem;
            }
            if ($this->edition !== null) {
                return self::reply(409, ['ok' => false, 'reason' => 'edition']);
            }
            return self::reply(...$this->media->delete($m[1], $this->describeForMedia(...)));
        }
        // A blog's categories and tags (taxonomy.md §4). Not here where there are none (§2.2): not found, as before.
        if ($this->taxonomy() !== null && preg_match('#^/api/terms(?:/(\d{1,9})(?:/(delete))?)?$#D', $path, $m) === 1) {
            return $this->termsWay($method, isset($m[1]) ? (int) $m[1] : null, $m[2] ?? null, $body, $headers);
        }
        // Old addresses sent on (redirects.md §5). Not here where none are kept: not found, as before.
        if ($this->redirects() !== null && preg_match('#^/api/redirects(?:/(delete))?$#D', $path, $m) === 1) {
            return $this->redirectsWay($method, $m[1] ?? null, $body, $headers);
        }
        // A page's links that show its draft to someone not signed in (editor-ux.md §3.15): listed, made
        // and made unusable. Where they are not given (a front, an edition, a blog alone), not found.
        if ($this->previewLinks && $this->site !== null && preg_match('#^/api/pages/(' . self::PAGE_ID . ')/preview-links(?:/(\d{1,9})/revoke)?$#D', $path, $m) === 1) {
            return $this->previewLinksWay($method, $m[1], isset($m[2]) ? (int) $m[2] : null, $body, $headers);
        }
        if (preg_match('#^/api/pages/(' . self::PAGE_ID . ')/([a-z-]+)(?:/(\d{1,9}))?$#D', $path, $m) !== 1) {
            return self::reply(404, ['ok' => false, 'reason' => 'not-found']);
        }
        [, $pageId, $action] = $m;
        // With a blog, its contents page is made from the posts and never edited.
        if ($this->blog !== null && $this->site === null && $pageId === 'top') {
            return self::reply(404, ['ok' => false, 'reason' => 'not-found']);
        }
        // A site's or a blog's own parts are its header and footer only (and each language's, i18n.md §5).
        $isPart = $this->hasParts() && $this->isPart($pageId);
        if ($this->hasParts() && !$isPart && str_starts_with($pageId, Site::PART_PREFIX) && !($this->isNotFoundId($pageId) && $this->notFoundRoot() !== null)) {
            return self::reply(404, ['ok' => false, 'reason' => 'not-found']);
        }
        // With types declared, data-… are things of those types only (data.md §3).
        $entry = $this->entryOf($pageId);
        if ($entry === null && $this->isEntryId($pageId)) {
            return self::reply(404, ['ok' => false, 'reason' => 'not-found']);
        }
        $versionId = isset($m[3]) ? (int) $m[3] : null;
        $store = new PageStore($this->db, $pageId, $this->now);

        if ($method === 'GET') {
            // Writes are refused inside PageStore's write lock; a read only needs this.
            if ($this->isDeleted($pageId)) {
                throw new PageDeleted("page {$pageId} is deleted");
            }
            if ($action === 'versions' && $versionId === null) {
                return self::reply(200, ['ok' => true, 'versions' => $store->listVersions()]);
            }
            if ($action === 'versions') {
                $source = $store->getVersion($versionId);
                return $source === null
                    ? self::reply(404, ['ok' => false, 'reason' => 'not-found'])
                    : self::reply(200, ['ok' => true, 'source' => $source]);
            }
            // A part's: the pages its draft would change once published, and the Fills that would not fit (nocode-plugins.md §2.6).
            if ($action === 'impact' && $versionId === null && $this->isUserPart($pageId)) {
                return $this->partImpact($pageId);
            }
            // The contents of its Html an admin trusted to go out as written (rendering.md §7.23).
            if ($action === 'raw-html' && $versionId === null && $entry === null && $this->rawHtmlFor($pageId)) {
                return self::reply(200, ['ok' => true, 'trusted' => $this->rawTrusted($pageId)]);
            }
            // What load answers for a page that is there, read only (mcp.md §3): one not there is 404
            // not-loaded, never made, so that a key that may only read never makes a page.
            if ($action === 'draft' && $versionId === null) {
                return self::reply(200, ['ok' => true] + $store->current() + ['meta' => $this->loadedMeta($pageId, $entry, $isPart)]);
            }
            return self::reply(404, ['ok' => false, 'reason' => 'not-found']);
        }
        if ($method !== 'POST' || $versionId !== null) {
            return self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        [$problem, $input] = self::postInput($body, $headers);
        if ($problem !== null) {
            return $problem;
        }

        switch ($action) {
            // Publishing at a set time (operations.md §2), where schedules are set up.
            case 'schedule':
                if ($this->schedules !== null) {
                    return $this->schedulePage($pageId, $entry, $input);
                }
                break;
            case 'unschedule':
                if ($this->schedules !== null) {
                    return $this->schedules->remove($pageId) ? self::reply(200, ['ok' => true]) : self::reply(409, ['ok' => false, 'reason' => 'not-scheduled']);
                }
                break;
            // Asking for the draft to be published, taking it back, sending it back (review.md §3).
            case 'request':
            case 'withdraw':
            case 'reject':
                return $this->review($action, $store, $pageId, $entry, $input, $headers);
            // An admin trusts an Html's content to go out as written, or takes that back (rendering.md §7.23).
            case 'raw-html':
                if ($entry === null && $this->rawHtmlFor($pageId)) {
                    return $this->rawHtmlChange($store, $pageId, $input, $headers);
                }
                break;
            case 'load':
                $source = $input['initialSource'] ?? null;
                if ($entry !== null) {
                    return $this->loadEntry($store, $pageId, $entry[0], $source, $input);
                }
                if (($problem = $this->checkSource($source)) !== null) {
                    return $problem;
                }
                // Behind a front, a page is never made with a contact form (forms.md §8), nor anywhere with a Part
                // until the site has parts (part-closed); one made before opens.
                if (!$this->isLoaded($pageId) && ($closed = $this->closed($pageId, $source, 'save')) !== null) {
                    return $closed;
                }
                // A new page may come with its title and date (a new blog post), or a site's page with its path.
                $meta = $input['meta'] ?? null;
                // A part people make has names of its own instead (nocode-plugins.md §2.6).
                if ($this->isUserPart($pageId)) {
                    return $this->loadPart($store, $pageId, $source, $meta);
                }
                // The header and footer have no title nor path.
                if ($isPart && $meta !== null) {
                    return self::reply(409, ['ok' => false, 'reason' => 'part']);
                }
                // The page for addresses not found keeps its path and the main language (site.md §11),
                // and is made only where no other page has its path.
                if ($this->isNotFoundId($pageId)) {
                    if (is_array($meta) && ($this->wantsTranslation($meta) || (array_key_exists('path', $meta) && $meta['path'] !== Site::NOT_FOUND_PATH))) {
                        return self::reply(409, ['ok' => false, 'reason' => 'not-found-page']);
                    }
                    if (!$this->isLoaded($pageId) && ($problem = $this->checkPathFree($pageId, Site::NOT_FOUND_PATH)) !== null) {
                        return $problem;
                    }
                }
                // A translation is a site's page, never a post (i18n.md §2).
                $translation = $this->wantsTranslation($meta);
                // In a site with a blog, a new page given no path is a post (site.md §9).
                $post = !$translation && $this->withBlog() && is_array($meta) && !array_key_exists('path', $meta) && $pageId !== 'top' && !$this->isNotFoundId($pageId);
                if ($meta !== null && ($problem = $this->checkMeta($meta, $post)) !== null) {
                    return $problem;
                }
                // Once there are categories or tags, no new post is at their folders (taxonomy.md §2.6).
                if (!$this->isLoaded($pageId) && in_array($pageId, Taxonomy::FOLDERS, true) && ($this->site === null || $post) && $this->taxonomy()?->exists() === true) {
                    return self::reply(409, ['ok' => false, 'reason' => 'reserved-id']);
                }
                if ($translation) {
                    return $this->loadTranslation($store, $pageId, $source, $meta);
                }
                if ($meta !== null && $this->site !== null) {
                    // An id that has its title already is another page: never open it in its place.
                    if ($this->metaOf($pageId) !== null) {
                        return self::reply(409, ['ok' => false, 'reason' => 'exists']);
                    }
                    if (!$post && ($problem = $this->checkPathFree($pageId, $meta['path'] ?? null)) !== null) {
                        return $problem;
                    }
                }
                $state = $store->load($source);
                if ($meta !== null && $this->metaOf($pageId) === null) {
                    $this->setMeta($pageId, $meta['title'], $meta['date'] ?? '', $meta['description'] ?? '', $this->site !== null && !$post ? ($meta['path'] ?? null) : null);
                    // A redirect from the path a new page takes stops now (redirects.md §2: the page first).
                    if ($this->site !== null && !$post && isset($meta['path'])) {
                        $this->syncRedirects();
                    }
                }
                return self::reply(200, ['ok' => true] + $state + ['meta' => $this->pageMeta($pageId, $isPart)]);
            case 'draft':
                $source = $input['source'] ?? null;
                $base = $input['baseRevision'] ?? null;
                if (!is_int($base)) {
                    return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
                }
                if (($problem = $entry !== null ? $this->checkEntrySource($entry[0], $source) : $this->checkSource($source)) !== null) {
                    return $problem;
                }
                if ($entry === null && ($closed = $this->closed($pageId, $source, 'save')) !== null) {
                    return $closed;
                }
                return $this->result($store->saveDraft($source, $base));
            case 'meta':
                // A part people make: its names (nocode-plugins.md §2.6).
                if ($this->isUserPart($pageId)) {
                    return $this->partMeta($pageId, $input);
                }
                if ($isPart) {
                    return self::reply(409, ['ok' => false, 'reason' => 'part']);
                }
                // A thing's title is one of its fields (data.md §3).
                if ($entry !== null) {
                    return self::reply(409, ['ok' => false, 'reason' => 'entry']);
                }
                // The page for addresses not found stays at its path (site.md §11).
                if ($this->isNotFoundId($pageId) && array_key_exists('path', $input) && $input['path'] !== Site::NOT_FOUND_PATH) {
                    return self::reply(409, ['ok' => false, 'reason' => 'not-found-page']);
                }
                $post = $this->isPost($pageId);
                // A featured picture is a blog post's only (blog.md §15).
                if (array_key_exists('featured', $input) && !$this->isBlogPost($pageId)) {
                    return self::reply(422, ['ok' => false, 'reason' => 'invalid-featured']);
                }
                if (($problem = $this->checkMeta($input, $post)) !== null) {
                    return $problem;
                }
                // Written without a layout or with the one of its kind (§8.3 の 3), where the site takes layouts.
                $layout = $input['layout'] ?? null;
                if (array_key_exists('layout', $input) && (!$this->takesParts() || !in_array($layout, ['none', 'auto'], true) || $this->isNotFoundId($pageId))) {
                    return self::reply(422, ['ok' => false, 'reason' => 'invalid-layout']);
                }
                $published = $store->publishedSource();
                $path = $this->site !== null && !$post ? ($input['path'] ?? null) : null;
                if (($problem = $this->checkPathFree($pageId, $path)) !== null) {
                    return $problem;
                }
                // Without "description" (or a site's "path", "featured", "seoTitle", "noindex"), the one kept stays.
                $this->setMeta($pageId, $input['title'], $input['date'] ?? '', $input['description'] ?? null, $path, $input['featured'] ?? null, $input['seoTitle'] ?? null, $input['noindex'] ?? null);
                if (is_string($layout)) {
                    $this->setLayout($pageId, $layout);
                }
                // A new path takes effect when the page is next published (site.md §3), so a published
                // page is written again where it is now.
                if ($published !== null) {
                    $this->writeSite($pageId, $published);
                    // Its new title or date shows in the posts next to it, which may be others now.
                    if ($this->isBlogPost($pageId)) {
                        $this->rewriteBlogPosts();
                    }
                }
                $this->writeBlog();
                if ($published !== null && $this->isBlogPost($pageId)) {
                    $this->rewriteBlogLists(false);
                }
                // A redirect from the path it takes stops now, before it is published there (redirects.md §2).
                if ($path !== null) {
                    $this->syncRedirects();
                }
                return self::reply(200, ['ok' => true, 'meta' => $this->metaOf($pageId)]);
            case 'publish':
                // A request named: published only while the draft is the version asked for (review.md §3).
                if (array_key_exists('request', $input)) {
                    return $this->publishRequested($pageId, $input, $headers);
                }
                $revision = $input['revision'] ?? null;
                if (!is_int($revision)) {
                    return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
                }
                if ($entry !== null) {
                    return $this->publishEntry($store, $pageId, $entry[0], $revision);
                }
                // Behind a front, a draft saved with a contact form before is not published (forms.md §8), nor one
                // with a Part anywhere (part-closed).
                if (($closed = $this->closed($pageId, $this->draftAt($pageId, $revision), 'publish')) !== null) {
                    return $closed;
                }
                // A site's page is not published over a file WGE did not write (site.md §4).
                if ($this->site !== null && !$this->isPost($pageId) && ($problem = $this->checkWritable($pageId)) !== null) {
                    return $problem;
                }
                $result = $store->publish($revision);
                if ($result['ok']) {
                    // A translation is now as new as the original's version on the site (i18n.md §2).
                    if ($this->langs() !== null && ($t = $this->translationOf($pageId)) !== null) {
                        $this->db->prepare('UPDATE page_lang SET based_on = (SELECT published FROM pages WHERE id = ?) WHERE id = ?')->execute([$t['of'], $pageId]);
                    }
                    // The posts' layout published: the posts' titles go to its PostTitle (§8.3 の 2).
                    $this->afterPublished($pageId);
                    $this->writeSite($pageId, $store->publishedSource(), true);
                    $this->rewritePartners($pageId);
                    // The posts on either side now link to it (blog.md §10).
                    if ($this->isBlogPost($pageId)) {
                        $this->rewriteBlogPosts();
                    }
                    $this->writeBlog();
                    // The pages that list the latest posts or the categories (§8.3 の 6).
                    if ($this->isBlogPost($pageId)) {
                        $this->rewriteBlogLists(false);
                    }
                    // Its old address, and those that lead to it, go on to where it is now (redirects.md §2).
                    $this->syncRedirects();
                }
                return $this->result($result);
            case 'undo-publish':
                $id = $input['versionId'] ?? null;
                // "unpublish": back to not published at all, not to the version before.
                $unpublish = $input['unpublish'] ?? false;
                if (!is_int($id) || !is_bool($unpublish)) {
                    return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
                }
                // A part people make is not taken off the site while a page on it (or waiting for its
                // time) uses it (nocode-plugins.md §2.6): going back to a version before is taking it off
                // when there is none.
                if ($this->isUserPart($pageId) && $this->takesOff($pageId, $id, $unpublish) && ($users = $this->partUsedBy($pageId, true)) !== []) {
                    return self::reply(409, ['ok' => false, 'reason' => 'part-in-use', 'pages' => $users]);
                }
                // Going back to a version before is publishing that one again: one whose Parts cannot be
                // expanded now (a part deleted or taken off the site since) is refused as its publish would
                // be (409, its code as the reason). Taking the page off the site is never refused.
                if ($this->takesParts() && $entry === null && !$unpublish && ($back = $this->versionBefore($pageId, $id)) !== null
                    && ($refused = $this->partProblem($pageId, $back, 'publish')) !== null) {
                    return self::reply(409, $refused[1]);
                }
                $result = $store->undoPublish($id, $unpublish);
                if ($result['ok'] && $entry !== null) {
                    $this->rewriteForData();
                } elseif ($result['ok']) {
                    $this->writeSite($pageId, $store->publishedSource());
                    $this->rewritePartners($pageId);
                    if ($this->isBlogPost($pageId)) {
                        $this->rewriteBlogPosts();
                    }
                    $this->writeBlog();
                    if ($this->isBlogPost($pageId)) {
                        $this->rewriteBlogLists(false);
                    }
                    $this->syncRedirects();
                }
                return $this->result($result);
            case 'delete':
                // The site's own first page stays (without a blog, the editor opens it by default).
                if ($pageId === 'top') {
                    return self::reply(409, ['ok' => false, 'reason' => 'top']);
                }
                // A part people make, once no page uses it (its draft, published or waiting version;
                // nocode-plugins.md §2.6 and §8 の 6). Published, it is taken off the site first.
                if ($this->isUserPart($pageId)) {
                    if (!$this->isLoaded($pageId)) {
                        throw new PageNotLoaded("page {$pageId} is not loaded");
                    }
                    $users = $this->partUsedBy($pageId, false);
                    return $users !== [] ? self::reply(409, ['ok' => false, 'reason' => 'part-in-use', 'pages' => $users]) : $this->result($store->delete());
                }
                if ($isPart) {
                    return self::reply(409, ['ok' => false, 'reason' => 'part']);
                }
                // As the header and footer, it is made once and stays (site.md §11); it can be taken off the site.
                if ($this->isNotFoundId($pageId)) {
                    return self::reply(409, ['ok' => false, 'reason' => 'not-found-page']);
                }
                // A published page is taken back first, so nothing on the site changes here. Its links
                // that show its draft go with it, never back with a restore (editor-ux.md §3.15).
                $deleted = $this->result($store->delete());
                if ($this->previewLinks && $deleted[0] === 200) {
                    (new PreviewLinks($this->db, $this->now))->revokeAll($pageId);
                }
                return $deleted;
            case 'restore':
                return $this->result($store->restore());
            // A post's categories and tags, all at once (taxonomy.md §4). Where there are none, not found as before.
            case 'terms':
                $taxonomy = $this->taxonomy();
                if ($taxonomy === null) {
                    break;
                }
                if (!$this->isLoaded($pageId)) {
                    throw new PageNotLoaded("page {$pageId} is not loaded");
                }
                if ($this->isDeleted($pageId)) {
                    throw new PageDeleted("page {$pageId} is deleted");
                }
                if (!$this->isBlogPost($pageId)) {
                    return self::reply(409, ['ok' => false, 'reason' => 'not-post']);
                }
                $result = $taxonomy->assign($pageId, $input['categories'] ?? null, $input['tags'] ?? null);
                $this->termsNow = null;
                $this->blogNow = null;
                if (!$result['ok']) {
                    return self::reply($result['reason'] === 'bad-request' ? 400 : 422, $result);
                }
                // A published post shows them, and the pages of its categories and tags list it.
                $published = $store->publishedSource();
                if ($published !== null) {
                    $this->writeSite($pageId, $published);
                    $this->writeBlog();
                    // The pages that list the categories and tags, the posts with them too (§8.3 の 6).
                    $this->rewriteBlogLists(true);
                    // A category's or tag's page may be written or taken away now.
                    $this->syncRedirects();
                }
                return self::reply(200, $result);
        }
        return self::reply(404, ['ok' => false, 'reason' => 'not-found']);
    }

    /**
     * The names load answers with for a page that is there, and GET …/draft the same (mcp.md §3): none
     * for a thing of a data type (its title is one of its fields: loadEntry), a part people made its
     * name and slots (loadPart), any other page its title and the rest (pageMeta).
     */
    private function loadedMeta(string $pageId, ?array $entry, bool $isPart): ?array
    {
        if ($entry !== null) {
            return null;
        }
        if ($this->isUserPart($pageId)) {
            return $this->partMetaOf($pageId);
        }
        return $this->pageMeta($pageId, $isPart);
    }

    // A page's names as load answers them. A site's page opened without its title yet (the top page,
    // opened directly) gets the fields filled as it is written now, so its title and path can be set
    // in the editor.
    private function pageMeta(string $pageId, bool $isPart): ?array
    {
        $kept = $this->metaOf($pageId);
        if ($kept === null && $this->site !== null && !$isPart && !$this->isPost($pageId)) {
            $kept = ['title' => self::TITLES[$pageId] ?? $pageId, 'date' => '', 'description' => '', 'path' => $this->pathOf($pageId), 'livePath' => $this->livePath($pageId)] + ($this->withBlog() ? ['kind' => 'page'] : []) + $this->langFields($pageId);
        }
        return $kept;
    }

    // A thing is made with "create": true (its id must be new, deleted ones too) or opened as it is.
    // It has no title nor path of its own (data.md §3).
    private function loadEntry(PageStore $store, string $pageId, string $type, mixed $source, array $input): array
    {
        if (array_key_exists('meta', $input)) {
            return self::reply(409, ['ok' => false, 'reason' => 'entry']);
        }
        $create = $input['create'] ?? false;
        if (!is_bool($create)) {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        if (($problem = $this->checkEntrySource($type, $source)) !== null) {
            return $problem;
        }
        $q = $this->db->prepare('SELECT 1 FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        $there = $q->fetchColumn() !== false;
        // Closed before load writes: an open read makes it fail at once on another's write lock (operations.md §8.2).
        $q->closeCursor();
        if ($create && $there) {
            return self::reply(409, ['ok' => false, 'reason' => 'exists']);
        }
        // Opening one that is not there (a mistyped address) makes nothing (data.md §3).
        if (!$create && !$there) {
            return self::reply(404, ['ok' => false, 'reason' => 'not-loaded']);
        }
        return self::reply(200, ['ok' => true] + $store->load($source) + ['meta' => null]);
    }

    /**
     * A thing made as a draft by the server itself (a contact form's rule, FormRules.php): as "load"
     * with "create" makes one from the editor, its content checked against its type, its id new (the
     * bin's too). Never published. 404 no-type where $type is not a declared type of this site.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function createEntry(string $type, string $key, string $source): array
    {
        $pageId = Data::PREFIX . $type . '-' . $key;
        if (preg_match('#^' . self::PAGE_ID . '$#D', $pageId) !== 1 || ($this->entryOf($pageId)[0] ?? null) !== $type) {
            return self::reply(404, ['ok' => false, 'reason' => 'no-type']);
        }
        try {
            return $this->loadEntry(new PageStore($this->db, $pageId, $this->now), $pageId, $type, $source, ['create' => true]);
        } catch (\PDOException) {
            return self::reply(500, ['ok' => false, 'reason' => 'storage']);
        }
    }

    /**
     * A thing of a declared type as the notices of a request name it (mail.md §14, review.md §4.7):
     * its type's name and the title of the version asked for, $version ("企画：合成の夕べ", "（タイトルなし）"
     * without one), never of what was written since (anyone who edits may retitle the draft). The draft's
     * without a version. Null for anything else, which is named as before. In $words, the language of
     * whoever reads the notice (admin-english.md §4.4), never that of the request; without them, Japanese.
     */
    public function entryTitle(string $pageId, ?int $version = null, ?Words $words = null): ?string
    {
        $of = $this->entryOf($pageId);
        $type = $of === null ? null : $this->data->type($of[0]);
        if ($type === null) {
            return null;
        }
        $q = $version === null
            ? $this->db->prepare('SELECT draft_source FROM pages WHERE id = ?')
            : $this->db->prepare('SELECT source FROM versions WHERE page = ? AND id = ?');
        $q->execute($version === null ? [$pageId] : [$pageId, $version]);
        $title = Data::titleOf($type, (string) $q->fetchColumn());
        return self::entryNamed($words ?? Words::in('ja'), $type['label'], $title);
    }

    /** A thing by its type's name and its title ("企画：合成の夕べ"), said without one when it has none. */
    private static function entryNamed(Words $words, string $type, string $title): string
    {
        return $title !== '' ? $words->t('api.entry.title', ['type' => $type, 'title' => $title]) : $words->t('api.entry.no-title', ['type' => $type]);
    }

    // Publishing needs the required fields (the title's too); a draft may be without them.
    private function publishEntry(PageStore $store, string $pageId, string $type, int $revision): array
    {
        $q = $this->db->prepare('SELECT draft_source, draft_revision FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        // Closed before publishing (operations.md §8.2).
        $q->closeCursor();
        if ($row !== false && (int) $row['draft_revision'] === $revision) {
            $missing = Data::firstMissing($this->data->type($type), (string) $row['draft_source']);
            if ($missing !== null) {
                return self::reply(409, ['ok' => false, 'reason' => 'incomplete', 'field' => $missing]);
            }
        }
        $result = $store->publish($revision);
        if ($result['ok']) {
            $this->rewriteForData();
        }
        return $this->result($result);
    }

    // ------------------------------------------------------------ requests to publish (review.md)

    /**
     * Who asks, as what stands in front of Api says (review.md §4): a front signs x-svc-actor
     * (Front.php checks it), and Standalone puts the name signed in there over anything a browser
     * sent. "" when no one is named (a front that names no one, router.php without one).
     */
    private static function actorOf(array $headers): string
    {
        $actor = $headers['x-svc-actor'] ?? '';
        return is_string($actor) && preg_match('/^[\x21-\x7e]{1,128}$/D', $actor) === 1 ? $actor : '';
    }

    private function review(string $action, PageStore $store, string $pageId, ?array $entry, array $input, array $headers): array
    {
        if ($this->isDeleted($pageId)) {
            throw new PageDeleted("page {$pageId} is deleted");
        }
        $reviews = new Reviews($this->db, $this->now);
        $actor = self::actorOf($headers);
        if ($action === 'request') {
            $revision = $input['revision'] ?? null;
            $note = Reviews::text($input['note'] ?? '', false);
            if (!is_int($revision) || $note === null) {
                return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
            }
            // A thing of a data type is asked for as a page is, with what its form needs to publish it:
            // its required fields and title, read from the draft in the same write lock (review.md §4.7).
            $type = $entry === null ? null : $this->data->type($entry[0]);
            $refuse = $type === null ? null : static fn (string $source): ?array => ($missing = Data::firstMissing($type, $source)) === null
                ? null
                : ['reason' => 'incomplete', 'field' => $missing];
            return $this->result($reviews->request($store, $pageId, $revision, $note, $actor, $refuse));
        }
        // Taking back and sending back name the request seen, so an older screen never answers a newer one.
        $id = $input['request'] ?? null;
        $reason = $action === 'reject' ? Reviews::text($input['reason'] ?? null, true) : '';
        if (!is_int($id) || $reason === null) {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        $result = $action === 'withdraw' ? $reviews->withdraw($pageId, $id, $actor) : $reviews->reject($pageId, $id, $reason, $actor);
        return self::reply($result['ok'] ? 200 : ($result['reason'] === 'not-yours' ? 403 : 409), $result);
    }

    // Publishing what was asked for: the request must be the one open, and the draft (at the revision
    // seen) still the version asked for. It is then published exactly as "publish" without a request
    // publishes, and the request is answered by the one who published it.
    private function publishRequested(string $pageId, array $input, array $headers): array
    {
        $id = $input['request'];
        $revision = $input['revision'] ?? null;
        if (!is_int($id) || !is_int($revision)) {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        if ($this->isDeleted($pageId)) {
            throw new PageDeleted("page {$pageId} is deleted");
        }
        $reviews = new Reviews($this->db, $this->now);
        if (($problem = $reviews->checkPublish($pageId, $id, $revision)) !== null) {
            return self::reply(409, $problem);
        }
        unset($input['request']);
        [$status, $reply] = $this->route('POST', "/api/pages/{$pageId}/publish", json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $headers);
        if ($status === 200) {
            $reviews->published($pageId, $id, self::actorOf($headers));
            $reply['review'] = $reviews->of($pageId, self::actorOf($headers));
        }
        return [$status, $reply];
    }

    // ------------------------------------------------------------ publishing at a set time (operations.md §2)

    private function nowMs(): int
    {
        return $this->now !== null ? ($this->now)() : (int) floor(microtime(true) * 1000);
    }

    // POST …/schedule with the draft's revision that was seen and a local time ("at"): that draft
    // goes out then, even if the draft moves on meanwhile (the editor says so).
    private function schedulePage(string $pageId, ?array $entry, array $input): array
    {
        $revision = $input['revision'] ?? null;
        $at = $input['at'] ?? null;
        if (!is_int($revision) || !is_string($at)) {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        $ms = $this->schedules->parseLocal($at);
        if ($ms === null) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid-time']);
        }
        $now = $this->nowMs();
        if (($why = Schedules::problemWith($ms, $now)) !== null) {
            return self::reply(422, ['ok' => false, 'reason' => $why, 'now' => $this->schedules->local($now)]);
        }
        if ($this->isDeleted($pageId)) {
            throw new PageDeleted("page {$pageId} is deleted");
        }
        // The draft and its revision read together: what is kept is what was seen.
        $q = $this->db->prepare('SELECT draft_source, draft_revision, draft_saved_at FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        // Closed before the schedule is written (operations.md §8.2).
        $q->closeCursor();
        if ($row === false) {
            throw new PageNotLoaded("page {$pageId} is not loaded");
        }
        if ((int) $row['draft_revision'] !== $revision) {
            return self::reply(409, ['ok' => false, 'reason' => 'stale', 'draft' => ['source' => (string) $row['draft_source'], 'revision' => (int) $row['draft_revision'], 'savedAt' => $row['draft_saved_at'] === null ? null : (int) $row['draft_saved_at']]]);
        }
        // What publishing would refuse is refused now too, not only at the time.
        if ($entry === null && ($closed = $this->closed($pageId, (string) $row['draft_source'], 'publish')) !== null) {
            return $closed;
        }
        if (($problem = $this->cannotPublish($pageId, $entry, (string) $row['draft_source'])) !== null) {
            return self::reply(409, $problem);
        }
        $this->schedules->set($pageId, $ms, $revision, (string) $row['draft_source'], $now);
        foreach ($this->schedules->all() as $s) {
            if ($s['page'] === $pageId) {
                return self::reply(200, ['ok' => true, 'scheduled' => $this->scheduleRow($s)]);
            }
        }
        return self::reply(500, ['ok' => false, 'reason' => 'storage']);
    }

    // What publishing $source would refuse: a thing without its required fields (publishEntry), or a
    // site's page over a file WGE did not write (site.md §4). Null when nothing.
    private function cannotPublish(string $pageId, ?array $entry, string $source): ?array
    {
        if ($entry !== null) {
            $missing = Data::firstMissing($this->data->type($entry[0]), $source);
            return $missing === null ? null : ['ok' => false, 'reason' => 'incomplete', 'field' => $missing];
        }
        if ($this->site !== null && !$this->isPost($pageId) && ($problem = $this->checkWritable($pageId)) !== null) {
            return $problem[1];
        }
        return null;
    }

    /** Whether $pageId waits for its time (the entry asks, to treat its title as a published one's). */
    public function isScheduled(string $pageId): bool
    {
        return $this->schedules !== null && Schedules::has($this->db, $pageId);
    }

    // GET /api/schedules: every page's schedule but deleted pages', with the site's time zone and its
    // time now (for the editor's field), and whether cron runs (it says when publishing may wait).
    private function listSchedules(): array
    {
        $now = $this->nowMs();
        $rows = [];
        foreach ($this->schedules->all() as $s) {
            if (!$this->isDeleted($s['page'])) {
                $rows[] = $this->scheduleRow($s);
            }
        }
        return self::reply(200, ['ok' => true, 'timeZone' => $this->schedules->timeZone(), 'now' => $this->schedules->local($now), 'schedules' => $rows]
            + ($this->cron !== null ? ['cron' => Cron::stateOf($this->db, $now)] : []));
    }

    // One schedule as the editor shows it: when (also as local time), the revision, whether the draft
    // moved on since ("newer"), whether a later publish left it nothing to do ("superseded"), and
    // why it could not be published at its time ("failed").
    private function scheduleRow(array $s): array
    {
        $page = $this->liveOf($s['page']) ?? [];
        return [
            'id' => $s['page'],
            'at' => $s['at'],
            'local' => $this->schedules->local($s['at']),
            'revision' => $s['revision'],
            'newer' => isset($page['draft_revision']) && (int) $page['draft_revision'] > $s['revision'],
            'superseded' => self::superseded($page, $s),
        ] + ($s['failed'] !== null ? ['failed' => $s['failed']] : []);
    }

    /** The draft's revision and the live version's revision and time; null for a page not there. */
    private function liveOf(string $pageId): ?array
    {
        $q = $this->db->prepare('SELECT p.draft_revision, v.revision AS live_revision, v.at AS live_at FROM pages p LEFT JOIN versions v ON v.page = p.id AND v.id = p.published WHERE p.id = ?');
        $q->execute([$pageId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    // Published after the schedule was made, its draft or a newer one: going out at its time would
    // only put an older version back.
    private static function superseded(array $page, array $s): bool
    {
        return ($page['live_at'] ?? null) !== null && (int) $page['live_at'] > $s['madeAt'] && (int) $page['live_revision'] >= $s['revision'];
    }

    /**
     * Publishes the pages whose time has come, at most $limit, each as the version that was
     * scheduled and the way "publish" does it: the page, the posts beside it, the contents page, the
     * feed and the sitemap (operations.md §2). Cron calls it, and ping while cron has stopped.
     * What became of each, for cron's record.
     *
     * @return list<array<string, mixed>>
     */
    public function publishDue(int $limit): array
    {
        if ($this->schedules === null) {
            return [];
        }
        $this->termsNow = null;
        $done = [];
        foreach ($this->schedules->due($this->nowMs(), $limit) as $s) {
            try {
                $done[] = ['id' => $s['page']] + $this->publishScheduled($s);
            } catch (PageNotLoaded) {
                // Deleted meanwhile (PageDeleted is one): it does not go out.
                $this->schedules->remove($s['page']);
                $done[] = ['id' => $s['page'], 'ok' => false, 'reason' => 'deleted'];
            }
        }
        return $done;
    }

    private function publishScheduled(array $s): array
    {
        // The pages one before this wrote saw the posts as they were then.
        $this->blogNow = null;
        $pageId = $s['page'];
        $page = $this->liveOf($pageId);
        if ($page === null || $this->isDeleted($pageId)) {
            throw new PageDeleted("page {$pageId} is not there");
        }
        if (self::superseded($page, $s)) {
            $this->schedules->remove($pageId);
            return ['ok' => false, 'reason' => 'superseded'];
        }
        $entry = $this->entryOf($pageId);
        // A thing of a type no longer declared, or a blog's contents page, is never published.
        if (($entry === null && $this->isEntryId($pageId)) || ($this->blog !== null && $this->site === null && $pageId === 'top')) {
            $this->schedules->fail($pageId, 'not-found');
            return ['ok' => false, 'reason' => 'not-found'];
        }
        if ($entry === null && ($closed = $this->closed($pageId, $s['source'], 'publish')) !== null) {
            $this->schedules->fail($pageId, $closed[1]['reason']);
            return ['ok' => false, 'reason' => $closed[1]['reason']];
        }
        if (($problem = $this->cannotPublish($pageId, $entry, $s['source'])) !== null) {
            $this->schedules->fail($pageId, $problem['reason']);
            return ['ok' => false, 'reason' => $problem['reason']];
        }
        $store = new PageStore($this->db, $pageId, $this->now);
        $result = $store->publishSource($s['source'], $s['revision'], fn (): bool => $this->schedules->claim($pageId, $s['at']));
        if (!$result['ok']) {
            return ['ok' => false, 'reason' => $result['reason']];
        }
        // From here as "publish" does (route(), case 'publish', and publishEntry). The tests compare
        // the files with those a publish writes, so the two cannot drift apart unseen.
        if ($entry !== null) {
            $this->rewriteForData();
            return ['ok' => true, 'version' => $result['version']['id']];
        }
        if ($this->langs() !== null && ($t = $this->translationOf($pageId)) !== null) {
            $this->db->prepare('UPDATE page_lang SET based_on = (SELECT published FROM pages WHERE id = ?) WHERE id = ?')->execute([$t['of'], $pageId]);
        }
        $this->afterPublished($pageId);
        $this->writeSite($pageId, $store->publishedSource(), true);
        $this->rewritePartners($pageId);
        if ($this->isBlogPost($pageId)) {
            $this->rewriteBlogPosts();
        }
        $this->writeBlog();
        if ($this->isBlogPost($pageId)) {
            $this->rewriteBlogLists(false);
        }
        $this->syncRedirects();
        return ['ok' => true, 'version' => $result['version']['id']];
    }

    // While cron has stopped or never ran (or there is none), opening the editor publishes a few of
    // the pages whose time has come (requirements §3.3). With none due, nothing is made nor written.
    // Then, as cron would, it writes a few of the published pages again (Rewrites::requestStep, site.md
    // §3.3): after a new version (out of its trial), and what a post's publishing left. And it takes the
    // day's backup (Backups::whenOpened: bounded for a request, never two at once, looked for at most
    // once an hour; operations.md §3.2). Where cron runs, none of these: cron does them.
    // With the entry's outbox, all of it once the answer is out (operations.md §1.2.1, #386): the ping
    // answers at once, and only when there is something to do is anything left for after it (else the
    // answer as it always was: left for after, it is sent whole and not compressed, Outbox::closing).
    // Cron's state is looked at again then, and the guard (the editions' lock, the site still where it
    // was opened, edition-rename.md §9.7) is asked then, not now, and held to the work's end. Without
    // an outbox (the tests, behind a front, router.php), before the answer, as before.
    private function catchUp(): void
    {
        if ($this->cronRuns()) {
            return;
        }
        if ($this->outbox === null) {
            $this->catchUpGuarded();
            return;
        }
        try {
            $due = $this->catchUpDue();
        } catch (\Throwable $e) {
            // (Not known now: left for after, where each part says what stopped it.)
            $due = true;
            error_log('wge: catching up on opening the editor: ' . Db::errorShown($e));
        }
        if (!$due) {
            return;
        }
        $this->outbox->add(function (): void {
            try {
                if (!$this->cronRuns()) {
                    $this->catchUpGuarded();
                }
            } catch (\Throwable $e) {
                error_log('wge: catching up on opening the editor: ' . Db::errorShown($e));
            }
        }, self::CATCH_UP_SECONDS);
    }

    /**
     * The seconds the catching up may take after the answer (Outbox::limit): the rewrite's (at most
     * Rewrites::REQUEST_SECONDS), the backup's (Backups::OPEN_BUDGET_MS), and a few pages published
     * (publishDue(5)) and the guard's look, with room.
     */
    private const CATCH_UP_SECONDS = 20;

    /** Whether cron runs (its last run recent), so that the editor leaves its work to it. */
    private function cronRuns(): bool
    {
        return $this->cron !== null && Cron::stateOf($this->db, $this->nowMs()) === 'ok';
    }

    /**
     * Whether catchUpNow() has anything to do: a page whose time has come, pages to write again, the
     * day's backup to look at. Read only (Schedules::hasDue, Rewrites::requestDue, Backups::openedDue).
     */
    private function catchUpDue(): bool
    {
        return ($this->schedules !== null && $this->schedules->hasDue($this->nowMs()))
            || ($this->rewrites !== null && $this->rewrites->requestDue())
            || ($this->backups !== null && $this->backups->openedDue());
    }

    // Where it is guarded (a server on its own that keeps editions, edition-rename.md §9.7): only while
    // the guard lets it, to its end; else nothing now (the next ping, or cron).
    private function catchUpGuarded(): void
    {
        $release = null;
        if ($this->catchUpGuard !== null) {
            $release = ($this->catchUpGuard)();
            if ($release === null) {
                return;
            }
        }
        try {
            $this->catchUpNow();
        } finally {
            if ($release !== null) {
                $release();
            }
        }
    }

    private function catchUpNow(): void
    {
        if ($this->schedules !== null) {
            try {
                $this->publishDue(5);
            } catch (\Throwable $e) {
                error_log('wge: publishing pages at their time: ' . Db::errorShown($e));
            }
        }
        if ($this->rewrites !== null) {
            $saved = count($this->notSaved);
            try {
                $this->rewrites->requestStep($this);
            } catch (\Throwable $e) {
                error_log('wge: writing the published pages again: ' . Db::errorShown($e));
            }
            // A file not written here stays in what is left (and the screens say the rewrite stopped).
            $this->notSaved = array_slice($this->notSaved, 0, $saved);
        }
        if ($this->backups !== null) {
            // Never in the editor's way: said in the server's log (never the database's own words, which
            // may name its user and host); tried again an hour on. Only when there is something to do.
            // (With the entry's outbox, this is already after the answer: catchUp.)
            try {
                if ($this->backups->openedDue()) {
                    $this->backups->whenOpened();
                }
            } catch (\Throwable $e) {
                error_log('wge: the day\'s backup, on opening the editor: ' . Db::errorShown($e));
            }
        }
    }

    // ------------------------------------------------------------ the backups (operations.md §3)

    // GET /api/backups: the backups, the newest first, what they take on the disk and how many are kept.
    private function listBackups(): array
    {
        return self::reply(200, ['ok' => true, 'backups' => $this->backups->list(), 'usage' => $this->backups->usage(), 'keep' => Backups::KEEP, 'daily' => $this->backups->dailyOn()]);
    }

    // POST /api/backups: one now (the pictures, if many, are finished by cron), then the old ones go.
    private function takeBackup(string $body, array $headers): array
    {
        [$problem] = self::postInput($body, $headers);
        if ($problem !== null) {
            return $problem;
        }
        $lock = $this->backups->lock();
        if ($lock === null) {
            return self::reply(409, ['ok' => false, 'reason' => 'busy']);
        }
        try {
            $taken = $this->backups->take('manual');
            // Never the one just taken, answered 200 (operations.md §3.2.1: after a clock ahead, it may be listed as the oldest).
            $this->backups->prune($taken['id']);
            return self::reply(200, ['ok' => true, 'backup' => $taken]);
        } catch (\Throwable $e) {
            error_log('wge: taking a backup: ' . $e->getMessage());
            return self::reply(500, ['ok' => false, 'reason' => 'backup-failed']);
        } finally {
            $this->backups->unlock($lock);
        }
    }

    // POST /api/backups/{id}/restore: the state now is kept first as a backup of its own (its copy of
    // the database read back and counted before anything changes), then the pages' tables and the
    // pictures are put back, and the site's folder is made what publishing that state writes.
    private function restoreBackup(string $id, string $body, array $headers): array
    {
        [$problem] = self::postInput($body, $headers);
        if ($problem !== null) {
            return $problem;
        }
        return $this->restoreFromBackup($id);
    }

    /**
     * A backup put back, as the screen asks it (POST /api/backups/<id>/restore) and the command line's
     * --restore-backup (standalone-entry.php, for when the screen cannot be opened): a backup of now
     * taken first, the tables of Backups::RESTORED put back and those of Backups::KEPT (the people,
     * their second step, the plugins' approvals) as they are, the pictures gone from media/ brought
     * back, the site's pages settled. The answer as the API's: [status, body, …].
     */
    public function restoreFromBackup(string $id): array
    {
        if ($this->backups === null || preg_match('/^' . Backups::ID . '$/D', $id) !== 1) {
            return self::reply(409, ['ok' => false, 'reason' => 'not-complete']);
        }
        $lock = $this->backups->lock();
        if ($lock === null) {
            return self::reply(409, ['ok' => false, 'reason' => 'busy']);
        }
        try {
            if ($this->backups->manifest($id) === null) {
                // Not there, or its pictures are still being copied.
                return self::reply(409, ['ok' => false, 'reason' => 'not-complete']);
            }
            try {
                $before = $this->backups->take('restore');
            } catch (\Throwable $e) {
                error_log('wge: the backup before a restore: ' . $e->getMessage());
                return self::reply(500, ['ok' => false, 'reason' => 'backup-failed']);
            }
            // Noted in a file first: should the server stop this request after the tables are
            // replaced, the next restore or cron run settles the site's folder (finishRestore).
            $earlier = $this->backups->rememberedWritten();
            $written = array_values(array_unique([...$this->writtenFiles(), ...($earlier ?? [])]));
            $this->backups->rememberWritten($written);
            try {
                $dropped = $this->backups->restoreDatabase($id);
            } catch (\Throwable $e) {
                // One transaction: nothing changed (a restore left unsettled before stays noted).
                if ($earlier === null) {
                    $this->backups->forgetWritten();
                }
                error_log('wge: restoring ' . $id . ': ' . $e->getMessage());
                return self::reply(500, ['ok' => false, 'reason' => 'restore-failed', 'before' => $before['id']]);
            }
            $media = $this->backups->restoreMedia($id);
            $unwritten = $this->settleAfterRestore($written);
            $this->backups->forgetWritten();
            return self::reply(200, ['ok' => true, 'restored' => $id, 'before' => $before['id'], 'beforeComplete' => $before['complete'], 'droppedSchedules' => $dropped, 'media' => $media] + ($unwritten === [] ? [] : ['unwritten' => $unwritten]));
        } finally {
            $this->backups->unlock($lock);
        }
    }

    /**
     * A restore stopped after the tables were put back and before the site's folder agreed (a server
     * that stops long requests): the files it noted are settled now, as the restore would have.
     * Cron calls it each run; nothing happens when no restore was left so, or one is running.
     *
     * @return array<string, mixed> for cron's record
     */
    public function finishRestore(): array
    {
        if ($this->backups === null || $this->backups->rememberedWritten() === null) {
            return [];
        }
        $lock = $this->backups->lock();
        if ($lock === null) {
            return [];
        }
        try {
            $noted = $this->backups->rememberedWritten();
            if ($noted === null) {
                return [];
            }
            $unwritten = $this->settleAfterRestore($noted);
            $this->backups->forgetWritten();
            return ['restoreSettled' => true] + ($unwritten === [] ? [] : ['unwritten' => $unwritten]);
        } finally {
            $this->backups->unlock($lock);
        }
    }

    /**
     * GET /api/design: the operator's theme, the draft, the live version and the newest ones.
     * POST …/draft, …/publish, …/undo-publish: as a page's (server.md §2.1); publishing and taking
     * back write every published page again with the new theme, as --rebuild does (design.md §5).
     */
    private function designWay(string $method, ?string $action, string $body, array $headers): array
    {
        if ($action === null) {
            return $method === 'GET' ? self::reply(200, ['ok' => true] + $this->design->state()) : self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        if ($method !== 'POST') {
            return self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        [$problem, $input] = self::postInput($body, $headers);
        if ($problem !== null) {
            return $problem;
        }
        $actor = self::actorOf($headers);
        $result = match ($action) {
            'draft' => $this->design->saveDraft($input['design'] ?? null, $input['baseRevision'] ?? null, $actor),
            'publish' => $this->design->publish($input['revision'] ?? null, $actor),
            'undo-publish' => $this->design->undo($input['n'] ?? null),
        };
        if (($result['reason'] ?? null) === 'bad-request') {
            return self::reply(400, $result);
        }
        // A design not among the candidates, or one that makes no theme with the operator's.
        if (in_array($result['reason'] ?? null, ['invalid', 'theme'], true)) {
            return self::reply(422, $result);
        }
        if ($result['ok'] && $action !== 'draft') {
            $result['written'] = count($this->rebuildSite());
        }
        return $this->result($result);
    }

    /**
     * The pages' files WGE has written in the site's folder now: a site's from the ledger (site.md
     * §4), the others by their rule (a blog's posts, pages without a site). Taken before a restore,
     * so that what is no longer published can be taken away after (the tables are replaced then).
     *
     * @return list<string> paths from the site's folder
     */
    private function writtenFiles(): array
    {
        $paths = $this->site !== null ? array_map('strval', $this->db->query("SELECT path FROM site_files WHERE page != ''")->fetchAll(PDO::FETCH_COLUMN)) : [];
        foreach ($this->db->query('SELECT id FROM pages WHERE published IS NOT NULL AND id NOT IN (SELECT id FROM deleted_pages)')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $id = (string) $id;
            if ($this->site !== null) {
                if ($this->isPost($id)) {
                    $paths[] = 'blog/' . $id . '/index.html';
                }
            } elseif (!$this->isPart($id) && !($this->blog !== null && $id === 'top')) {
                $paths[] = $id === 'top' ? 'index.html' : $id . '/index.html';
            }
        }
        return array_values(array_unique($paths));
    }

    /**
     * After the pages' tables were put back: a site's pages no longer published leave the site, those
     * published are written where their paths say (never over a file WGE did not write, site.md §4),
     * everything is written again, and the files of $before that nothing writes now are taken away.
     * Returns the pages that could not be written where they go, with their paths.
     *
     * @param list<string> $before writtenFiles() from before
     * @return list<array{id: string, path: string}>
     */
    private function settleAfterRestore(array $before): array
    {
        // The parts' names may have come back with their table (or gone with it).
        $this->partMetaThere = null;
        $unwritten = [];
        if ($this->site !== null) {
            $published = [];
            foreach ($this->db->query('SELECT id FROM pages WHERE published IS NOT NULL AND id NOT IN (SELECT id FROM deleted_pages)')->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $id = (string) $id;
                if (!$this->isPart($id) && !$this->isEntryId($id) && !$this->isPost($id)) {
                    $published[$id] = true;
                }
            }
            foreach ($this->db->query("SELECT path, page FROM site_files WHERE page != ''")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!isset($published[(string) $row['page']])) {
                    $this->removeOwned((string) $row['path']);
                }
            }
            // Twice: a page may wait for another to move off the path it goes to.
            $left = array_keys($published);
            for ($round = 0; $round < 2 && $left !== []; $round++) {
                $next = [];
                foreach ($left as $id) {
                    $this->writeSitePage((string) $id, (new PageStore($this->db, (string) $id, $this->now))->publishedSource(), true);
                    if ($this->livePath((string) $id) !== $this->pathOf((string) $id)) {
                        $next[] = (string) $id;
                    }
                }
                $left = $next;
            }
            $unwritten = array_map(fn (string $id): array => ['id' => $id, 'path' => $this->pathOf($id)], $left);
        }
        $this->rebuildSite();
        foreach (array_diff($before, $this->writtenFiles()) as $path) {
            $this->removeWritten($path);
        }
        return $unwritten;
    }

    // Takes away a file WGE wrote by rule (a post, a page without a site), then the folders it leaves empty.
    private function removeWritten(string $path): void
    {
        if (is_file($this->siteDir . '/' . $path)) {
            unlink($this->siteDir . '/' . $path);
        }
        for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) {
            $full = $this->siteDir . '/' . $dir;
            if (!is_dir($full) || (scandir($full) ?: []) !== ['.', '..']) {
                break;
            }
            rmdir($full);
        }
    }

    // A page on another site can send a plain form POST here, but not one with a custom header
    // or a JSON content type: those need a CORS preflight, which this API never answers.
    private static function postInput(string $body, array $headers): array
    {
        if (($headers['x-wge-request'] ?? '') !== '1' || !str_starts_with($headers['content-type'] ?? '', 'application/json')) {
            return [self::reply(403, ['ok' => false, 'reason' => 'forbidden']), null];
        }
        // What decoding it takes, counted before it is decoded: within post_max_size, a body may decode
        // to some 60 times its bytes (jsonFits).
        if (!self::jsonFits($body)) {
            return [self::reply(413, ['ok' => false, 'reason' => 'too-large']), null];
        }
        $input = json_decode($body, true);
        if (!is_array($input)) {
            return [self::reply(400, ['ok' => false, 'reason' => 'bad-request']), null];
        }
        return [null, $input];
    }

    /**
     * What json_decode makes takes, in bytes (PHP 8.3, 64-bit; measured 2026-12-12, on the high side):
     * an array or object with its first value (a list of [0]: 237 each, of {"a":0}: 429), each value
     * more (a list's 30, an object's with its key 72), each string's head (its bytes besides).
     */
    private const JSON_CONTAINER = 440;
    private const JSON_VALUE = 72;
    private const JSON_STRING = 32;

    /**
     * Whether json_decode($json, true) fits in half the memory left ($room, or memory_limit less what
     * is in use now, not what PHP keeps to use again; none set: it fits), counted before it is decoded. A body within a way's limit in
     * bytes may decode to some 60 times them (a list of [0], an array each: 1.4 million of them, 5.6
     * MB, ran 128M out in json_decode, which answers nothing; the review of D3, 2026-12-12): its arrays
     * and objects, values and strings are counted, outside its strings. Roughly first (every bracket,
     * comma and quote, its strings' too: a few milliseconds for megabytes); exactly, string by string,
     * only when that is past it (some 0.3 s for a megabyte of short strings, measured).
     */
    public static function jsonFits(string $json, ?int $room = null): bool
    {
        if ($room === null) {
            if (preg_match('/^\s*([0-9]+)\s*([KMG]?)\s*$/i', (string) ini_get('memory_limit'), $m) !== 1 || (int) $m[1] === 0) {
                return true;
            }
            $room = (int) $m[1] * match (strtoupper($m[2])) { 'K' => 1024, 'M' => 1024 * 1024, 'G' => 1024 * 1024 * 1024, default => 1 } - memory_get_usage();
        }
        $budget = intdiv(max(0, $room), 2);
        $cost = static fn (int $containers, int $commas, int $strings): int => $containers * self::JSON_CONTAINER + $commas * self::JSON_VALUE + $strings * self::JSON_STRING + strlen($json);
        if ($cost(substr_count($json, '[') + substr_count($json, '{'), substr_count($json, ','), intdiv(substr_count($json, '"') + 1, 2)) <= $budget) {
            return true;
        }
        $containers = $commas = $strings = 0;
        $at = 0;
        $end = strlen($json);
        while ($at < $end) {
            $quote = strpos($json, '"', $at);
            $to = $quote === false ? $end : $quote;
            if ($to > $at) {
                $containers += substr_count($json, '[', $at, $to - $at) + substr_count($json, '{', $at, $to - $at);
                $commas += substr_count($json, ',', $at, $to - $at);
            }
            if ($quote === false) {
                break;
            }
            $strings++;
            // The string ends at a quote after an even run of backslashes (none, or escaped ones).
            do {
                $at = $quote + 1;
                $quote = strpos($json, '"', $at);
                $back = $quote;
                while ($back !== false && $back > $at && $json[$back - 1] === '\\') {
                    $back--;
                }
            } while ($quote !== false && ($quote - $back) % 2 === 1);
            $at = $quote === false ? $end : $quote + 1;
        }
        return $cost($containers, $commas, $strings) <= $budget;
    }

    private function result(array $result): array
    {
        return self::reply($result['ok'] ? 200 : 409, $result);
    }

    /** The words of form-closed (shown by the editor as they are, as a front's are; words/<language>/api.json). */
    private const FORM_CLOSED = [
        'save' => 'api.form.closed-save',
        'publish' => 'api.form.closed-publish',
    ];

    /**
     * Behind a front (noForms), a source with a contact form or any of its parts: the refusal (422
     * "form-closed", forms.md §8). Null elsewhere, and for a source without one or that does not parse
     * (what does not parse is refused by checkSource, or was never saved).
     */
    private function formClosed(?string $source, string $doing): ?array
    {
        if (!$this->noForms || $source === null || (!str_contains($source, '<Form') && !str_contains($source, '<Field') && !str_contains($source, '<Submit'))) {
            return null;
        }
        try {
            $doc = $this->format->parse($source);
        } catch (SourceError) {
            return null;
        }
        return self::hasFormPart($doc) ? self::reply(422, ['ok' => false, 'reason' => 'form-closed', 'message' => Words::say(self::FORM_CLOSED[$doing])]) : null;
    }

    /** The words of part-closed (shown by the editor as they are; words/<language>/api.json). */
    private const PART_CLOSED = [
        'save' => 'api.part.closed-save',
        'publish' => 'api.part.closed-publish',
    ];

    /**
     * Where the site takes no parts of its own (takesParts: behind a front, a blog alone, the first
     * way), a source with a Part (source-format.md §13): the refusal (422 "part-closed"); without it
     * the Part would be published as nothing. Null for a source without one or that does not parse
     * (what does not parse is refused by checkSource, or was never saved).
     */
    private function partClosed(?string $source, string $doing): ?array
    {
        if ($source === null || !str_contains($source, '<Part')) {
            return null;
        }
        try {
            $doc = $this->format->parse($source);
        } catch (SourceError) {
            return null;
        }
        return self::hasType($doc, 'Part') ? self::reply(422, ['ok' => false, 'reason' => 'part-closed', 'message' => Words::say(self::PART_CLOSED[$doing])]) : null;
    }

    /**
     * What $pageId's $source may not be saved or published with here: a form behind a front; a Part
     * where the site takes none; where it does, what partProblem says; a part that belongs in a layout
     * only (templateClosed) (null: nothing).
     */
    private function closed(string $pageId, ?string $source, string $doing): ?array
    {
        return $this->formClosed($source, $doing) ?? ($this->takesParts() ? $this->partProblem($pageId, $source, $doing) : $this->partClosed($source, $doing))
            ?? $this->templateClosed($pageId, $source, $doing);
    }

    /** What reads and checks the layouts (source-format.md §14), made the first time it is needed. */
    private function templates(): Templates
    {
        return $this->templatesApi ??= new Templates($this->format);
    }

    /**
     * A source that is no layout (a page, a post, a header or footer, a part's definition) with a part
     * that belongs in a layout only (the page's place, a post's title, date, categories and pager, a
     * list's heading and posts; source-format.md §14.2): the refusal (422 "template-only", with its
     * line and column, the words ending with what to do). Published, the part would be an empty box.
     * Null for a source without one or that does not parse (what does not parse is refused by
     * checkSource, or was never saved). On a site of its own and behind a front alike. A layout's own
     * row (layoutKind) is held to the rules of its kind instead (source-format.md §14.2), saved and
     * published alike, with the code of what it breaks.
     */
    private function templateClosed(string $pageId, ?string $source, string $doing): ?array
    {
        if ($source === null) {
            return null;
        }
        $kind = $this->layoutKind($pageId);
        if ($kind !== null) {
            try {
                $doc = $this->format->parse($source);
            } catch (SourceError) {
                return null;
            }
            $problem = $this->templates()->templateProblem($doc, $kind);
            return $problem === null ? null : self::reply(422, ['ok' => false, 'reason' => $problem['code']] + $problem);
        }
        // Read only a source that names one of them (a comment or words that only read like one are read and let through).
        $this->layoutOnly ??= array_values(array_map(static fn (array $c): string => '<' . $c['name'], array_filter($this->format->schema()['components'], static fn (array $c): bool => isset($c['layout']))));
        $named = false;
        foreach ($this->layoutOnly as $tag) {
            $named = $named || str_contains($source, $tag);
        }
        if (!$named) {
            return null;
        }
        try {
            $doc = $this->format->parse($source);
        } catch (SourceError) {
            return null;
        }
        $problem = $this->templates()->templateProblem($doc, null);
        if ($problem === null) {
            return null;
        }
        $message = $doing === 'save' ? Words::say('api.block.closed-save', ['problem' => $problem['message']]) : Words::say('api.block.closed-publish', ['problem' => $problem['message']]);
        return self::reply(422, ['ok' => false, 'reason' => $problem['code'], 'code' => $problem['code'], 'line' => $problem['line'], 'column' => $problem['column'], 'message' => $message]);
    }

    private static function hasType(Node $node, string $type): bool
    {
        if ($node->type === $type) {
            return true;
        }
        foreach ($node->children ?? [] as $child) {
            if (self::hasType($child, $type)) {
                return true;
            }
        }
        return false;
    }

    private static function hasFormPart(Node $node): bool
    {
        if (in_array($node->type, ['Form', 'Field', 'Submit'], true)) {
            return true;
        }
        foreach ($node->children ?? [] as $child) {
            if (self::hasFormPart($child)) {
                return true;
            }
        }
        return false;
    }

    /** The page's draft when it is at $revision; null otherwise (the publish then answers as before). */
    private function draftAt(string $pageId, mixed $revision): ?string
    {
        $q = $this->db->prepare('SELECT draft_source, draft_revision FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row !== false && is_int($revision) && (int) $row['draft_revision'] === $revision ? (string) $row['draft_source'] : null;
    }

    private function isLoaded(string $pageId): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        return $q->fetchColumn() !== false;
    }

    /**
     * What $pageId's draft may not be saved with, as the editor's "draft" refuses it (checkSource, then
     * closed): the refusal ([status, body]), or null. For drafts made in a screen and written by the
     * server (a classic theme's header, footer and top page; WpThemeParts, classic-theme-import.md §3.6).
     */
    public function draftProblem(string $pageId, mixed $source): ?array
    {
        return $this->checkSource($source) ?? $this->closed($pageId, is_string($source) ? $source : null, 'save');
    }

    /**
     * Why a part people make, $pageId (part-<name>), cannot be made here by a screen that writes it as
     * a draft itself (a classic theme's sidebar, classic-theme-import.md §3.7.6, E3b), as loadPart refuses
     * it: the site takes no parts (no-parts), the id is no part's of people (part-name), or a plugin that
     * is on has a part of that name (part-plugin). [reason, words], or null.
     *
     * @return array{0: string, 1: string}|null
     */
    public function userPartRefusal(string $pageId): ?array
    {
        if (!$this->takesParts()) {
            return ['no-parts', Words::say('api.part.not-here')];
        }
        if (!$this->isUserPart($pageId)) {
            return ['part-name', Words::say('api.part.name-not-allowed', ['name' => Site::partName($pageId)])];
        }
        $plugin = $this->isLoaded($pageId) ? null : ($this->pluginParts()[Site::partName($pageId)] ?? null);
        return $plugin === null ? null : ['part-plugin', Words::say('api.part.plugin-has', ['name' => Site::partName($pageId), 'plugin' => $plugin['pluginName']])];
    }

    /**
     * Whether $label may be the name to show of a part an import makes (a classic theme's sidebar, read
     * from someone else's export): a part's (partLabelOk, none kept), and none of the brackets the screens
     * put a part's name in (「共通パーツ「…」」), so that it cannot close them and say more (the review of E3b, L-1).
     */
    public static function partLabelValid(mixed $label): bool
    {
        return self::partLabelOk($label) && preg_match('/[「」]/u', (string) $label) !== 1;
    }

    /**
     * A part people make, written as a draft by such a screen (WpThemeParts::write, in its transaction):
     * its name to show, as loadPart gives it, unless it has its row of names already (kept, as loadPart
     * keeps it when the part is opened again).
     */
    public function importedPartLabel(string $pageId, string $label): void
    {
        $q = $this->hasPartMeta() ? $this->db->prepare('SELECT 1 FROM part_meta WHERE id = ?') : null;
        $q?->execute([$pageId]);
        if ($q === null || $q->fetchColumn() === false) {
            $this->setPartMeta($pageId, $label, []);
        }
    }

    // Drafts must read back as a page, so the public page can always be written from one.
    private function checkSource(mixed $source): ?array
    {
        if (!is_string($source) || strlen($source) > self::MAX_SOURCE || !mb_check_encoding($source, 'UTF-8')) {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        try {
            $this->format->parse($source);
        } catch (SourceError $e) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid', 'code' => $e->errorCode, 'line' => $e->sourceLine, 'column' => $e->sourceColumn]);
        }
        return null;
    }

    // A title of one line (1–120 characters) and a real date written YYYY-MM-DD. A site's page needs
    // no date, and may have a path (site.md §3).
    private function checkMeta(mixed $meta, bool $post = false): ?array
    {
        $title = is_array($meta) ? ($meta['title'] ?? null) : null;
        $date = is_array($meta) ? ($meta['date'] ?? null) : null;
        if (!is_string($title) || !mb_check_encoding($title, 'UTF-8') || trim($title) === '' || mb_strlen($title) > self::MAX_TITLE || preg_match('/[\x00-\x1f\x7f]/', $title) === 1) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid-title']);
        }
        $noDate = $this->site !== null && !$post && ($date === null || $date === '');
        if (!$noDate && (!is_string($date) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $d) !== 1 || !checkdate((int) $d[2], (int) $d[3], (int) $d[1]))) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid-date']);
        }
        if ($this->site !== null && array_key_exists('path', $meta) && ($post || !Site::validPath($meta['path']))) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid-path']);
        }
        // An optional description of one line, up to 300 characters; empty means none.
        $description = $meta['description'] ?? '';
        if (!is_string($description) || !mb_check_encoding($description, 'UTF-8') || mb_strlen($description) > self::MAX_DESCRIPTION || preg_match('/[\x00-\x1f\x7f]/', $description) === 1) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid-description']);
        }
        // An optional featured picture (a post's, blog.md §15): "" for none, else one uploaded to media/.
        if (array_key_exists('featured', $meta) && $meta['featured'] !== '' && (!is_string($meta['featured']) || $this->featuredFile($meta['featured']) === null)) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid-featured']);
        }
        // An optional title for search results and "not shown in search engines" (wp-import.md §12.9):
        // the title one line of 120 characters at most, "" for none; noindex true or false.
        if (array_key_exists('seoTitle', $meta) && !self::seoTitleOk($meta['seoTitle'])) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid-seo-title']);
        }
        if (array_key_exists('noindex', $meta) && !is_bool($meta['noindex'])) {
            return self::reply(422, ['ok' => false, 'reason' => 'invalid-noindex']);
        }
        return null;
    }

    /**
     * A title for search results as the page keeps it (wp-import.md §12.9): a string of UTF-8, one line
     * (no control character), 120 characters at most once trimmed, and none of the characters that turn
     * the writing's direction (U+202A–202E, U+2066–2069: in a tab and a search result they can make the
     * words read in another order, as the import takes them off, §12.8).
     */
    private static function seoTitleOk(mixed $title): bool
    {
        return is_string($title) && mb_check_encoding($title, 'UTF-8') && mb_strlen(trim($title)) <= self::MAX_TITLE
            && preg_match('/[\x00-\x1f\x7f]/', $title) !== 1 && preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $title) !== 1;
    }

    /**
     * A page's title for search results ('' for none) and whether it is kept out of them (wp-import.md
     * §12.9); none for a page with no names of its own.
     *
     * @return array{0: string, 1: bool}
     */
    private function seoOf(string $pageId): array
    {
        $q = $this->db->prepare('SELECT seo_title, noindex FROM page_meta WHERE id = ?');
        $q->execute([$pageId]);
        $row = $q->fetch(PDO::FETCH_NUM);
        return $row === false ? ['', false] : [(string) $row[0], (int) $row[1] === 1];
    }

    /**
     * $head with the page's own title for search results in <title> (head.documentTitle: as it is, the
     * site's name not added, og:title still the page's title) and, when it is kept out of the search
     * results, robots "noindex-follow" (a page not for search engines at all keeps "noindex").
     */
    private function seoHead(string $pageId, array $head): array
    {
        [$title, $noindex] = $this->seoOf($pageId);
        if ($title !== '') {
            $head['documentTitle'] = $title;
        }
        if ($noindex && !isset($head['robots'])) {
            $head['robots'] = 'noindex-follow';
        }
        return $head;
    }

    /** $name when it is a picture uploaded to media/ (a plain file, the folder no link), else null. */
    private function featuredFile(string $name): ?string
    {
        $dir = $this->siteDir . '/media';
        return preg_match(self::FEATURED, $name) === 1 && !is_link($dir) && is_file($dir . '/' . $name) && !is_link($dir . '/' . $name) ? $name : null;
    }

    /** A blog post's featured picture's name (blog.md §15), when one is set and still there; else null. */
    private function featuredOf(string $pageId): ?string
    {
        $q = $this->db->prepare('SELECT featured FROM page_meta WHERE id = ?');
        $q->execute([$pageId]);
        $name = $q->fetchColumn();
        return is_string($name) && $name !== '' && $this->isBlogPost($pageId) ? $this->featuredFile($name) : null;
    }

    /**
     * A blog post's picture for sharing (og:image, structured data) as its own pictures are written in
     * it, two folders down in a site's blog (relinked, blog/<id>/) and one alone (<id>/): its featured
     * one (blog.md §15), else its first one in $doc; with $share, a WebP passed over for the next
     * (media.md §10.2 の 3). The contents page and the lists take theirs as before (contentsImage).
     */
    private function postImage(string $pageId, ?Node $doc, int $depth, bool $share = true): ?string
    {
        $featured = $this->featuredOf($pageId);
        if ($featured !== null && !($share && self::isWebp($featured))) {
            return $depth === 1 ? '../media/' . $featured : Site::relative('../media/' . $featured, Site::up($depth));
        }
        return $doc === null ? null : self::firstImage($doc, $share);
    }

    /** @return array{title: string, date: string, description: string, path?: string}|null a site's page has its path too */
    private function metaOf(string $pageId): ?array
    {
        $q = $this->db->prepare('SELECT title, date, description, featured, seo_title, noindex FROM page_meta WHERE id = ?');
        $q->execute([$pageId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $meta = ['title' => (string) $row['title'], 'date' => (string) $row['date'], 'description' => (string) $row['description']];
        // A post's featured picture, as its name, only when one is set (blog.md §15).
        if ((string) $row['featured'] !== '' && $this->isBlogPost($pageId)) {
            $meta['featured'] = (string) $row['featured'];
        }
        // Its title for search results and "not shown in search engines", only when set (wp-import.md §12.9).
        if ((string) $row['seo_title'] !== '') {
            $meta['seoTitle'] = (string) $row['seo_title'];
        }
        if ((int) $row['noindex'] === 1) {
            $meta['noindex'] = true;
        }
        // A page written without a layout says so; one written with the layout of its kind, nothing (as before).
        if ($this->site !== null && $this->layoutOff($pageId)) {
            $meta['layout'] = 'none';
        }
        if ($this->site === null) {
            return $meta + $this->termsShown($pageId);
        }
        if ($this->isPost($pageId)) {
            return $meta + ['kind' => 'post'] + $this->termsShown($pageId);
        }
        // A site's page: where it goes when next published, and where it is now (null: nowhere).
        return $meta + ['path' => $this->pathOf($pageId), 'livePath' => $this->livePath($pageId)] + ($this->withBlog() ? ['kind' => 'page'] : []) + $this->langFields($pageId);
    }

    // A null description (or path, featured picture, title for search results, noindex) keeps the one
    // stored (or none, for a new row).
    private function setMeta(string $pageId, string $title, string $date, ?string $description, ?string $path = null, ?string $featured = null, ?string $seoTitle = null, ?bool $noindex = null): void
    {
        $description = $description === null ? null : trim($description);
        $seoTitle = $seoTitle === null ? null : trim($seoTitle);
        $noindex = $noindex === null ? null : ($noindex ? 1 : 0);
        $this->db->prepare('INSERT INTO page_meta (id, title, date, description, path, featured, seo_title, noindex) VALUES (?, ?, ?, COALESCE(?, \'\'), ?, COALESCE(?, \'\'), COALESCE(?, \'\'), COALESCE(?, 0))
            ON CONFLICT(id) DO UPDATE SET title = excluded.title, date = excluded.date, description = COALESCE(?, page_meta.description), path = COALESCE(?, page_meta.path), featured = COALESCE(?, page_meta.featured),
            seo_title = COALESCE(?, page_meta.seo_title), noindex = COALESCE(?, page_meta.noindex)')
            ->execute([$pageId, trim($title), $date, $description, $path, $featured, $seoTitle, $noindex, $description, $path, $featured, $seoTitle, $noindex]);
    }

    // ------------------------------------------------------------ a site with a blog (site.md §9)

    private function withBlog(): bool
    {
        return $this->site !== null && $this->blog !== null;
    }

    // The name after a page's title (rendering.md §5.2): a site's, in $lang; a blog alone's; none
    // without either (Site::titled).
    private function titleName(?string $lang = null): string
    {
        return $this->site !== null ? $this->site->nameIn($lang) : ($this->blog?->title() ?? '');
    }

    /**
     * In a site with a blog, whether $pageId is one of the blog's posts: neither the top page nor a
     * part, and given no path (a site's page is given one when it is made, site.md §9). Decided
     * here only; the list and the meta tell it as "kind".
     */
    private function isPost(string $pageId): bool
    {
        if (!$this->withBlog() || $pageId === 'top' || $this->isPart($pageId) || $this->isEntryId($pageId) || $this->isNotFoundId($pageId)) {
            return false;
        }
        $q = $this->db->prepare('SELECT path FROM page_meta WHERE id = ?');
        $q->execute([$pageId]);
        $path = $q->fetchColumn();
        return !is_string($path) || $path === '';
    }

    /**
     * Every post of a site's blog, deleted ones too, by id (editions.md §9.1: a switch moves them to
     * the edition made live). None where the site has no blog.
     *
     * @return list<string>
     */
    public function postIds(): array
    {
        if (!$this->withBlog()) {
            return [];
        }
        $ids = [];
        foreach ($this->db->query('SELECT id FROM pages ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ($this->isPost((string) $id)) {
                $ids[] = (string) $id;
            }
        }
        return $ids;
    }

    /**
     * What a copy of this edition takes, as this edition tells its pages apart (editions.md §8): each
     * page not deleted, by id, as "page" (a site's page; a translation with its "lang" and the page it
     * is of, "of"), "part" (a header or a footer; a language's own with its "lang"), "entry" (a thing,
     * with its "type", null where its type is not declared now), "post" (a blog's) or "other" (a page
     * of an edition that is no site). With the kind of site, its languages, the types declared (as
     * the editor is given them) and the plugins that are on.
     *
     * @return array{pages: array<string, array{kind: string, lang?: string, of?: string, type?: string|null}>, site: bool, blog: bool, langs: list<string>|null, types: list<array<string, mixed>>, plugins: list<array{id: string, name: string}>}
     */
    public function forCopy(): array
    {
        $pages = [];
        foreach ($this->db->query('SELECT id FROM pages WHERE id NOT IN (SELECT id FROM deleted_pages) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $id = (string) $id;
            if ($this->hasParts() && $this->isPart($id)) {
                $lang = null;
                foreach (array_slice($this->langs() ?? [], 1) as $l) {
                    if ($id === Site::partIn(Site::HEADER, $l) || $id === Site::partIn(Site::FOOTER, $l)) {
                        $lang = $l;
                    }
                }
                $pages[$id] = ['kind' => 'part'] + ($lang === null ? [] : ['lang' => $lang]);
            } elseif ($this->isEntryId($id)) {
                $pages[$id] = ['kind' => 'entry', 'type' => $this->entryOf($id)[0] ?? null];
            } elseif ($this->site === null) {
                $pages[$id] = ['kind' => $this->blog !== null ? 'post' : 'other'];
            } elseif ($this->isPost($id)) {
                $pages[$id] = ['kind' => 'post'];
            } else {
                $t = $this->langs() !== null ? $this->translationOf($id) : null;
                $pages[$id] = ['kind' => 'page'] + ($t === null ? [] : ['lang' => $t['lang'], 'of' => $t['of']]);
            }
        }
        $plugins = [];
        foreach ($this->hasPlugins() ? $this->plugins->resolve()['list'] : [] as $plugin) {
            if (($plugin['state'] ?? null) === 'on') {
                $plugins[] = ['id' => (string) $plugin['id'], 'name' => (string) ($plugin['name'] ?? $plugin['id'])];
            }
        }
        return ['pages' => $pages, 'site' => $this->site !== null, 'blog' => $this->blog !== null, 'langs' => $this->langs(), 'types' => $this->hasData() ? $this->data->forEditor() : [], 'plugins' => $plugins];
    }

    /**
     * What taking a WordPress export in needs of this site (wp-import.md §2): its kind, every page's
     * id and the deleted ones', and the paths the site's pages take, counted as checkPathFree counts
     * them (deleted ones too), so that what is made never takes an id or a path in use. With the site's
     * name, the blog's title, the site's address and languages, which a theme's header and footer say
     * (theme-import.md §11; read here, as /api/ping would publish what is due).
     *
     * @return array{site: bool, blog: bool, edition: bool, ids: list<string>, deleted: list<string>, paths: array<string, string>, siteName: string, blogTitle: string, siteUrl: ?string, langs: list<string>|null}
     */
    public function forImport(): array
    {
        $ids = array_map('strval', $this->db->query('SELECT id FROM pages ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $paths = [];
        foreach ($ids as $id) {
            if ($this->site !== null && !$this->isPart($id) && !$this->isEntryId($id) && !$this->isPost($id)) {
                $paths[$this->pathOf($id)] = $id;
            }
        }
        return [
            'site' => $this->site !== null,
            'blog' => $this->blog !== null,
            'edition' => $this->edition !== null || $this->past || $this->reserved !== [],
            'ids' => $ids,
            'deleted' => array_map('strval', $this->db->query('SELECT id FROM deleted_pages ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)),
            'paths' => $paths,
            'siteName' => $this->site?->name() ?? '',
            'blogTitle' => $this->blog?->title() ?? '',
            'siteUrl' => $this->siteUrl,
            'langs' => $this->langs(),
        ];
    }

    /**
     * The data types things may be made of by an import (wp-plugin-data.md §9.11): the site's (as read
     * when this was made; null where it keeps none), and the ids of the types of the plugins that are
     * on, which an import never fills.
     *
     * @return array{data: ?Data, plugins: list<string>}
     */
    public function dataTypes(): array
    {
        $plugins = [];
        foreach ($this->hasPlugins() ? $this->plugins->resolve()['list'] : [] as $plugin) {
            if (($plugin['state'] ?? null) === 'on') {
                foreach ($plugin['types'] ?? [] as $t) {
                    $plugins[] = (string) $t['id'];
                }
            }
        }
        return ['data' => $this->hasData() ? $this->data : null, 'plugins' => $plugins];
    }

    /** Whether this writes a site of pages with its blog in blog/ (site.md §9). */
    public function hasSiteBlog(): bool
    {
        return $this->withBlog();
    }

    /** Whether this writes a site of pages (site.md): a switch moves sites only (editions.md §9). */
    public function isSite(): bool
    {
        return $this->site !== null;
    }

    // Where the blog's files are: the site folder for a blog alone, its blog/ folder in a site.
    private function blogDir(): string
    {
        return $this->withBlog() ? $this->siteDir . '/blog' : $this->siteDir;
    }

    /** The style.css of $dir: the site's, and in the blog's folder its feed's rules with it (Blog::stylesheet). */
    private function styleOf(string $dir): string
    {
        $sheet = $this->renderer->stylesheet();
        return $this->blog !== null && $dir === $this->blogDir() ? $this->blogOut()->stylesheet($sheet) : $sheet;
    }

    // ------------------------------------------------------------ the page for addresses not found (site.md §11)

    /** Whether $pageId is a site's page for addresses not found (Site::NOT_FOUND), made or not. */
    private function isNotFoundId(string $pageId): bool
    {
        return $this->site !== null && $pageId === Site::NOT_FOUND;
    }

    /**
     * The site's path from its host's root ("/" or "/fest/"), from which the page for addresses not
     * found writes its addresses: a web server shows it at any address, however deep (site.md §11).
     * Null where it is not made: no site address (or one whose folders are not plain names), and an
     * edition's site (editions.md), whose folders a switch moves.
     */
    private function notFoundRoot(): ?string
    {
        return $this->site !== null && $this->edition === null && !$this->past ? Site::rootOf($this->siteUrl) : null;
    }

    /**
     * What a web server shows for an address the site does not have, from its host's root
     * ("/fest/404.html"), while the page for it is published; else null (standalone.md §8.2).
     */
    public function notFoundAddress(): ?string
    {
        $root = $this->notFoundRoot();
        return $root !== null && $this->livePath(Site::NOT_FOUND) === Site::NOT_FOUND_PATH ? $root . Site::NOT_FOUND_PATH : null;
    }

    /** The list's row of the page for addresses not found, once it is made; nothing before (as before it was). */
    private function listNotFound(): array
    {
        if ($this->notFoundRoot() === null || !$this->isLoaded(Site::NOT_FOUND)) {
            return [];
        }
        $q = $this->db->prepare('SELECT p.published, p.draft_saved_at, m.title FROM pages p LEFT JOIN page_meta m ON m.id = p.id WHERE p.id = ?');
        $q->execute([Site::NOT_FOUND]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return ['notFound' => [
            'id' => Site::NOT_FOUND,
            'title' => $r['title'] !== null ? (string) $r['title'] : self::TITLES[Site::NOT_FOUND],
            'path' => Site::NOT_FOUND_PATH,
            'livePath' => $this->livePath(Site::NOT_FOUND),
            'published' => $r['published'] !== null,
            'savedAt' => $r['draft_saved_at'] !== null ? (int) $r['draft_saved_at'] : null,
        ]];
    }

    /** The backups, where there are (a backup taken out goes through the gate, Standalone, which checks who). */
    public function backups(): ?Backups
    {
        return $this->backups;
    }

    // ------------------------------------------------------------ old addresses sent on (redirects.md)

    /**
     * The old addresses sent on: a site's or a blog's, where the entry keeps them; null elsewhere (as
     * before), and where the server keeps editions (redirects.md §6: their folders a switch moves).
     */
    public function redirects(): ?Redirects
    {
        return $this->redirectsStopped() ? null : $this->redirectsKept();
    }

    /** The table as it is, editions' too: where they are stopped, what was put before is still taken away. */
    private function redirectsKept(): ?Redirects
    {
        return $this->site !== null || $this->blog !== null ? $this->redirects : null;
    }

    /**
     * Where the server keeps editions (editions.md): none goes out, and no page's path that changes adds
     * one. The live edition at a server on its own's root goes on with them (standalone-editions.md §2.4).
     */
    private function redirectsStopped(): bool
    {
        return $this->edition !== null || $this->past || ($this->reserved !== [] && !$this->atRoot);
    }

    /**
     * Where each old address goes now, decided here only, for both ways it is sent on (redirects.md
     * §2): the 301 lines of the site's .htaccess and the pages put at the old addresses. One goes out
     * while what it leads to is published at another address, and the old address is no page, file
     * or folder of the site's own: a page's path (published or not, deleted ones too), a file WGE
     * wrote, a folder WGE keeps (media/, blog/, _wge/, a past edition's, the editor's), or a file put
     * there by someone else (or a link on the way). A 301 goes on ahead of the files, so one left for
     * an address a page has now would hide the page. The limits count in the order of the addresses.
     *
     * @return array{all: array<string, array<string, mixed>>, rows: list<array<string, mixed>>, lines: list<array{0: string, 1: string}>, stubs: array<string, array{from: string, html: string, sha: string}>}
     */
    private function redirectPlan(): array
    {
        $redirects = $this->redirectsKept();
        $all = $redirects?->all() ?? [];
        $plan = ['all' => $all, 'rows' => [], 'lines' => [], 'stubs' => []];
        if ($redirects === null || $all === []) {
            return $plan;
        }
        $ledger = [];
        foreach ($this->db->query('SELECT path, page FROM site_files ORDER BY path')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ledger[(string) $r['path']] = (string) $r['page'];
        }
        $ours = $redirects->stubPaths();
        $site = $this->forImport();
        $ids = array_fill_keys($site['ids'], true);
        $targets = $this->redirectTargets($all, $ledger);
        $root = Site::rootOf($this->siteUrl);
        foreach ($all as $from => $row) {
            $target = $targets[$row['kind'] . ':' . $row['id']] ?? ['address' => null, 'title' => null];
            $address = $target['address'];
            // Seen at an address of its own, an address of any form but a script's has its page (as a folder's).
            $stub = Redirects::stubOf($from, $this->siteAway);
            $state = match (true) {
                $this->redirectsStopped() => 'edition',
                $address === null => 'not-live',
                '/' . $address === $from => 'same',
                default => $this->redirectConflict($from, $stub, $ledger, $ours, $site['paths'], $ids) ?? 'active',
            };
            $why = [];
            $line = false;
            $page = false;
            if ($state === 'active') {
                $why['line'] = match (true) {
                    $root === null => 'no-site-url',
                    !Redirects::lineable($from) || !Redirects::lineable('/' . $address) => 'not-ascii',
                    // A script's name: the site's block refuses it before any 301 line (Redirects::refusedName).
                    Redirects::refusedName($from) => 'script',
                    count($plan['lines']) >= Redirects::MAX_LINES => 'too-many',
                    default => null,
                };
                if ($why['line'] === null) {
                    $plan['lines'][] = [$root . substr($from, 1), $root . $address];
                    $line = true;
                }
                $why['page'] = match (true) {
                    $stub === null => 'not-a-page',
                    count($plan['stubs']) >= Redirects::MAX_PAGES => 'too-many',
                    default => null,
                };
                if ($why['page'] === null) {
                    $html = Redirects::page($stub, $address, $this->siteUrl);
                    $plan['stubs'][$stub] = ['from' => $from, 'html' => $html, 'sha' => hash('sha256', $html)];
                    $page = true;
                }
                $state = $line || $page ? 'active' : 'none';
            }
            // Why one goes without a 301 line ("lineWhy") or without a page ("pageWhy").
            $plan['rows'][] = ['from' => $from, 'to' => $address === null ? null : '/' . $address, 'kind' => $row['kind'], 'id' => $row['id'], 'title' => $target['title'],
                'origin' => $row['origin'], 'run' => $row['run'], 'at' => $row['at'], 'state' => $state, 'line' => $line, 'page' => $page]
                + (isset($why['line']) ? ['lineWhy' => $why['line']] : []) + (isset($why['page']) ? ['pageWhy' => $why['page']] : []);
        }
        return $plan;
    }

    /**
     * What each redirect leads to, by "kind:id": its address from the site's root while it is
     * published ("" for the top, "about/", "blog/<id>/", "blog/category/<slug>/"), else null, and
     * its title or name (null when it is no more).
     *
     * @param array<string, array<string, mixed>> $all
     * @param array<string, string> $ledger
     * @return array<string, array{address: string|null, title: string|null}>
     */
    private function redirectTargets(array $all, array $ledger): array
    {
        $live = array_fill_keys(array_map('strval', $this->db->query('SELECT id FROM pages WHERE published IS NOT NULL AND id NOT IN (SELECT id FROM deleted_pages)')->fetchAll(PDO::FETCH_COLUMN)), true);
        $titles = [];
        foreach ($this->db->query('SELECT id, title FROM page_meta')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $titles[(string) $r['id']] = $r['title'] === null ? null : (string) $r['title'];
        }
        // Each page's file where it is now, the first by path (as livePath).
        $written = [];
        foreach ($ledger as $path => $page) {
            if ($page !== '' && !isset($written[$page])) {
                $written[$page] = $path;
            }
        }
        $here = array_fill_keys(array_map('strval', $this->db->query('SELECT id FROM pages')->fetchAll(PDO::FETCH_COLUMN)), true);
        $terms = $this->termsNow()['byId'];
        $base = $this->withBlog() ? 'blog/' : '';
        $out = [];
        foreach ($all as $row) {
            $key = $row['kind'] . ':' . $row['id'];
            if (isset($out[$key])) {
                continue;
            }
            $id = $row['id'];
            if ($row['kind'] === 'term') {
                $t = $terms[(int) $id] ?? null;
                $address = $t === null ? null : $base . self::termAddress($t);
                $out[$key] = ['address' => $address !== null && ($ledger[$address . 'index.html'] ?? null) === '' ? $address : null, 'title' => $t === null ? null : (string) $t['name']];
                continue;
            }
            $address = null;
            if (isset($live[$id]) && !$this->isPart($id) && !$this->isNotFoundId($id) && !$this->isEntryId($id)) {
                if ($this->site === null) {
                    // A blog on its own: its posts at <id>/, its contents page the site's top.
                    $address = $id === 'top' ? null : $id . '/';
                } elseif ($this->isPost($id)) {
                    // A past edition's posts went with the live site (editions.md §9.1).
                    $address = $this->past ? null : 'blog/' . $id . '/';
                } elseif (isset($written[$id])) {
                    $address = Site::addressOf($written[$id]);
                }
            }
            $out[$key] = ['address' => $address, 'title' => isset($here[$id]) ? ($titles[$id] ?? self::TITLES[$id] ?? $id) : null];
        }
        return $out;
    }

    /**
     * Why the old address $from goes nowhere, or null: "editor" (under the editor's folder),
     * "reserved" (a folder or file WGE keeps), "page" (a page's path or file, or a post's folder),
     * "file" (a file WGE wrote for itself), "occupied" (a file or folder someone else put, or a link
     * on the way). $stub is the page put there (Redirects::stubOf), or null where only a 301 goes.
     *
     * @param array<string, string> $ledger
     * @param array<string, string> $ours the pages put at old addresses now
     * @param array<string, string> $pagePaths
     * @param array<string, true> $ids
     */
    private function redirectConflict(string $from, ?string $stub, array $ledger, array $ours, array $pagePaths, array $ids): ?string
    {
        $file = $stub ?? substr($from, 1);
        $names = explode('/', rtrim($file, '/'));
        // Compared in lower case: on a file system that does not tell cases apart, Media/ is media/
        // (#226's review, info 4). Only refuses more.
        $lower = strtolower($file);
        foreach ($this->redirects?->editorFolders() ?? [] as $folder) {
            $folder = strtolower($folder);
            if ($lower === $folder || str_starts_with($lower, $folder . '/')) {
                return 'editor';
            }
        }
        // A blog alone's folders of its lists' pages: category/, tag/ and page/ (blog.md §14). WGE's
        // own files are kept as a first folder's name too: a page put at style.css/news/ would make a
        // folder that keeps WGE from writing style.css, with a 409 that never says why (#226's review,
        // low 1: a category's base /style.css/).
        $kept = array_map('strtolower', ['media', '_wge', ...$this->reserved, ...($this->withBlog() ? ['blog'] : []), ...($this->site === null ? [...array_values(Taxonomy::FOLDERS), Blog::PAGES] : []), 'index.html', 'style.css', 'sitemap.xml', 'feed.xml', Site::NOT_FOUND_PATH]);
        if (in_array(strtolower($names[0]), $kept, true)) {
            return 'reserved';
        }
        // A blog on its own writes each post in a folder of its id.
        if (isset($pagePaths[$file]) || ($this->site === null && isset($ids[$names[0]]))) {
            return 'page';
        }
        if (isset($ledger[$file])) {
            if ($ledger[$file] !== '') {
                return 'page';
            }
            if (!isset($ours[$file])) {
                return 'file';
            }
        }
        $at = $this->siteDir;
        foreach ($names as $i => $name) {
            $at .= '/' . $name;
            if (is_link($at)) {
                return 'occupied';
            }
            // The page put there is the redirects' while the ledger says it is WGE's too.
            if ($i < count($names) - 1 ? (file_exists($at) && !is_dir($at)) : (file_exists($at) && !(isset($ours[$file]) && ($ledger[$file] ?? null) === '' && is_file($at)))) {
                return 'occupied';
            }
        }
        return null;
    }

    /**
     * Writes the pages put at old addresses as redirectPlan() says, and takes away those no longer
     * wanted (in the ledger as WGE's, page ""): after a page is published or taken back, the site
     * written again, categories and tags changed, an import, a redirect deleted. A page there now
     * as it would be written is left as it is. The 301 lines are kept for redirectLines().
     */
    public function syncRedirects(): void
    {
        $redirects = $this->redirectsKept();
        if ($redirects === null || !$redirects->exists()) {
            $this->redirectLinesNow = [];
            return;
        }
        $plan = $this->redirectPlan();
        $wanted = [];
        foreach ($plan['stubs'] as $path => $s) {
            $wanted[$s['from']] = $path;
        }
        $set = [];
        foreach ($plan['all'] as $from => $row) {
            if ($row['stub'] !== null && ($wanted[$from] ?? null) !== $row['stub']) {
                $this->dropStub($row['stub'], $row['sha']);
                $set[$from] = [null, null];
            }
        }
        foreach ($plan['stubs'] as $path => $s) {
            $row = $plan['all'][$s['from']];
            if ($row['stub'] === $path && $row['sha'] === $s['sha'] && is_file($this->siteDir . '/' . $path)) {
                continue;
            }
            $set[$s['from']] = $this->writeOwned($path, '', $s['html']) ? [$path, $s['sha']] : [null, null];
        }
        if ($set !== []) {
            $this->inOneWrite(static function () use ($redirects, $set): void {
                $redirects->setStubs($set);
            });
        }
        $this->redirectLinesNow = $plan['lines'];
    }

    /**
     * Takes away a page put at an old address: its file only while it is as it was put (its SHA-256;
     * a blog writes its posts and its categories' pages without the ledger, and may have written one
     * there since), its row of the ledger while it is WGE's page "" (another file is never touched).
     */
    private function dropStub(string $path, ?string $sha): void
    {
        $q = $this->db->prepare('SELECT page FROM site_files WHERE path = ?');
        $q->execute([$path]);
        $page = $q->fetchColumn();
        // Closed before the row or the file is taken away (operations.md §8.2).
        $q->closeCursor();
        if ($page !== '') {
            return;
        }
        $file = $this->siteDir . '/' . $path;
        if ($sha !== null && is_file($file) && !is_link($file) && hash_equals($sha, (string) hash_file('sha256', $file))) {
            $this->removeOwned($path);
            return;
        }
        $this->db->prepare("DELETE FROM site_files WHERE path = ? AND page = ''")->execute([$path]);
    }

    /**
     * The old addresses' 301 lines for the site's .htaccess (Htaccess::site), each [from, to] from the
     * host's root: as the last syncRedirects() left them, else as they are now. None without a site's
     * address whose folders are plain names (Site::rootOf), as the page for addresses not found.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function redirectLines(): array
    {
        return $this->redirectLinesNow ??= $this->redirectPlan()['lines'];
    }

    /**
     * GET /api/redirects lists them, each with where it goes now and whether it is sent on (by a 301,
     * by a page, or why not); POST /api/redirects/delete takes those named ({"from": [...]}) away with
     * their pages (redirects.md §5).
     */
    private function redirectsWay(string $method, ?string $action, string $body, array $headers): array
    {
        if ($action === null && $method === 'GET') {
            $rows = $this->redirectPlan()['rows'];
            usort($rows, static fn (array $a, array $b): int => [$b['at'], $a['from']] <=> [$a['at'], $b['from']]);
            $count = static fn (\Closure $is): int => count(array_filter($rows, $is));
            return self::reply(200, ['ok' => true, 'redirects' => $rows, 'counts' => [
                'total' => count($rows),
                'active' => $count(static fn (array $r): bool => $r['state'] === 'active'),
                'lines' => $count(static fn (array $r): bool => $r['line']),
                'pages' => $count(static fn (array $r): bool => $r['page']),
                // Past a limit: by a page only, or by a 301 only (redirects.md §8).
                'linesOver' => $count(static fn (array $r): bool => ($r['lineWhy'] ?? null) === 'too-many'),
                'pagesOver' => $count(static fn (array $r): bool => ($r['pageWhy'] ?? null) === 'too-many'),
            ], 'limits' => ['rows' => Redirects::MAX_ROWS, 'lines' => Redirects::MAX_LINES, 'pages' => Redirects::MAX_PAGES]]);
        }
        if ($action !== 'delete' || $method !== 'POST') {
            return self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        [$problem, $input] = self::postInput($body, $headers);
        if ($problem !== null) {
            return $problem;
        }
        $froms = $input['from'] ?? null;
        if (!is_array($froms) || !array_is_list($froms) || $froms === [] || count($froms) > Redirects::MAX_ROWS || array_filter($froms, 'is_string') !== $froms) {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        $gone = [];
        $this->inOneWrite(function () use ($froms, &$gone): void {
            $gone = $this->redirects->delete($froms);
        });
        foreach ($gone as $row) {
            if ($row['stub'] !== null) {
                $this->dropStub($row['stub'], $row['sha']);
            }
        }
        $this->syncRedirects();
        return self::reply(200, ['ok' => true, 'deleted' => count($gone)]);
    }

    // ------------------------------------------------------------ a site's paths (site.md §3, §4)

    /** Where a site's page is written when it is next published. */
    private function pathOf(string $pageId): string
    {
        $q = $this->db->prepare('SELECT path FROM page_meta WHERE id = ?');
        $q->execute([$pageId]);
        $path = $q->fetchColumn();
        return is_string($path) && $path !== '' ? $path : Site::defaultPath($pageId);
    }

    /** Where a site's page is written now, by the list of files WGE wrote; null when it is not. */
    private function livePath(string $pageId): ?string
    {
        $q = $this->db->prepare('SELECT path FROM site_files WHERE page = ? ORDER BY path LIMIT 1');
        $q->execute([$pageId]);
        $path = $q->fetchColumn();
        return is_string($path) ? $path : null;
    }

    // A path no other page has, deleted ones too (they may be restored). Null is no change.
    private function checkPathFree(string $pageId, ?string $path): ?array
    {
        if ($this->site === null || $path === null) {
            return null;
        }
        if (in_array(explode('/', $path)[0], $this->reserved, true)) {
            return self::reply(409, ['ok' => false, 'reason' => 'path-reserved']);
        }
        foreach ($this->db->query('SELECT id FROM pages')->fetchAll(PDO::FETCH_COLUMN) as $other) {
            if ((string) $other !== $pageId && !$this->isPart((string) $other) && !$this->isEntryId((string) $other) && !$this->isPost((string) $other) && $this->pathOf((string) $other) === $path) {
                return self::reply(409, ['ok' => false, 'reason' => 'path-taken']);
            }
        }
        return null;
    }

    // Before publishing: the page's path and the stylesheet are free, or files WGE wrote for them.
    // The header and footer have no file of their own; the pages they go in are written already.
    private function checkWritable(string $pageId): ?array
    {
        if ($this->isPart($pageId)) {
            return null;
        }
        // Never into a past edition's folder (editions.md §5): a path set before it was made one.
        if (in_array(explode('/', $this->pathOf($pageId))[0], $this->reserved, true)) {
            return self::reply(409, ['ok' => false, 'reason' => 'path-reserved', 'path' => $this->pathOf($pageId)]);
        }
        foreach ([[$this->pathOf($pageId), $pageId], ['style.css', '']] as [$path, $owner]) {
            if (!$this->mayWrite($path, $owner)) {
                return self::reply(409, ['ok' => false, 'reason' => 'path-occupied', 'path' => $path]);
            }
        }
        return null;
    }

    // A file may be written when the list says it is $owner's, or when nothing is there (nor a file
    // where one of its folders would be). A page of the site's goes over a page put at an old address
    // (redirects.md §2: the site's own page comes first; the redirect stops).
    private function mayWrite(string $path, string $owner): bool
    {
        $q = $this->db->prepare('SELECT page FROM site_files WHERE path = ?');
        $q->execute([$path]);
        $listed = $q->fetchColumn();
        if ($listed !== false) {
            return (string) $listed === $owner || ($owner !== '' && (string) $listed === '' && ($this->redirects?->isStub($path) ?? false));
        }
        $file = $this->siteDir . '/' . $path;
        if (file_exists($file) || is_link($file)) {
            // A page a switch put there for one moved away, as it was put (editions.md §9.2).
            return $this->moved !== null && $this->moved->isStub($path, $file);
        }
        for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) {
            if (file_exists($this->siteDir . '/' . $dir) && !is_dir($this->siteDir . '/' . $dir)) {
                return false;
            }
        }
        return true;
    }

    private function writeOwned(string $path, string $owner, string $content): bool
    {
        if (!$this->mayWrite($path, $owner)) {
            error_log('wge: not writing ' . $path . ': a file WGE did not write is there');
            return false;
        }
        // Not written whole: the file there stays as it was, and so does the ledger.
        if (!$this->writeAtomically($this->siteDir . '/' . $path, $content)) {
            return false;
        }
        $this->db->prepare('INSERT OR REPLACE INTO site_files (path, page) VALUES (?, ?)')->execute([$path, $owner]);
        // The page a switch put there, if any, is written over: it is no longer kept.
        $this->moved?->written($path);
        // So is a page put at an old address, by a page of the site's.
        if ($owner !== '') {
            $this->redirects?->stubTaken($path);
        }
        return true;
    }

    // Removes a file WGE wrote (never another), then the folders it leaves empty, up to the site's root.
    private function removeOwned(string $path): void
    {
        $q = $this->db->prepare('DELETE FROM site_files WHERE path = ?');
        $q->execute([$path]);
        if ($q->rowCount() === 0) {
            return;
        }
        if (is_file($this->siteDir . '/' . $path)) {
            unlink($this->siteDir . '/' . $path);
        }
        for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) {
            $full = $this->siteDir . '/' . $dir;
            if (!is_dir($full) || (scandir($full) ?: []) !== ['.', '..']) {
                break;
            }
            rmdir($full);
        }
    }

    /**
     * The pages, newest date first (pages without a date last, by id).
     *
     * @return list<array{id: string, title: string, date: string|null, description: string, published: bool, savedAt: int|null, seoTitle?: string, noindex?: true}>
     */
    /**
     * The pages, posts and the site's header and footer whose draft is not what is on the site (never
     * published, or changed since), with the draft's revision to publish (editor-ux.md §3.17). The
     * header and footer first: they go on every page, and each page published after carries them.
     *
     * @return list<array<string, mixed>>
     */
    private function listUnpublished(): array
    {
        $rows = $this->db->query('SELECT p.id, p.draft_revision, p.draft_saved_at, CASE WHEN v.source IS NULL OR v.source <> p.draft_source THEN 1 ELSE 0 END AS changed
            FROM pages p LEFT JOIN versions v ON v.page = p.id AND v.id = p.published WHERE p.id NOT IN (SELECT id FROM deleted_pages)')->fetchAll(PDO::FETCH_ASSOC);
        $changed = [];
        foreach ($rows as $r) {
            if ((int) $r['changed'] === 1) {
                $changed[(string) $r['id']] = ['revision' => (int) $r['draft_revision'], 'savedAt' => $r['draft_saved_at'] !== null ? (int) $r['draft_saved_at'] : null];
            }
        }
        $out = [];
        foreach ($this->hasParts() ? $this->listParts() : [] as $part) {
            if (isset($changed[$part['id']])) {
                $out[] = ['id' => $part['id'], 'kind' => 'part', 'published' => $part['published']] + (isset($part['lang']) ? ['lang' => $part['lang']] : []) + $changed[$part['id']];
            }
        }
        // A site with a blog lists its pages and its posts apart (each sorted its own way), pages first.
        $lists = $this->site !== null && $this->blog !== null ? [...$this->listPages(false, 'page'), ...$this->listPages(false, 'post')] : $this->listPages(false);
        foreach ($lists as $page) {
            if (!isset($changed[$page['id']])) {
                continue;
            }
            $kind = $this->isPost($page['id']) ? 'post' : 'page';
            $out[] = ['id' => $page['id'], 'kind' => $kind, 'title' => $page['title'], 'published' => $page['published']]
                + (isset($page['path']) ? ['path' => $page['path']] : []) + (isset($page['lang']) ? ['lang' => $page['lang']] : [])
                + $changed[$page['id']];
        }
        return $out;
    }

    /**
     * The pages whose draft (or title or description) still says $year, its 令和 year, or a 第N回: each
     * with up to five of the places, as text with a little around it. Nothing is changed: the editor
     * lists them and opens each one (editor-ux.md §3.18).
     */
    private function yearCheck(int $year): array
    {
        $pages = [];
        foreach ($this->hasParts() ? $this->listParts() : [] as $part) {
            $pages[] = ['id' => $part['id'], 'kind' => 'part', 'title' => '', 'description' => ''];
        }
        $lists = $this->site !== null && $this->blog !== null ? [...$this->listPages(false, 'page'), ...$this->listPages(false, 'post')] : $this->listPages(false);
        foreach ($lists as $page) {
            $pages[] = ['id' => $page['id'], 'kind' => $this->isPost($page['id']) ? 'post' : 'page', 'title' => $page['title'], 'description' => $page['description'] ?? ''];
        }
        $out = [];
        foreach ($pages as $page) {
            $q = $this->db->prepare('SELECT draft_source FROM pages WHERE id = ?');
            $q->execute([$page['id']]);
            $source = $q->fetchColumn();
            $text = implode("\n", [$page['title'], $page['description'], is_string($source) ? self::textOfSource($source) : '']);
            $found = YearCheck::find($text, $year);
            if ($found['count'] === 0) {
                continue;
            }
            $out[] = ['id' => $page['id'], 'kind' => $page['kind'], 'title' => $page['title']] + $found;
        }
        return $out;
    }

    // The words of a source as a reader sees them: the tags taken out, the text of the attributes that
    // are words (alt, title, label, caption, text, description) kept; addresses (src, href) are not words.
    private static function textOfSource(string $source): string
    {
        $words = [];
        if (preg_match_all('/\b(?:alt|title|label|caption|text|description|placeholder)="([^"]*)"/u', $source, $m) > 0) {
            $words = $m[1];
        }
        $text = preg_replace('/<[^>]*>/u', ' ', $source) ?? '';
        return html_entity_decode(implode("\n", [...explode("\n", $text), ...$words]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function listPages(bool $publishedOnly, ?string $kind = null): array
    {
        $rows = $this->db->query('SELECT p.id, p.published, p.draft_saved_at, m.title, m.date, m.description, m.seo_title, m.noindex,
            CASE WHEN p.published IS NOT NULL AND (v.source IS NULL OR v.source <> p.draft_source) THEN 1 ELSE 0 END AS changed
            FROM pages p LEFT JOIN page_meta m ON m.id = p.id LEFT JOIN versions v ON v.page = p.id AND v.id = p.published
            WHERE p.id NOT IN (SELECT id FROM deleted_pages)')->fetchAll(PDO::FETCH_ASSOC);
        $pages = [];
        foreach ($rows as $r) {
            if (($this->blog !== null && $this->site === null && $r['id'] === 'top') || ($publishedOnly && $r['published'] === null) || ($this->hasParts() && $this->isPart((string) $r['id'])) || $this->isEntryId((string) $r['id']) || $this->isNotFoundId((string) $r['id'])) {
                continue;
            }
            $post = $this->isPost((string) $r['id']);
            if ($kind !== null && ($kind === 'post') !== $post) {
                continue;
            }
            $page = [
                'id' => (string) $r['id'],
                'title' => $this->titleOf($r),
                'date' => $r['date'] !== null ? (string) $r['date'] : null,
                'description' => (string) ($r['description'] ?? ''),
                'published' => $r['published'] !== null,
                'savedAt' => $r['draft_saved_at'] !== null ? (int) $r['draft_saved_at'] : null,
            ];
            // Its title for search results and "not shown in search engines", only when set, as metaOf() says
            // them (wp-import.md §12.9): the window that publishes a writer's request shows them (review.md §5).
            if ((string) ($r['seo_title'] ?? '') !== '') {
                $page['seoTitle'] = (string) $r['seo_title'];
            }
            if ((int) ($r['noindex'] ?? 0) === 1) {
                $page['noindex'] = true;
            }
            // Published, with a draft saved since that is not what the site shows (editor-ux.md §3.20):
            // only in the lists of the admin screens, never in what is made for the public site.
            if (!$publishedOnly && (int) $r['changed'] === 1) {
                $page['unpublishedChanges'] = true;
            }
            // A site's page: where it goes when next published, and where it is now (site.md §3).
            // A post's categories and tags, when it has any (taxonomy.md §4).
            if ($post) {
                $pages[] = $page + ['kind' => 'post'] + $this->termsShown($page['id']);
            } else {
                $pages[] = $this->site !== null ? $page + ['path' => $this->pathOf($page['id']), 'livePath' => $this->livePath($page['id'])] + ($this->withBlog() ? ['kind' => 'page'] : []) + $this->langFields($page['id']) : $page + $this->termsShown($page['id']);
            }
        }
        if ($this->site !== null && $kind !== 'post') {
            usort($pages, static fn (array $a, array $b): int => [$a['id'] !== 'top', $a['path']] <=> [$b['id'] !== 'top', $b['path']]);
            return $pages;
        }
        usort($pages, static fn (array $a, array $b): int => [$b['date'] ?? '', $b['id']] <=> [$a['date'] ?? '', $a['id']]);
        return $pages;
    }

    /**
     * The deleted pages, the last deleted first.
     *
     * @return list<array{id: string, title: string, date: string|null, deletedAt: int}>
     */
    private function listDeleted(): array
    {
        $rows = $this->db->query('SELECT d.id, d.at, m.title, m.date FROM deleted_pages d LEFT JOIN page_meta m ON m.id = d.id ORDER BY d.at DESC, d.id')->fetchAll(PDO::FETCH_ASSOC);
        // Things are listed apart (listDeletedEntries).
        $rows = array_values(array_filter($rows, fn (array $r): bool => !$this->isEntryId((string) $r['id'])));
        return array_map(fn (array $r): array => [
            'id' => (string) $r['id'],
            'title' => $this->titleOf($r),
            'date' => $r['date'] !== null ? (string) $r['date'] : null,
            'deletedAt' => (int) $r['at'],
        ], $rows);
    }

    private function titleOf(array $row): string
    {
        // A part people made has no title but its name to show (nocode-plugins.md §3.4: the bin).
        if ($row['title'] === null && $this->isUserPart((string) $row['id'])) {
            return Words::say('api.part.named', ['label' => $this->partMetaOf((string) $row['id'])['label']]);
        }
        return $row['title'] !== null ? (string) $row['title'] : (self::TITLES[$row['id']] ?? (string) $row['id']);
    }

    /**
     * A page using an uploaded file, as the list of files says it (media.md §3): its title and
     * kind (page, post, entry: a thing of a data type, part: a header or footer).
     *
     * @return array{title: string, kind: string}
     */
    private function describeForMedia(string $pageId): array
    {
        if (preg_match('/^part-(header|footer)(?:-([a-z]{2}))?$/D', $pageId, $m) === 1) {
            $lang = ($m[2] ?? '') === '' ? null : ['lang' => self::langShown($m[2])];
            return ['title' => $m[1] === 'header'
                ? ($lang === null ? Words::say('api.part.header') : Words::say('api.part.header-lang', $lang))
                : ($lang === null ? Words::say('api.part.footer') : Words::say('api.part.footer-lang', $lang)), 'kind' => 'part'];
        }
        // A part people made, by the name it shows (nocode-plugins.md §2.6).
        if ($this->isUserPart($pageId)) {
            return ['title' => $this->partMetaOf($pageId)['label'], 'kind' => 'part'];
        }
        // The parts of a plugin that is on (Media's "plugin:<id>", nocode-plugins.md §4.2), by the plugin's
        // name; its displays (display-templates.md §4) when it has no part.
        if (str_starts_with($pageId, 'plugin:')) {
            $name = null;
            $what = 'api.part.displays-of-plugin';
            foreach ($this->pluginDisplays() as $display) {
                $name = $display['plugin'] === substr($pageId, 7) ? $display['pluginName'] : $name;
            }
            foreach ($this->pluginParts() as $part) {
                [$name, $what] = $part['plugin'] === substr($pageId, 7) ? [$part['pluginName'], 'api.part.of-plugin'] : [$name, $what];
            }
            return ['title' => Words::say($name === null ? 'api.part.of-plugin' : $what, ['name' => $name ?? substr($pageId, 7)]), 'kind' => 'plugin'];
        }
        // A layout, by its kind (レイアウト（記事）; classic-theme-import.md §3.7.11).
        if (($layout = $this->layoutTitle($pageId)) !== null) {
            return ['title' => $layout, 'kind' => 'part'];
        }
        $q = $this->db->prepare('SELECT p.draft_source, m.title FROM pages p LEFT JOIN page_meta m ON m.id = p.id WHERE p.id = ?');
        $q->execute([$pageId]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: ['draft_source' => '', 'title' => null];
        if (Data::reserved($pageId) && $this->isEntryId($pageId)) {
            $of = $this->hasData() ? $this->data->entryOf($pageId) : null;
            $type = $of === null ? null : $this->data->type($of[0]);
            $title = $type === null ? '' : Data::titleOf($type, (string) $row['draft_source']);
            return ['title' => $type === null ? $pageId : self::entryNamed(Words::now(), $type['label'], $title), 'kind' => 'entry'];
        }
        return ['title' => $this->titleOf(['id' => $pageId, 'title' => $row['title']]), 'kind' => $this->isPost($pageId) || ($this->blog !== null && $this->site === null && $pageId !== 'top') ? 'post' : 'page'];
    }

    private function isDeleted(string $pageId): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM deleted_pages WHERE id = ?');
        $q->execute([$pageId]);
        return $q->fetchColumn() !== false;
    }

    // An image for the pages (JPEG, PNG, GIF or WebP, told by its bytes; never SVG, which can carry
    // script), or with "kind": "document" a PDF for a button to open (rendering.md §7.4). Named by
    // its content, so the same file is kept once. Pages one folder down (blog posts, and the
    // editor's preview) reach it as ../media/<name>.
    private function saveMedia(array $input): array
    {
        $kind = $input['kind'] ?? 'image';
        if ($kind !== 'image' && $kind !== 'document') {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        // The file's own name, for the list of uploaded files (media.md §2.2); read only where there is one.
        $named = $this->media !== null && array_key_exists('name', $input);
        $given = $named ? Media::cleanName($input['name']) : null;
        if ($given === false) {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        $data = $input['data'] ?? null;
        if (!is_string($data) || strlen($data) > intdiv(self::MAX_IMAGE * 4, 3) + 8) {
            return self::reply(413, ['ok' => false, 'reason' => 'too-large']);
        }
        $bytes = base64_decode($data, true);
        if ($bytes === false || $bytes === '') {
            return self::reply(400, ['ok' => false, 'reason' => 'bad-request']);
        }
        if (strlen($bytes) > self::MAX_IMAGE) {
            return self::reply(413, ['ok' => false, 'reason' => 'too-large']);
        }
        $ext = $kind === 'image' ? self::imageType($bytes) : self::documentType($bytes);
        if ($ext === null) {
            return self::reply(415, ['ok' => false, 'reason' => $kind === 'image' ? 'not-image' : 'not-pdf']);
        }
        // Its pixels as its head says them, never read (media.md §10.2 の 7): refused before it is written.
        $problem = $ext === 'pdf' ? null : self::headProblem($bytes, $ext);
        if ($problem !== null) {
            return self::reply($problem === 'too-many-pixels' ? 413 : 415, ['ok' => false, 'reason' => $problem]);
        }
        $head = $ext === 'pdf' ? null : @getimagesizefromstring($bytes);
        $name = substr(hash('sha256', $bytes), 0, 16) . '.' . $ext;
        $file = $this->siteDir . '/media/' . $name;
        // Not written whole (the folder full, say): refused, as nothing could link to it.
        if (!is_file($file) && !$this->writeAtomically($file, $bytes)) {
            return self::reply(500, ['ok' => false, 'reason' => 'storage']);
        }
        if ($ext === 'pdf') {
            $this->media?->noteUpload($name, $given, $named, strlen($bytes), null, null);
            return self::reply(200, ['ok' => true, 'src' => '../media/' . $name]);
        }
        // The size, so the page keeps room for the picture before it loads (rendering.md §8 → schema).
        // Read from the header only (above); an image whose header cannot be read is kept without one.
        $size = $head;
        $dims = is_array($size) && $size[0] >= 1 && $size[1] >= 1 && $size[0] <= 20000 && $size[1] <= 20000
            ? ['width' => (int) $size[0], 'height' => (int) $size[1]] : [];
        $this->media?->noteUpload($name, $given, $named, strlen($bytes), $dims['width'] ?? null, $dims['height'] ?? null);
        return self::reply(200, ['ok' => true, 'src' => '../media/' . $name] + $dims);
    }

    /**
     * What is wrong with a picture of kind $ext (imageType's) by its head, never its pixels (media.md
     * §10.2 の 7), or null: 'not-image' for a WebP whose head cannot be read (broken), 'too-many-pixels'
     * when it says a side over 20,000 px or more than MAX_PIXELS. A PNG's size is taken only where its
     * head is its IHDR chunk (getimagesize reads the same bytes either way; a PNG without one is kept
     * without a size, as before). A GIF's first frame too, which may be larger than its screen and is
     * drawn so by some browsers (the review of #260, low 1). Uploads (saveMedia) and a plugin's pictures
     * (Plugins::mediaProblem) both hold to it.
     */
    public static function headProblem(string $bytes, string $ext): ?string
    {
        $head = @getimagesizefromstring($bytes);
        if ($ext === 'webp' && (!is_array($head) || $head[0] < 1 || $head[1] < 1)) {
            return 'not-image';
        }
        $sizes = is_array($head) && ($ext !== 'png' || substr($bytes, 12, 4) === 'IHDR') ? [[(int) $head[0], (int) $head[1]]] : [];
        if ($ext === 'gif' && ($frame = self::gifFrame($bytes)) !== null) {
            $sizes[] = $frame;
        }
        foreach ($sizes as [$w, $h]) {
            if ($w > 20000 || $h > 20000 || $w * $h > self::MAX_PIXELS) {
                return 'too-many-pixels';
            }
        }
        return null;
    }

    /**
     * A GIF's first frame's width and height (its first image descriptor, 0x2C), after its screen's
     * descriptor, its global colour table when it has one and the extensions before it (each read as
     * its sub-blocks, never past the end); null when there is none to read.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function gifFrame(string $bytes): ?array
    {
        $n = strlen($bytes);
        if ($n < 13) {
            return null;
        }
        $flags = ord($bytes[10]);
        $at = 13 + (($flags & 0x80) !== 0 ? 3 * (2 << ($flags & 0x07)) : 0);
        while ($at < $n) {
            $block = ord($bytes[$at]);
            if ($block === 0x2C) {
                return $at + 9 <= $n ? [unpack('v', substr($bytes, $at + 5, 2))[1], unpack('v', substr($bytes, $at + 7, 2))[1]] : null;
            }
            if ($block !== 0x21 || $at + 2 > $n) {
                return null;
            }
            // An extension: its label, then sub-blocks (a length, that many bytes) until one of 0.
            $at += 2;
            while ($at < $n && ($size = ord($bytes[$at])) !== 0) {
                $at += 1 + $size;
            }
            $at++;
        }
        return null;
    }

    public static function imageType(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return 'png';
        }
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return 'gif';
        }
        // A WebP only when whole (media.md §10.2 の 7): its RIFF length is the file's (shorter, cut short
        // in sending; longer, something else after it), and its first chunk is a picture's or VP8X's.
        if (strlen($bytes) >= 20 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP'
            && unpack('V', substr($bytes, 4, 4))[1] === strlen($bytes) - 8 && in_array(substr($bytes, 12, 4), ['VP8 ', 'VP8L', 'VP8X'], true)) {
            return 'webp';
        }
        return null;
    }

    // A PDF, told by the header it starts with (%PDF-1.x or %PDF-2.x) and the end-of-file mark
    // near its end, so a file cut short in sending is not kept as one.
    public static function documentType(string $bytes): ?string
    {
        if (preg_match('/^%PDF-[12]\.\d/', $bytes) !== 1 || !str_contains(substr($bytes, -1024), '%%EOF')) {
            return null;
        }
        return 'pdf';
    }

    // Writes the public page for $pageId, or removes it when nothing is published.
    // Each file is written to a temporary name and renamed, so a reader never sees half a page.
    // A site's page goes to its path when $move (publishing), else where it is now (site.md §3).
    private function writeSite(string $pageId, ?string $source, bool $move = false): void
    {
        if ($this->site !== null) {
            if ($this->isPost($pageId)) {
                $this->writePost($pageId, $source);
            } else {
                $this->writeSitePage($pageId, $source, $move);
            }
            $this->writeSitemap();
            return;
        }
        // A blog's header or footer is in every post and in the contents page (blog.md §8), which
        // the caller writes after this; it has no file of its own.
        if ($this->blog !== null && $this->isPart($pageId)) {
            $this->writeBlogPosts();
            return;
        }
        $file = $this->siteDir . '/' . ($pageId === 'top' ? 'index.html' : "{$pageId}/index.html");
        if ($source === null) {
            if (is_file($file)) {
                unlink($file);
            }
            // The post's own folder goes too, when nothing else is in it.
            if ($pageId !== 'top' && is_dir(dirname($file)) && (scandir(dirname($file)) ?: []) === ['.', '..']) {
                rmdir(dirname($file));
            }
            return;
        }
        $meta = $this->metaOf($pageId);
        $title = $meta['title'] ?? (self::TITLES[$pageId] ?? $pageId);
        try {
            $doc = $this->format->parse($source);
            // Only a blog has parts here: its posts are one folder down (only the published versions go in).
            $depth = $pageId === 'top' ? 0 : 1;
            // A blog's post says so for search engines (rendering.md §5.1); a page that is no blog's, nothing.
            $data = $this->blog !== null && $pageId !== 'top' ? $this->postData($pageId, (string) ($meta['date'] ?? ''), $this->siteUrl) : [];
            // A blog's post is titled with the blog's name too (rendering.md §5.2); a page that is no blog's, as before.
            // Its own title for search results and noindex over them, when set (wp-import.md §12.9).
            $head = $this->seoHead($pageId, Site::titledHead($this->robots($this->pageHead($pageId, $doc, $meta['description'] ?? '', $this->siteUrl) + $this->googleHead($depth, $pageId === 'top' && $this->blog === null) + $data), $title, $this->titleName()));
            $html = $this->formsIn($this->renderer, $pageId)->renderPage($doc, $title, 'ja', $pageId === 'top' ? 'style.css' : '../style.css', false, $head, $this->blog !== null ? $this->partOf(Site::HEADER, $depth) : null, $this->blog !== null ? $this->partOf(Site::FOOTER, $depth) : null);
            // A post carries its date and the way back to the contents (blog.md §7), and its
            // categories and tags (taxonomy.md §5.2).
            if ($this->blog !== null && $pageId !== 'top' && is_string($meta['date'] ?? null)) {
                [$newer, $older] = $this->neighboursOf($pageId);
                $html = $this->blogOut()->framePost($html, $meta['date'], $newer, $older, $this->frameTerms($pageId));
            }
        } catch (SourceError | RenderError | PartError $e) {
            // Drafts are checked on save, so this is a bug; the published version stays recorded.
            error_log('wge: cannot render ' . $pageId . ': ' . $e->getMessage());
            $this->notWritten[] = $pageId;
            return;
        }
        // One not written whole leaves the file there as it was (writeAtomically notes it).
        if ($this->writeAtomically($this->siteDir . '/style.css', $this->styleOf($this->siteDir))) {
            $this->writeAtomically($file, $html);
        }
    }

    // A post of a site's blog (site.md §9), at blog/<id>/index.html: written as a blog writes its
    // posts, with the site's header and footer, and its addresses from the site's root and its
    // pictures (../media/…, the site's media) made relative to it, as a site's page two folders down.
    /**
     * A post as written to the blog (writePost), from $source: in the posts' layout or the blog's frame,
     * with its parts, header and footer as published. $note as sitePageHtml's. Throws what rendering throws.
     */
    private function postHtml(string $pageId, string $source, bool $note): string
    {
        $meta = $this->metaOf($pageId);
        $title = $meta['title'] ?? $pageId;
        $doc = $this->format->parse($source);
        // Its own Html, before its layout and parts are put in (rawFor, rendering.md §7.23.4).
        $own = self::rawContents($doc);
        $this->site->relink($doc, 2);
        // In the posts' layout (classic-theme-import.md §3.7): its PostTitle, PostDate and the rest in
        // place of the blog's own frame. A post set to none, and every post while there is none, as before.
        $layout = $this->layoutOff($pageId) ? null : $this->layoutOf(Site::layoutId('post'), 2);
        // No heading 1 first in its own text (looked at before its parts are put in).
        $noTitleFirst = self::titleAt($doc) === null;
        // A heading 1 first in its text that says other words than its title stays its title, and
        // the layout's PostTitle is left empty: one heading 1, none of its words lost.
        $ownTitle = self::titleAt($doc) !== null && self::titleAt($doc, $title) === null;
        if ($layout !== null) {
            $doc = $this->inLayout($layout, $doc, $title);
        }
        $doc = $this->expandIn($doc, 2, $note ? $pageId : null);
        // Its title moved out of its text, or never in it (a post made while the posts' layout was
        // published: no heading 1 at all, its Html boxes' <h1> counted, its parts put in: though a part
        // holds none, part-heading1), the frame writes it (§8.3 の 2). A post with a heading 1
        // elsewhere than first keeps it as its title, as before.
        $frameTitle = $layout === null && $noTitleFirst && ($this->titleMoved($pageId) || !self::hasHeading1($doc)) ? $title : null;
        $header = $this->partOf(Site::HEADER, 2);
        $footer = $this->partOf(Site::FOOTER, 2);
        self::markCurrentIn('blog/' . $pageId . '/index.html', 2, $doc, $header, $footer);
        $renderer = $this->blogIn($this->formsIn($this->rendererAt(2), $pageId), 2, '../', ['post' => ['id' => $pageId, 'title' => $ownTitle ? null : $title, 'date' => (string) ($meta['date'] ?? '')]]);
        // Titled with the site's name, a post being written in the blog's language, the site's main
        // one (rendering.md §5.2, §7.22.6); its own title for search results and noindex over them,
        // when set (wp-import.md §12.9).
        $head = $this->seoHead($pageId, Site::titledHead($this->robots($this->postHead($pageId, $doc, $meta['description'] ?? '') + $this->googleHead(2, false) + $this->postData($pageId, (string) ($meta['date'] ?? ''), $this->blogUrl())), $title, $this->titleName($this->blogLang())));
        // Its Html an admin trusted, as written (rendering.md §7.23); the rest sanitized.
        $html = $renderer->renderPage($doc, $title, $this->blogLang(), '../style.css', $this->rawFor($pageId, $own, $doc), $head, $header, $footer, $this->pageScripts($doc, 2, $header, $footer));
        if ($layout === null && is_string($meta['date'] ?? null) && $meta['date'] !== '') {
            [$newer, $older] = $this->neighboursOf($pageId);
            $html = $this->blogOut()->framePost($html, $meta['date'], $newer, $older, $this->frameTerms($pageId), $frameTitle);
        }
        return $html;
    }

    private function writePost(string $pageId, ?string $source): void
    {
        $file = $this->blogDir() . '/' . $pageId . '/index.html';
        if ($source === null) {
            if (is_file($file)) {
                unlink($file);
            }
            if (is_dir(dirname($file)) && (scandir(dirname($file)) ?: []) === ['.', '..']) {
                rmdir(dirname($file));
            }
            $this->notePartProblems($pageId, []);
            return;
        }
        try {
            $html = $this->postHtml($pageId, $source, true);
        } catch (SourceError | RenderError | PartError | TemplateError $e) {
            error_log('wge: cannot render ' . $pageId . ': ' . $e->getMessage());
            $this->notWritten[] = $pageId;
            // Its own parts or its header's or footer's: kept as it was, whichever (the list says it).
            if ($e instanceof PartError) {
                $this->notePartProblems($pageId, [self::keptProblem($e)]);
            }
            return;
        }
        // One not written whole leaves the file there as it was (writeAtomically notes it).
        if ($this->writeAtomically($this->blogDir() . '/style.css', $this->styleOf($this->blogDir()))) {
            $this->writeAtomically($file, $html);
        }
    }

    /** Whether $pageId is one of the blog's posts: a blog alone's pages but its contents and parts, or a site's blog's posts. */
    private function isBlogPost(string $pageId): bool
    {
        if ($this->blog === null || $pageId === 'top' || $this->isPart($pageId)) {
            return false;
        }
        return $this->site === null || $this->isPost($pageId);
    }

    /**
     * The published posts on either side of $pageId, newest first as the contents page lists them
     * (blog.md §10): [newer, older], each {id, title}, or null at an end or when $pageId is not published.
     *
     * @return array{0: array{id: string, title: string}|null, 1: array{id: string, title: string}|null}
     */
    private function neighboursOf(string $pageId): array
    {
        $posts = $this->listPages(true, $this->withBlog() ? 'post' : null);
        $at = array_search($pageId, array_column($posts, 'id'), true);
        if ($at === false) {
            return [null, null];
        }
        $pick = static fn (?array $p): ?array => $p === null ? null : ['id' => $p['id'], 'title' => $p['title']];
        return [$pick($at > 0 ? $posts[$at - 1] : null), $pick($posts[$at + 1] ?? null)];
    }

    // After a post is published, taken back or given a new title or date: every published post again,
    // since the posts next to it changed (blog.md §10). A blog has few posts, so this stays cheap.
    private function rewriteBlogPosts(): void
    {
        if ($this->withBlog()) {
            $this->rewritePosts();
        } else {
            $this->writeBlogPosts();
        }
    }

    // Every published post again (the header or footer changed, or a rebuild).
    private function rewritePosts(): void
    {
        foreach ($this->listPages(true, 'post') as $post) {
            $this->writePost($post['id'], (new PageStore($this->db, $post['id'], $this->now))->publishedSource());
        }
    }

    // Where the blog is seen: the site's URL for a blog alone, its blog/ in a site.
    private function blogUrl(): ?string
    {
        if ($this->siteUrl === null || !$this->withBlog()) {
            return $this->siteUrl;
        }
        return rtrim($this->siteUrl, '/') . '/blog/';
    }

    /**
     * The header and footer: whether each is loaded and published, and when its draft was saved.
     *
     * @return list<array{id: string, loaded: bool, published: bool, savedAt: int|null}>
     */
    private function listParts(): array
    {
        $parts = [];
        // With languages, each part says its language, and each other language's own header and
        // footer come after the main ones (i18n.md §5).
        $langs = $this->langs();
        $ids = [Site::HEADER => $langs[0] ?? null, Site::FOOTER => $langs[0] ?? null];
        foreach (array_slice($langs ?? [], 1) as $lang) {
            $ids[Site::partIn(Site::HEADER, $lang)] = $lang;
            $ids[Site::partIn(Site::FOOTER, $lang)] = $lang;
        }
        foreach ($ids as $id => $lang) {
            $q = $this->db->prepare('SELECT published, draft_saved_at FROM pages WHERE id = ?');
            $q->execute([$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            $parts[] = ['id' => $id] + ($lang === null ? [] : ['lang' => $lang]) + [
                'loaded' => $row !== false,
                'published' => $row !== false && $row['published'] !== null,
                'savedAt' => $row !== false && $row['draft_saved_at'] !== null ? (int) $row['draft_saved_at'] : null,
                // The published version, which every page carries; the editor draws it around a page.
                'source' => $row !== false && $row['published'] !== null ? (new PageStore($this->db, $id, $this->now))->publishedSource() : null,
            ];
        }
        return $parts;
    }

    // The published version of the header or footer, for a page $depth folders down; null when none.
    private function partOf(string $partId, int|string $depth): ?Document
    {
        try {
            $source = (new PageStore($this->db, $partId, $this->now))->publishedSource();
        } catch (PageNotLoaded) {
            return null;
        }
        if ($source === null) {
            $this->notePartProblems($partId, []);
            return null;
        }
        $doc = $this->format->parse($source);
        $this->relink($doc, $depth);
        // The site's parts in it (nocode-plugins.md §2.5); one not there throws PartError, as for a page.
        // What it found is noted by its own id (the list's), each page it is written into again.
        return $this->expandIn($doc, $depth, $partId);
    }

    // Every published post again, after the blog's header or footer is published or taken back.
    private function writeBlogPosts(): void
    {
        foreach (array_column($this->listPages(true), 'id') as $id) {
            $this->writeSite($id, (new PageStore($this->db, $id, $this->now))->publishedSource());
        }
    }

    // After the header or footer is published or taken back: every page written, again where it is.
    private function rewriteAll(): void
    {
        foreach ($this->db->query("SELECT DISTINCT page FROM site_files WHERE page != '' ORDER BY page")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $source = (new PageStore($this->db, (string) $id, $this->now))->publishedSource();
            } catch (PageNotLoaded) {
                continue;
            }
            if ($source !== null) {
                $this->writeSitePage((string) $id, $source, false);
            }
        }
    }

    /**
     * A site's page as written to $path (writeSitePage), from $source: the page in its layout, with its
     * parts, header and footer as published. $note: what its parts found is noted for the page (the
     * list's); a draft's preview (PreviewLinks) notes nothing. Throws what rendering throws.
     */
    // ------------------------------------------------------------ a draft shown by a link (editor-ux.md §3.15)

    /**
     * What every answer under {base}/preview/<token>/ carries: its page is a draft no one signed in to
     * see it, so nothing of it runs (sandbox without scripts, forms nor the origin's rights: a draft's
     * Html, an Embed or a plugin's part can do nothing with the editor's cookie), no search engine keeps
     * it, it is never put in a frame, the token goes to no one in a Referer, and nothing keeps a copy.
     */
    public const PREVIEW_HEADERS = [
        'Content-Security-Policy' => "sandbox allow-popups allow-popups-to-escape-sandbox; default-src 'none'; script-src 'none'; img-src * data: blob:; media-src *; style-src * 'unsafe-inline'; font-src * data:; frame-src https:; connect-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'no-store, private',
        'X-Frame-Options' => 'DENY',
        'X-Content-Type-Options' => 'nosniff',
    ];

    /** The site's files a link may show besides its page, by what they end with: never a page or a script. */
    private const PREVIEW_FILES = [
        'css' => 'text/css; charset=utf-8', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'avif' => 'image/avif', 'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
        'ttf' => 'font/ttf', 'otf' => 'font/otf', 'pdf' => 'application/pdf', 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg',
    ];

    /**
     * Where a page's draft is shown under {base}/preview/<token>/, as its published page would be
     * written ("" for the top page, "about/", "blog/<id>/"): a site's page or a post of its blog,
     * made and not deleted; null for the rest (the header and footer, the parts, the layouts, things
     * of data types, the page for addresses not found), which have no page of their own to show.
     */
    private function previewPathOf(string $pageId): ?string
    {
        if ($this->site === null || $this->isPart($pageId) || $this->isEntryId($pageId) || $this->isNotFoundId($pageId) || !$this->isLoaded($pageId) || $this->isDeleted($pageId)) {
            return null;
        }
        if ($this->isPost($pageId)) {
            return 'blog/' . $pageId . '/';
        }
        $path = $this->pathOf($pageId);
        return $path === 'index.html' ? '' : (str_ends_with($path, '/index.html') ? substr($path, 0, -strlen('index.html')) : $path);
    }

    /**
     * A page's links (editor-ux.md §3.15): GET lists those open (never their tokens: only a hash is
     * kept), POST makes one for {"hours": 24|72|168} and gives its address once, and POST …/<n>/revoke
     * makes one unusable at once. Those who publish only (Standalone::ROUTES): a link shows the draft
     * to anyone who has it, which is as much as publishing it to them.
     */
    private function previewLinksWay(string $method, string $pageId, ?int $revoke, string $body, array $headers): array
    {
        $at = $this->previewPathOf($pageId);
        if ($at === null) {
            return self::reply(404, ['ok' => false, 'reason' => 'not-found']);
        }
        $links = new PreviewLinks($this->db, $this->now);
        if ($method === 'GET' && $revoke === null) {
            return self::reply(200, ['ok' => true, 'links' => $links->open($pageId), 'hours' => PreviewLinks::HOURS, 'max' => PreviewLinks::MAX_OPEN]);
        }
        if ($method !== 'POST') {
            return self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        [$problem, $input] = self::postInput($body, $headers);
        if ($problem !== null) {
            return $problem;
        }
        if ($revoke !== null) {
            return $links->revoke($pageId, $revoke) ? self::reply(200, ['ok' => true]) : self::reply(404, ['ok' => false, 'reason' => 'no-link']);
        }
        $made = $links->make($pageId, is_int($input['hours'] ?? null) ? $input['hours'] : 0, self::actorOf($headers));
        if (is_string($made)) {
            return $made === 'hours' ? self::reply(400, ['ok' => false, 'reason' => 'bad-request']) : self::reply(409, ['ok' => false, 'reason' => 'too-many', 'max' => PreviewLinks::MAX_OPEN]);
        }
        // From the server's base, as the editor's own pages are under it ("preview/<token>/about/").
        return self::reply(200, ['ok' => true, 'id' => $made['id'], 'until' => $made['until'], 'path' => 'preview/' . $made['token'] . '/' . $at]);
    }

    /**
     * The answer under {base}/preview/<token>/<rest> (the server in front gives it as it is): the
     * draft of the token's page, rendered now as it would be published (its header, footer and parts
     * as published), at the address its published page would have, with a line that says it is a
     * draft; style.css as the pages would have it; the site's pictures, fonts and documents its page
     * reads; and the same 404 for anything else, whatever the token (a token not known, past its time,
     * made unusable, or its page deleted, says nothing more than a wrong address).
     *
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public function preview(string $token, string $rest): array
    {
        $none = [404, ['Content-Type' => 'text/plain; charset=utf-8'] + self::PREVIEW_HEADERS, "not found\n"];
        // Plain paths only, every part beginning with a letter, a digit, "-" or "_" (no hidden files, no "..").
        if (!$this->previewLinks || preg_match('#^(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*(?:[A-Za-z0-9_-][A-Za-z0-9._-]*)?$#D', $rest) !== 1 || str_contains($rest, '..')) {
            return $none;
        }
        $this->termsNow = null;
        $this->pluginPartsNow = null;
        $this->pluginDisplaysNow = null;
        $this->displaysUsable = [];
        $this->blogNow = null;
        $this->layoutTable = null;
        $this->titlesTable = null;
        try {
            $link = (new PreviewLinks($this->db, $this->now))->pageOf($token);
            $at = $link === null ? null : $this->previewPathOf($link['page']);
            if ($link === null || $at === null) {
                return $none;
            }
            $pageId = $link['page'];
            // Its folder without its last "/": sent there, so that its addresses (../style.css) read as on the site.
            if (str_ends_with($at, '/') && $rest === substr($at, 0, -1)) {
                return [302, ['Location' => basename($rest) . '/', 'Content-Type' => 'text/plain; charset=utf-8'] + self::PREVIEW_HEADERS, ''];
            }
            if ($rest === $at || (($at === '' || str_ends_with($at, '/')) && $rest === $at . 'index.html')) {
                $q = $this->db->prepare('SELECT draft_source FROM pages WHERE id = ?');
                $q->execute([$pageId]);
                $source = $q->fetchColumn();
                // Closed before rendering, which may let a trust go (rawKept writes; operations.md §8.2).
                $q->closeCursor();
                $source = is_string($source) ? $source : (new PageStore($this->db, $pageId, $this->now))->publishedSource();
                if ($source === null) {
                    return $none;
                }
                try {
                    // Rendered as publishing would, noting nothing for the list (a draft's parts are its own business).
                    $html = $this->isPost($pageId) ? $this->postHtml($pageId, $source, false) : $this->sitePageHtml($pageId, $source, $this->pathOf($pageId), false);
                } catch (SourceError | RenderError | PartError | TemplateError) {
                    return [500, ['Content-Type' => 'text/plain; charset=utf-8'] + self::PREVIEW_HEADERS, "This draft cannot be shown now.\n"];
                }
                return [200, ['Content-Type' => 'text/html; charset=utf-8'] + self::PREVIEW_HEADERS, $this->previewMarked($html, $link['until'])];
            }
            // The stylesheet the pages read, as writing them would write it.
            if ($rest === 'style.css' || ($this->withBlog() && $rest === 'blog/style.css')) {
                return [200, ['Content-Type' => 'text/css; charset=utf-8'] + self::PREVIEW_HEADERS, $this->renderer->stylesheet()];
            }
            // The site's other files its page reads (pictures, fonts, documents), as the site gives them to anyone.
            $type = self::PREVIEW_FILES[strtolower(pathinfo($rest, PATHINFO_EXTENSION))] ?? null;
            $root = realpath($this->siteDir);
            $file = $type === null || $root === false ? false : realpath($this->siteDir . '/' . $rest);
            if ($file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file) || ($bytes = file_get_contents($file)) === false) {
                return $none;
            }
            // A font is read with CORS, and this page's origin is opaque (sandbox): any origin may read the site's files.
            return [200, ['Content-Type' => $type, 'Access-Control-Allow-Origin' => '*'] + self::PREVIEW_HEADERS, $bytes];
        } catch (PageNotLoaded) {
            return $none;
        } catch (\PDOException) {
            return [500, ['Content-Type' => 'text/plain; charset=utf-8'] + self::PREVIEW_HEADERS, "storage\n"];
        }
    }

    /**
     * A draft's page as a link shows it: said noindex and no-referrer in its head too (a copy saved
     * from the browser says them still), and a line at its top that it is a draft, until when the
     * link shows it, in the page's language (Japanese, else English).
     */
    private function previewMarked(string $html, int $until): string
    {
        $head = '<meta name="robots" content="noindex, nofollow, noarchive"><meta name="referrer" content="no-referrer">';
        $html = preg_replace('/<head\b[^>]*>/i', '$0' . $head, $html, 1) ?? $html;
        $zone = $this->schedules?->timeZone() ?? date_default_timezone_get();
        $when = (new \DateTimeImmutable('@' . intdiv($until, 1000)))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i');
        $ja = preg_match('/<html\b[^>]*\blang="ja/i', $html) === 1;
        $words = $ja ? 'これは公開前の下書きのプレビューです。このリンクは ' . $when . ' まで使えます。' : 'This is a preview of an unpublished draft. This link works until ' . $when . '.';
        $line = '<div role="note" style="position:sticky;top:0;z-index:2147483647;margin:0;padding:.5em 1em;background:#fff4ce;color:#3d2e00;border-bottom:1px solid #d9c27a;font:14px/1.5 system-ui,sans-serif;text-align:center">' . htmlspecialchars($words, ENT_QUOTES) . '</div>';
        return preg_replace('/<body\b[^>]*>/i', '$0' . $line, $html, 1) ?? $html;
    }

    private function sitePageHtml(string $pageId, string $source, string $path, bool $note): string
    {
        $meta = $this->metaOf($pageId);
        $title = $meta['title'] ?? (self::TITLES[$pageId] ?? $pageId);
        // The page for addresses not found is shown at any address, however deep (site.md §11): its
        // addresses are the site's path from the host's root (/fest/…), never ../ (Site::up).
        $notFound = $this->isNotFoundId($pageId);
        $depth = $notFound ? ($this->notFoundRoot() ?? 0) : Site::depth($path);
        // With languages (i18n.md §3–§5): the page's own language, the links to its pair's other pages
        // on the site in the head and the language switch, and its language's header and footer.
        $lang = $this->langs() === null ? null : $this->langOf($pageId);
        $renderer = $this->rendererAt($depth, $path, $lang);
        $renderer = $this->formsIn($renderer, $pageId);
        // The blog's latest posts and categories, and links to it, where the site has one (rendering.md §7.21).
        $renderer = $this->blogIn($renderer, $depth, Site::up($depth) . 'blog/');
        $doc = $this->format->parse($source);
        // Its own Html, before its layout and parts are put in (rawFor, rendering.md §7.23.4).
        $own = self::rawContents($doc);
        // Addresses from the site's root and the editor's pictures, as seen from this page (site.md §3.1).
        $this->site->relink($doc, $depth);
        // The page in its layout (classic-theme-import.md §3.7.4), before the parts: a layout names them too.
        $layout = $this->pageLayout($pageId, $lang, $depth);
        if ($layout !== null) {
            $doc = $this->inLayout($layout, $doc);
        }
        // The site's parts in their places (nocode-plugins.md §2.5), its layout's too: what they found
        // is noted for this page (the list's).
        $doc = $this->expandIn($doc, $depth, $note ? $pageId : null);
        // Not for search engines nor sharing: no address of its own, said noindex (site.md §11).
        $icon = $notFound ? $this->site->iconAt($depth) : null;
        $head = $notFound ? ['robots' => 'noindex', 'description' => $meta['description'] ?? ''] + ($icon === null ? [] : ['icon' => $icon]) : $this->siteHead($path, $doc, $meta['description'] ?? '', $lang);
        // Search Console's token on the site's top page; Google Analytics or Google Tag Manager on each
        // (analytics.md, tag-manager.md). The
        // top page says it is the site's for search engines (rendering.md §5.1).
        $head += $this->googleHead($depth, !$notFound && $path === 'index.html') + $this->siteData(!$notFound && $path === 'index.html');
        if ($lang !== null && !$notFound) {
            $pair = $this->livePair($pageId, $path);
            $renderer = $renderer->withLangSwitch(fn (string $indent, array $props = []): ?string => $this->langSwitch($pair, $lang, $depth, $indent, $props));
            $head += $this->alternates($pair);
        }
        // Only the published versions of the header and footer go in: never their drafts. The
        // page being written is marked in the menus that ask for it (rendering.md §7.13).
        [$header, $headerLang] = $this->partFor(Site::HEADER, $lang, $depth);
        [$footer, $footerLang] = $this->partFor(Site::FOOTER, $lang, $depth);
        // The page for addresses not found is no page of the menus: none is marked on it.
        self::markCurrentIn($notFound ? null : $path, $depth, $doc, $header, $footer);
        // Titled with the site's name in the page's language; the top page and its translations
        // with the name alone (rendering.md §5.2).
        $top = $pageId === 'top' || ($lang !== null && ($this->translationOf($pageId)['of'] ?? null) === 'top');
        // Its own title for search results and noindex over them, when set (wp-import.md §12.9).
        $head = $this->seoHead($pageId, Site::titledHead($this->robots($head), $title, $this->site->nameIn($lang), $top));
        // Its Html an admin trusted, as written (rendering.md §7.23); the rest sanitized.
        $html = $renderer->renderPage($doc, $title, $lang ?? 'ja', Site::up($depth) . 'style.css', $this->rawFor($pageId, $own, $doc), $head, $header, $footer, $this->pageScripts($doc, $depth, $header, $footer), $headerLang, $footerLang);
        return $html;
    }

    private function writeSitePage(string $pageId, ?string $source, bool $move): void
    {
        if ($this->isPart($pageId)) {
            // A part of the site's own published (in any way: from the editor, a schedule, a request, a
            // version gone back to): the names of its slots kept (noteUsedSlots).
            if ($source !== null && $this->isUserPart($pageId)) {
                $this->noteUsedSlots($pageId, $source);
            }
            $this->rewriteAll();
            if ($this->withBlog()) {
                $this->rewritePosts();
            }
            return;
        }
        $live = $this->livePath($pageId);
        if ($source === null) {
            if ($live !== null) {
                $this->removeOwned($live);
            }
            $this->notePartProblems($pageId, []);
            return;
        }
        $path = $move || $live === null ? $this->pathOf($pageId) : $live;
        try {
            $html = $this->sitePageHtml($pageId, $source, $path, true);
        } catch (SourceError | RenderError | PartError | TemplateError $e) {
            error_log('wge: cannot render ' . $pageId . ': ' . $e->getMessage());
            $this->notWritten[] = $pageId;
            // Its own parts or its header's or footer's: kept as it was, whichever (the list says it).
            if ($e instanceof PartError) {
                $this->notePartProblems($pageId, [self::keptProblem($e)]);
            }
            return;
        }
        if (!$this->writeOwned('style.css', '', $this->renderer->stylesheet()) || !$this->writeOwned($path, $pageId, $html)) {
            return;
        }
        if ($live !== null && $live !== $path) {
            $this->removeOwned($live);
            $this->movedFrom($pageId, $live, $path);
        }
    }

    /**
     * A published page went from $live to $path (site.md §3): its old address goes on to it
     * (redirects.md §2), and one from its new address to itself, kept from before, goes. The page
     * for addresses not found never moves (§11); a site's top page at index.html is the site's own address.
     */
    private function movedFrom(string $pageId, string $live, string $path): void
    {
        $redirects = $this->redirects();
        if ($redirects === null || $this->isNotFoundId($pageId)) {
            return;
        }
        $redirects->dropSelf('/' . Site::addressOf($path), 'page', $pageId);
        [$from] = Redirects::fromPath('/' . Site::addressOf($live));
        if ($from !== null) {
            $redirects->add([['from' => $from, 'kind' => 'page', 'id' => $pageId]], 'moved', null, $this->nowMs());
        }
    }

    // The site's map for search engines (site.md §4.1): every page WGE has written, at the address
    // it is seen from WGE_SITE_URL, the first page first. The ledger is the list of what is published
    // where. Without a site URL there are no addresses to write, so nothing is; a sitemap.xml WGE did
    // not write is left alone (writeOwned); with no page published, the one WGE wrote goes. Each page
    // and post says when it was published (lastmod: its live version's time, read from the database,
    // so the map written again is the same); the blog's lists, which no one publishes, say nothing.
    private function writeSitemap(): void
    {
        // Not for search engines (editions.md §5): one written before goes, none is written.
        if ($this->noindex) {
            $this->removeOwned(self::SITEMAP);
            return;
        }
        if ($this->siteUrl === null || preg_match('#^https?://[^\s"<>]+$#D', $this->siteUrl) !== 1) {
            return;
        }
        // When each page now on the site was published: its live version's time (ms).
        $published = [];
        foreach ($this->db->query('SELECT p.id, v.at FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published')->fetchAll(PDO::FETCH_NUM) as [$id, $at]) {
            $published[(string) $id] = (int) $at;
        }
        // Not the page for addresses not found (site.md §11), nor a page or post kept out of the search
        // results (wp-import.md §12.9).
        $hidden = array_fill_keys(array_map('strval', $this->db->query('SELECT id FROM page_meta WHERE noindex = 1')->fetchAll(PDO::FETCH_COLUMN)), true);
        $q = $this->db->prepare("SELECT path, page FROM site_files WHERE page != '' AND page != ? ORDER BY path");
        $q->execute([Site::NOT_FOUND]);
        $owners = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$path, $page]) {
            if (str_ends_with((string) $path, '.html') && !isset($hidden[(string) $page])) {
                $owners[(string) $path] = (string) $page;
            }
        }
        $paths = array_keys($owners);
        usort($paths, static fn (string $a, string $b): int => [$a !== 'index.html', $a] <=> [$b !== 'index.html', $b]);
        $when = [];
        foreach ($paths as $path) {
            $when[$path] = $published[$owners[$path]] ?? null;
        }
        if ($this->withBlog() && is_file($this->blogDir() . '/index.html')) {
            $when['blog/index.html'] = null;
            foreach ($this->listPages(true, 'post') as $post) {
                if (!isset($hidden[(string) $post['id']])) {
                    $when['blog/' . $post['id'] . '/index.html'] = $published[$post['id']] ?? null;
                }
            }
            // The pages of the categories, then the tags' (taxonomy.md §5.5): those written now.
            foreach ($this->termFiles('blog/') as $path) {
                $when[$path] = null;
            }
        }
        if ($when === []) {
            $this->removeOwned(self::SITEMAP);
            return;
        }
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach ($when as $path => $at) {
            $url = rtrim($this->siteUrl, '/') . '/' . Site::addressOf((string) $path);
            $xml .= '  <url><loc>' . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>'
                . ($at === null ? '' : '<lastmod>' . gmdate(DATE_W3C, intdiv($at, 1000)) . '</lastmod>') . "</url>\n";
        }
        $this->writeOwned(self::SITEMAP, '', $xml . "</urlset>\n");
    }

    // The head of a page of an edition being prepared says noindex first (editions.md §5); else as it is.
    private function robots(array $head): array
    {
        return $this->noindex ? ['robots' => 'noindex'] + $head : $head;
    }

    // As pageHead, for a site's page at $path: its address leaves off a last index.html. The site's
    // icon, its share picture for a page without a picture, and the type of its pages other than a
    // folder's index come from its settings (site.md §10); without them, as before. The site's name
    // is its name in $lang, the page's language, when it has one there (i18n.md §1).
    private function siteHead(string $path, Node $doc, string $description, ?string $lang = null): array
    {
        $head = ['description' => $description];
        $icon = $this->site->iconAt(Site::depth($path));
        if ($icon !== null) {
            $head['icon'] = $icon;
        }
        if ($this->siteUrl === null || preg_match('#^https?://[^\s"<>]+$#D', $this->siteUrl) !== 1) {
            return $head;
        }
        $url = rtrim($this->siteUrl, '/') . '/' . Site::addressOf($path);
        $head += ['url' => $url, 'type' => $this->site->typeOf($path), 'siteName' => $this->site->nameIn($lang)];
        // The page's own first picture is relative to it already (relink); the site's is from its root.
        // Its own that is not a WebP, else the site's, else its own WebP (media.md §10.2 の 3).
        $src = self::firstImage($doc, true);
        $image = $src === null ? $this->siteImageUrl() : self::resolveUrl($url, $src);
        if ($image === null && ($src = self::firstImage($doc)) !== null) {
            $image = self::resolveUrl($url, $src);
        }
        if ($image !== null) {
            $head['image'] = $image;
        }
        return $head;
    }

    // The site's share picture (site.md §10.1) as an address: a path from the site's root is under
    // WGE_SITE_URL, which may be a folder of its host (https://host/site/), not under the host's
    // root; an http(s) address as it is. Null without one or without a site URL.
    private function siteImageUrl(): ?string
    {
        $image = $this->site?->image();
        if ($image === null || $this->siteUrl === null || preg_match('#^https?://[^\s"<>]+$#D', $this->siteUrl) !== 1) {
            return null;
        }
        return self::resolveUrl(rtrim($this->siteUrl, '/') . '/', Site::relative($image, ''));
    }

    // A post of a site's blog (site.md §9): as pageHead, with the site's icon and share picture (§10).
    private function postHead(string $pageId, Node $doc, string $description): array
    {
        $head = $this->pageHead($pageId, $doc, $description, $this->blogUrl());
        $icon = $this->site->iconAt(2);
        if ($icon !== null) {
            $head['icon'] = $icon;
        }
        $image = $this->siteImageUrl();
        if (isset($head['url']) && !isset($head['image']) && $image !== null) {
            $head['image'] = $image;
        }
        return $head;
    }

    // The description, and where the page is seen for sharing (blog.md §5): the address and the
    // first picture on the page need the site's URL, so without one only the description is written.
    private function pageHead(string $pageId, Node $doc, string $description, ?string $base): array
    {
        $head = ['description' => $description];
        if ($base === null || preg_match('#^https?://[^\s"<>]+$#D', $base) !== 1) {
            return $head;
        }
        $url = rtrim($base, '/') . '/' . ($pageId === 'top' ? '' : "{$pageId}/");
        $head['url'] = $url;
        $head['type'] = $this->blog !== null ? 'article' : 'website';
        if ($this->blog !== null) {
            $head['siteName'] = $this->blog->title();
            // A post is one folder below the blog's.
            $head += $this->blog->feedHead('../');
        }
        // A post's featured picture, else its first (blog.md §15): a site's posts are two folders down, relinked.
        // One that is not a WebP, else the site's (postHead adds it), else its own WebP (media.md §10.2 の 3).
        $src = $this->postImage($pageId, $doc, $this->withBlog() ? 2 : 1);
        if ($src === null && $this->siteImageUrl() === null) {
            $src = $this->postImage($pageId, $doc, $this->withBlog() ? 2 : 1, false);
        }
        $image = $src === null ? null : self::resolveUrl($url, $src);
        if ($image !== null) {
            $head['image'] = $image;
        }
        return $head;
    }

    // A published post's featured picture, else its first, as the contents page sees it (blog.md §7, §15), or null.
    private function contentsImage(string $pageId): ?string
    {
        $source = (new PageStore($this->db, $pageId, $this->now))->publishedSource();
        if ($source === null) {
            return null;
        }
        // As written in the post (../media/…), which contentsImageOf reads; the source read only without one.
        $featured = $this->featuredOf($pageId);
        try {
            $src = $featured !== null ? '../media/' . $featured : self::firstImage($this->format->parse($source));
        } catch (SourceError) {
            return null;
        }
        return $src === null ? null : self::contentsImageOf($src, $this->withBlog() ? '../' : '');
    }

    // A picture of a post, as written in it, seen from the contents page one folder up: one the
    // editor uploaded (../media/…) or an http(s) address. Anything else shows no picture.
    public static function contentsImageOf(string $src, string $up = ''): ?string
    {
        if (preg_match('#^\.\./(media/[0-9a-f]{16}\.(?:jpg|png|gif|webp))$#D', $src, $m) === 1) {
            return $up . $m[1];
        }
        return preg_match('#^https?://[^\s"<>]+$#D', $src) === 1 ? $src : null;
    }

    // The first picture in $node; with $share, the first that is not a WebP (media.md §10.2 の 3: not
    // every service shows one when a page is shared, so og:image and structured data take none).
    private static function firstImage(Node $node, bool $share = false): ?string
    {
        if ($node->type === 'Image' && is_string($node->props['src'] ?? null) && !($share && self::isWebp($node->props['src']))) {
            return $node->props['src'];
        }
        foreach ($node->children ?? [] as $child) {
            if (($src = self::firstImage($child, $share)) !== null) {
                return $src;
            }
        }
        return null;
    }

    /** Whether $src names a WebP: its path (before any ? or #) ends in .webp, in any case. */
    private static function isWebp(string $src): bool
    {
        return preg_match('#\.webp$#i', (string) preg_replace('/[?#].*$/s', '', $src)) === 1;
    }

    // $ref against the page's address $base (http or https, ending in "/"): absolute http(s) URLs
    // as they are, paths from the site root and relative paths resolved; anything else is null.
    public static function resolveUrl(string $base, string $ref): ?string
    {
        if (preg_match('#^https?://[^\s"<>]+$#D', $ref) === 1) {
            return $ref;
        }
        if ($ref === '' || preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:|^//|[\s"<>\\\\]#', $ref) === 1 || preg_match('#^(https?://[^/]+)(/.*)$#D', $base, $b) !== 1) {
            return null;
        }
        [, $origin, $basePath] = $b;
        $suffix = '';
        if (preg_match('/^([^?#]*)([?#].*)$/sD', $ref, $parts) === 1) {
            [, $ref, $suffix] = $parts;
        }
        $segments = str_starts_with($ref, '/') ? [] : explode('/', substr($basePath, 1, (int) strrpos($basePath, '/')));
        array_pop($segments);
        foreach (explode('/', ltrim($ref, '/')) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        return $origin . '/' . implode('/', $segments) . $suffix;
    }

    /**
     * Writes every published page again, with the blog's contents page, its feed and style.css:
     * after a new version of WGE or a new theme, the site looks as the next publish would make it.
     * Drafts and the database are not changed. Returns the ids written (server.md §6).
     *
     * @return list<string>
     */
    public function rebuildSite(): array
    {
        $ids = $this->rebuildPages();
        // The pages put at old addresses as the site is now (redirects.md §2).
        $this->syncRedirects();
        return $ids;
    }

    /**
     * The files of the site this request (or command) could not write whole, each left as it was (the
     * folder full, say), by their paths in the site's folder: the command line's --rebuild says them.
     *
     * @return list<string>
     */
    public function unsaved(): array
    {
        return Rewrites::names($this->notSaved);
    }

    /**
     * Whether anything is published (a page, a post, a part, an entry, one deleted since too) or in the
     * ledger of the files WGE wrote: a site with neither has no file in its folder that a version before
     * wrote, nothing for Rewrites to write again.
     */
    public function hasPublished(): bool
    {
        return $this->db->query('SELECT 1 FROM pages WHERE published IS NOT NULL LIMIT 1')->fetchColumn() !== false
            || $this->db->query('SELECT 1 FROM site_files LIMIT 1')->fetchColumn() !== false;
    }

    /**
     * Every published page left to write again later (Rewrites, "unsaved": by cron, or where it does not
     * run the editors' requests), after a file of the site could not be written now (the folder full:
     * SiteFiles::replace, the review of #196). Whether it is noted (none without Rewrites, as behind a front).
     */
    public function rewriteLater(): bool
    {
        if ($this->rewrites === null) {
            return false;
        }
        try {
            $this->rewrites->add('unsaved', $this->rebuildUnits());
            return true;
        } catch (\Throwable $e) {
            error_log('wge: the pages to write again could not be noted: ' . $e->getMessage());
            return false;
        }
    }

    /** @return list<string> */
    private function rebuildPages(): array
    {
        foreach ($this->rebuildUnits() as $unit) {
            if ($unit !== '@redirects') {
                $this->rebuildUnit($unit);
            }
        }
        if ($this->site === null) {
            return $this->plainPageIds();
        }
        return [...$this->sitePageIds(), ...($this->withBlog() ? array_column($this->listPages(true, 'post'), 'id') : [])];
    }

    /**
     * What writing every published page again is made of, in its order: rebuildSite() writes them all
     * at once, Rewrites a few at a time (site.md §3.2). "@prepare" (the plugins' scripts and pictures,
     * Google's files); a site's "page:<id>" (each page WGE wrote, again where it is: only files in the
     * ledger are touched, site.md §4), its blog's "post:<id>" and "@blog" (its contents page and feed;
     * none for a past edition, whose blog stays the root's, editions.md §9.1) and "@sitemap"; else
     * "site:<id>" (a blog alone's pages, or those of pages without a site), "@blog" and "@style";
     * then "@redirects" (the pages put at old addresses as the site is now, redirects.md §2).
     *
     * @return list<string>
     */
    public function rebuildUnits(): array
    {
        $units = ['@prepare'];
        if ($this->site !== null) {
            foreach ($this->sitePageIds() as $id) {
                $units[] = 'page:' . $id;
            }
            if ($this->withBlog() && !$this->past) {
                foreach (array_column($this->listPages(true, 'post'), 'id') as $id) {
                    $units[] = 'post:' . $id;
                }
                $units[] = '@blog';
            }
            $units[] = '@sitemap';
        } else {
            foreach ($this->plainPageIds() as $id) {
                $units[] = 'site:' . $id;
            }
            $units[] = '@blog';
            $units[] = '@style';
        }
        $units[] = '@redirects';
        return $units;
    }

    /**
     * Writes one of rebuildUnits() again, as the site is now (a page gone since is passed over). Only
     * a unit this site's shape makes is written (the review of #182: what is left is read from the data
     * folder): a page of the ledger that is not a part (a part's would write every page), a post of a
     * blog of a site, a page of a site without one, and the rest by their names; any other is passed
     * over. Returns what could not be written, each left as it was: "failed", what could not be made (a
     * page whose source cannot be read any more, by its id; "blog" for the blog's contents page), and
     * "unsaved", the files not written whole (the folder full, say: by their paths in the site's folder).
     *
     * @return array{failed: list<string>, unsaved: list<string>, skipped?: true}
     */
    public function rebuildUnit(string $unit): array
    {
        $this->notWritten = [];
        // What this request could not write before stays noted (the answer says it, handle()).
        $saved = count($this->notSaved);
        [$kind, $id] = array_pad(explode(':', $unit, 2), 2, '');
        if (!$this->unitMade($kind, $id)) {
            return ['failed' => [], 'unsaved' => [], 'skipped' => true];
        }
        $source = fn (): ?string => (new PageStore($this->db, $id, $this->now))->publishedSource();
        try {
            match ($kind) {
                // The plugins' scripts first, as the pages load them, copied again even if this request
                // did already; the pictures the plugins' parts use, put back if one went (nocode-plugins.md
                // §4.2); Google Analytics' and Google Tag Manager's files as the settings say now. The
                // categories and tags as they are now (a restore may have put others back), and the posts
                // and which pages are without a layout.
                '@prepare' => (function (): void {
                    $this->termsNow = null;
                    $this->blogNow = null;
                    $this->layoutTable = null;
                    $this->titlesTable = null;
                    $this->scriptsCopied = false;
                    $this->copyScripts();
                    $this->addPluginMedia();
                    $this->syncGoogleFiles();
                })(),
                'page' => ($s = $source()) === null ? null : $this->writeSitePage($id, $s, false),
                'post' => $this->writePost($id, $source()),
                'site' => $this->writeSite($id, $source()),
                '@blog' => $this->writeBlog(),
                '@sitemap' => $this->writeSitemap(),
                '@style' => $this->writeAtomically($this->siteDir . '/style.css', $this->styleOf($this->siteDir)),
                '@redirects' => $this->syncRedirects(),
                default => null,
            };
        } catch (PageNotLoaded) {
            // Gone since the list was made: nothing to write.
        }
        return ['failed' => array_values(array_unique($this->notWritten)), 'unsaved' => array_values(array_unique(array_slice($this->notSaved, $saved)))];
    }

    /**
     * Whether rebuildUnits() makes a unit of $kind and $id for this site as it is now (rebuildUnit
     * writes no other): a page of the ledger, not a part (a part's would write every page); a published
     * post of a blog of a site; a published page of a site without one, as plainPageIds() lists them
     * (not a blog's header or footer: theirs writes every post); the rest by the shape they are for.
     */
    private function unitMade(string $kind, string $id): bool
    {
        $published = function () use ($id): bool {
            $q = $this->db->prepare('SELECT 1 FROM pages WHERE id = ? AND published IS NOT NULL AND id NOT IN (SELECT id FROM deleted_pages)');
            $q->execute([$id]);
            return $q->fetchColumn() !== false;
        };
        return match ($kind) {
            '@prepare', '@redirects' => true,
            '@blog' => $this->site === null || ($this->withBlog() && !$this->past),
            '@sitemap' => $this->site !== null,
            '@style' => $this->site === null,
            'page' => $this->site !== null && !$this->isPart($id) && (function () use ($id): bool {
                $q = $this->db->prepare('SELECT 1 FROM site_files WHERE page = ? LIMIT 1');
                $q->execute([$id]);
                return $q->fetchColumn() !== false;
            })(),
            'post' => $this->site !== null && $this->withBlog() && !$this->past && $this->isPost($id) && $published(),
            'site' => $this->site === null && !($this->hasParts() && $this->isPart($id)) && !$this->isEntryId($id) && !$this->isNotFoundId($id) && !($this->blog !== null && $id === 'top') && $published(),
            default => false,
        };
    }

    /** The pages of a site WGE wrote (the ledger, site.md §4), by id. @return list<string> */
    private function sitePageIds(): array
    {
        return array_map('strval', $this->db->query("SELECT DISTINCT page FROM site_files WHERE page != '' ORDER BY page")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** The published pages of a blog alone, or of pages without a site (the top among them), by id. @return list<string> */
    private function plainPageIds(): array
    {
        $ids = array_column($this->listPages(true), 'id');
        if ($this->blog === null && !in_array('top', $ids, true) && $this->db->query("SELECT 1 FROM pages WHERE id = 'top' AND published IS NOT NULL")->fetchColumn() !== false) {
            array_unshift($ids, 'top');
        }
        return $ids;
    }

    // The blog's contents page and feed, from the published posts (blog.md).
    private function writeBlog(): void
    {
        if ($this->blog === null) {
            return;
        }
        $posts = array_map(
            fn (array $p): array => ['id' => $p['id'], 'title' => $p['title'], 'date' => $p['date'] ?? '1970-01-01', 'description' => $p['description'], 'image' => $this->contentsImage($p['id'])],
            $this->listPages(true, $this->withBlog() ? 'post' : null),
        );
        // The published posts of each category and tag, and the categories that have any (taxonomy.md §5.3).
        $of = $this->termPosts(array_column($posts, 'id'));
        $categories = $this->categoryLinks($of);
        try {
            // A blog's contents page is its folder's index (depth 0); a site's blog is one folder down.
            $depth = $this->withBlog() ? 1 : 0;
            $header = $this->partOf(Site::HEADER, $depth);
            $footer = $this->partOf(Site::FOOTER, $depth);
            $icon = null;
            $scripts = [];
            if ($this->withBlog()) {
                // The site's header and footer marked for the contents page, its icon, and the
                // script of a menu that folds in them (site.md §10, plugins.md §8.4).
                self::markCurrentIn('blog/index.html', 1, $header, $footer);
                $icon = $this->site->iconAt(1);
                $scripts = $this->pageScripts($this->format->parse(''), 1, $header, $footer);
            }
            // A blog alone's contents page is the site's top page (analytics.md). With no post published
            // it is written as before (it says there is none yet), and so is nothing of Google's: the site
            // stays one where nothing was published (site-settings.md §3.2). As the top page, it also says it
            // is the site's for search engines (rendering.md §5.1).
            $more = ($icon === null ? [] : ['icon' => $icon]) + ($posts === [] ? [] : $this->googleHead($depth, !$this->withBlog()) + $this->siteData(!$this->withBlog()));
            // In the list's layout (classic-theme-import.md §3.7): its ListTitle and PostList, written
            // here, in place of the blog's own heading and list. Without one, as before.
            $layout = $this->withBlog() ? $this->layoutOf(Site::layoutId('posts'), 1) : null;
            // In pages where the blog keeps its categories and tags (blog.md §14): the first here, the
            // others with them (writeTerms). An edition's and a past one's, all on one page, as before.
            $pages = $this->taxonomy() !== null ? Blog::pageCount(count($posts)) : 1;
            // A site's blog's lists are titled with the site's name; a blog alone's are titled with its
            // name already, and nothing is added (rendering.md §5.2).
            $listName = $this->withBlog() ? $this->titleName($this->blogLang()) : '';
            if ($layout !== null) {
                $doc = $this->expandIn($this->inLayout($layout, null), 1);
                self::markCurrentIn('blog/index.html', 1, $doc);
                $renderer = $this->blogIn($this->rendererAt(1), 1, './', ['list' => ['posts' => $pages > 1 ? Blog::pageOf($posts, 1) : $posts, 'term' => null, 'current' => null, 'page' => 1, 'pages' => $pages]]);
                $files = [
                    'index.html' => $renderer->renderPage($doc, $this->blog->title(), $this->blogLang(), 'style.css', false, Site::titledHead($this->blog->contentsHead($more), $this->blog->title(), $listName), $header, $footer, $this->pageScripts($doc, 1, $header, $footer)),
                    'feed.xml' => $this->blogOut()->feed($posts),
                ];
            } else {
                // The blog's boxes and links in the site's header and footer filled, as on its other pages.
                $files = $this->blogOut()->files($posts, $header, $footer, $more, $scripts, $categories, $this->withBlog() ? $this->blogIn($this->renderer, 1, './') : null, $pages > 1, $listName);
            }
        } catch (SourceError | RenderError | PartError | TemplateError $e) {
            error_log('wge: cannot render the blog contents: ' . $e->getMessage());
            $this->notWritten[] = 'blog';
            return;
        }
        $dir = $this->blogDir();
        // Each written whole or left as it was (writeAtomically notes the one that is not).
        $this->writeAtomically($dir . '/style.css', $this->styleOf($dir));
        foreach ($files as $name => $content) {
            if ($content === null) {
                if (is_file($dir . '/' . $name)) {
                    unlink($dir . '/' . $name);
                }
            } else {
                $this->writeAtomically($dir . '/' . $name, $content);
            }
        }
        // Every way that writes the contents page writes these too, so all agree (taxonomy.md §2.8).
        $this->writeTerms($posts, $of, $categories);
    }

    // ------------------------------------------------------------ a blog's categories and tags (taxonomy.md)

    /**
     * The blog's categories and tags: a blog's, alone or in a site, never an edition's, whose posts a
     * switch moves to another database without them (taxonomy.md §2.2); null elsewhere. A WordPress
     * import makes them with import(), gives each post its own with assign(), and then calls
     * rebuildSite() once (§7).
     */
    public function taxonomy(): ?Taxonomy
    {
        if ($this->blog === null || $this->edition !== null || $this->past) {
            return null;
        }
        return $this->taxonomy ??= new Taxonomy($this->db);
    }

    /**
     * The categories and tags as they are now, read once until they change: each kind in its order
     * (Taxonomy::all), every one by id, and which posts have which. All empty without them.
     *
     * @return array{category: list<array<string, mixed>>, tag: list<array<string, mixed>>, byId: array<int, array<string, mixed>>, posts: array<string, array{categories: list<int>, tags: list<int>}>}
     */
    private function termsNow(): array
    {
        if ($this->termsNow !== null) {
            return $this->termsNow;
        }
        $now = ['category' => [], 'tag' => [], 'byId' => [], 'posts' => []];
        $taxonomy = $this->taxonomy();
        if ($taxonomy !== null && $taxonomy->exists()) {
            foreach (Taxonomy::KINDS as $kind) {
                $now[$kind] = $taxonomy->all($kind);
                foreach ($now[$kind] as $t) {
                    $now['byId'][$t['id']] = $t;
                }
            }
            $now['posts'] = $taxonomy->assignments();
        }
        return $this->termsNow = $now;
    }

    /** A post's "terms" for its row and its meta, when it has any; nothing otherwise (as before). */
    private function termsShown(string $pageId): array
    {
        $terms = $this->termsNow()['posts'][$pageId] ?? null;
        return $terms === null ? [] : ['terms' => $terms];
    }

    /** Where the page of one is, from the blog's folder: category/<slug>/ or tag/<slug>/. */
    private static function termAddress(array $term): string
    {
        return Taxonomy::FOLDERS[$term['kind']] . '/' . $term['slug'] . '/';
    }

    /**
     * A post's categories and tags as links from it (../category/<slug>/) for its frame (taxonomy.md
     * §5.2); null when it has none, so the post is written as before.
     *
     * @return array{categories: list<array{name: string, href: string}>, tags: list<array{name: string, href: string}>}|null
     */
    private function frameTerms(string $pageId): ?array
    {
        $now = $this->termsNow();
        $terms = $now['posts'][$pageId] ?? null;
        if ($terms === null) {
            return null;
        }
        $link = static fn (int $id): array => ['name' => (string) $now['byId'][$id]['name'], 'href' => '../' . self::termAddress($now['byId'][$id])];
        return ['categories' => array_map($link, $terms['categories']), 'tags' => array_map($link, $terms['tags'])];
    }

    /**
     * Which of the published posts $live each category and tag has, by its id: a category's own and
     * its descendants' (taxonomy.md §2.5). Those with none are not in it.
     *
     * @param list<string> $live
     * @return array<int, array<string, true>>
     */
    private function termPosts(array $live): array
    {
        $now = $this->termsNow();
        if ($now['byId'] === []) {
            return [];
        }
        $live = array_flip($live);
        $direct = [];
        foreach ($now['posts'] as $page => $terms) {
            if (isset($live[$page])) {
                foreach ([...$terms['categories'], ...$terms['tags']] as $id) {
                    $direct[$id][$page] = true;
                }
            }
        }
        $of = $direct;
        foreach ($now['category'] as $c) {
            // Each category's own posts go to every category above it (a loop is stopped).
            $seen = [$c['id'] => true];
            for ($up = $c['parent']; $up !== null && isset($now['byId'][$up]) && !isset($seen[$up]); $up = $now['byId'][$up]['parent']) {
                $seen[$up] = true;
                foreach ($direct[$c['id']] ?? [] as $page => $yes) {
                    $of[$up][$page] = true;
                }
            }
        }
        return $of;
    }

    /**
     * The categories that have a published post, in their order, as links from the blog's folder, for
     * the contents page and the pages of categories and tags; none: as before.
     *
     * @param array<int, array<string, true>> $of termPosts()
     * @return list<array{id: int, name: string, href: string}>
     */
    private function categoryLinks(array $of): array
    {
        $links = [];
        foreach ($this->termsNow()['category'] as $c) {
            if (($of[$c['id']] ?? []) !== []) {
                $links[] = ['id' => $c['id'], 'name' => $c['name'], 'href' => self::termAddress($c)];
            }
        }
        return $links;
    }

    /**
     * The files of the ledger this one writes no more (editions.md §14.14): the pages of the blog's
     * categories and tags and of the lists after their first, written before it was an edition (an
     * edition has none, taxonomy.md §2.2); none where they are written (taxonomy() is not null).
     *
     * @return list<string>
     */
    public function filesNotWritten(): array
    {
        return $this->taxonomy() === null ? $this->termFiles(null, true) : [];
    }

    /**
     * The files WGE wrote for the pages of categories and tags, from the ledger: those under $base
     * (the blog's folder, "blog/" in a site), the categories' then the tags', each by path; or, with
     * $base null, those under either (a blog alone may have become a site's, or the other way). Their
     * first pages only, or with $paging the lists' pages after the first too (blog.md §14): the
     * categories' and tags' (…/page/<n>/index.html) and the contents' (page/<n>/index.html, that form
     * only: nothing else WGE wrote at a site's root page/ is taken for one).
     *
     * @return list<string>
     */
    private function termFiles(?string $base, bool $paging = false): array
    {
        $out = [];
        $q = $this->db->prepare("SELECT path FROM site_files WHERE page = '' AND substr(path, 1, ?) = ? ORDER BY path");
        // Not the pages put at a WordPress site's old addresses of its categories (/category/<slug>/ in
        // a site whose blog is in blog/, redirects.md §2): those are the redirects', never taken away here.
        $stubs = $this->redirects?->stubPaths() ?? [];
        foreach ($base === null ? ['', 'blog/'] : [$base] as $b) {
            foreach ([...array_values(Taxonomy::FOLDERS), ...($paging ? [Blog::PAGES] : [])] as $folder) {
                $prefix = $b . $folder . '/';
                $q->execute([strlen($prefix), $prefix]);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $path) {
                    $path = (string) $path;
                    if (isset($stubs[$path])) {
                        continue;
                    }
                    $rest = substr($path, strlen($b));
                    if ($folder === Blog::PAGES ? preg_match('#^' . Blog::PAGES . '/[1-9][0-9]*/index\.html$#D', $rest) !== 1 : !$paging && preg_match('#/' . Blog::PAGES . '/[1-9][0-9]*/index\.html$#D', $rest) === 1) {
                        continue;
                    }
                    $out[] = $path;
                }
            }
        }
        return $out;
    }

    /**
     * The page of the posts of each category and tag that has a published post (taxonomy.md §5.3), in
     * the blog's category/ and tag/, as files of the ledger: never over a file WGE did not write
     * (site.md §4). Those WGE wrote before that no published post has now are taken away; a file that
     * is as it would be written is left as it is. In a site, the sitemap follows when the pages change.
     * Where none were ever made, only the ledger is read. With them, the pages of the lists after their
     * first (blog.md §14): the contents' in page/<n>/ of the blog's folder, each category's and tag's in
     * page/<n>/ of its own, PER_PAGE posts each; those no longer needed are taken away as the others.
     *
     * @param list<array{id: string, title: string, date: string, description: string, image: string|null}> $posts the published posts, newest first, as the contents page lists them
     * @param array<int, array<string, true>> $of termPosts()
     * @param list<array{id: int, name: string, href: string}> $categories categoryLinks()
     */
    private function writeTerms(array $posts, array $of, array $categories): void
    {
        if ($this->taxonomy() === null) {
            return;
        }
        $had = $this->termFiles(null, true);
        $now = $this->termsNow();
        if ($had === [] && $of === [] && count($posts) <= Blog::PER_PAGE) {
            return;
        }
        $base = $this->withBlog() ? 'blog/' : '';
        // category/<slug>/ and page/<n>/ in the blog's folder, which is the site's blog/ in a site (site.md
        // §9); the pages of a category or tag after its first, two folders further down.
        $depth = $this->withBlog() ? 3 : 2;
        $wanted = [];
        // The site's header and footer for a page $d folders down, its icon, a menu's script and Google's.
        $frames = [];
        $frame = function (int $d) use (&$frames): array {
            if (isset($frames[$d])) {
                return $frames[$d];
            }
            $header = $this->partOf(Site::HEADER, $d);
            $footer = $this->partOf(Site::FOOTER, $d);
            $more = [];
            $scripts = [];
            if ($this->withBlog()) {
                // As the contents page: the site's menus mark the blog, with its icon and a menu's script.
                self::markCurrentIn('blog/' . Taxonomy::FOLDERS['category'] . '/index.html', $d, $header, $footer);
                $icon = $this->site->iconAt($d);
                $more = $icon === null ? [] : ['icon' => $icon];
                $scripts = $this->pageScripts($this->format->parse(''), $d, $header, $footer);
            }
            return $frames[$d] = [$header, $footer, $more + $this->googleHead($d, false), $scripts];
        };
        try {
            $frame($depth);
        } catch (SourceError | RenderError | PartError $e) {
            // The header or footer cannot be read (a bug: drafts are checked when saved): the pages stay as they are.
            error_log('wge: cannot render the pages of categories and tags: ' . $e->getMessage());
            $this->notWritten[] = 'blog/' . Taxonomy::FOLDERS['category'];
            return;
        }
        $blogUrl = $this->blogUrl();
        $blogUrl = $blogUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $blogUrl) === 1 ? rtrim($blogUrl, '/') . '/' : null;
        // In the list's layout, as the contents page (classic-theme-import.md §3.7).
        $layout = $this->withBlog() ? $this->layoutOf(Site::layoutId('posts'), $depth) : null;
        // The posts with their pictures as seen from $up below the blog's folder (the contents page's are from it).
        $seenFrom = static fn (array $list, string $up): array => array_map(static fn (array $p): array => ['image' => $p['image'] === null || preg_match('#^https?://#', $p['image']) === 1 ? $p['image'] : $up . $p['image']] + $p, $list);
        // One page of a list: of $t, a category or tag, or with null the contents'; page $n of its $list,
        // the posts' pictures as seen from there (seenFrom, made once for each depth of a list).
        $page = function (?array $t, array $list, int $n) use ($base, $depth, $frame, $blogUrl, $layout, $categories, &$wanted): void {
            $address = ($t === null ? '' : self::termAddress($t)) . Blog::pageAddress($n);
            $path = $base . $address . 'index.html';
            // Two folders below the list's first page after it (page/<n>/); a category's first is as deep as the contents' others.
            $d = $t !== null && $n > 1 ? $depth + 2 : $depth;
            $up = $d === $depth ? '../../' : '../../../../';
            try {
                [$header, $footer, $more, $scripts] = $frame($d);
                if ($t === null) {
                    $head = $this->blog->contentsHead($more, $up);
                    if (isset($head['url'])) {
                        $head['url'] .= $address;
                    }
                } else {
                    $head = ['description' => $t['description']] + ($blogUrl === null ? [] : ['url' => $blogUrl . $address, 'type' => 'website', 'siteName' => $this->blog->title()]) + $this->blog->feedHead($up) + $more;
                }
                if ($layout !== null) {
                    $doc = $this->expandIn($this->inLayout($layout, null), $d);
                    self::markCurrentIn('blog/' . Taxonomy::FOLDERS['category'] . '/index.html', $d, $doc);
                    $renderer = $this->blogIn($this->rendererAt($d), $d, $up, ['list' => ['posts' => Blog::pageOf($list, $n), 'term' => $t, 'current' => $t !== null && $t['kind'] === 'category' ? $t['id'] : null, 'page' => $n, 'pages' => Blog::pageCount(count($list))]]);
                    // As Blog titles its lists (contentsPage, archive): the site's name after (rendering.md §5.2),
                    // in the blog's language (§7.22.6).
                    $title = $t === null ? Blog::pageTitle($this->blog->title(), $n, $this->blogLang()) : $this->blogOut()->termPageTitle($t['kind'], $t['name'], $n);
                    $wanted[$path] = $renderer->renderPage($doc, $title, $this->blogLang(), $up . 'style.css', false, Site::titledHead($this->robots($head), $title, $this->titleName($this->blogLang())), $header, $footer, $this->pageScripts($doc, $d, $header, $footer));
                } elseif ($t === null) {
                    // A blog alone's contents pages are titled with its name already (writeBlog).
                    $wanted[$path] = $this->blogOut()->contentsPage($n, $list, $up, $categories, $header, $footer, $this->robots($head), $scripts, $this->withBlog() ? $this->blogIn($this->renderer, $d, $up) : null, $this->withBlog() ? $this->titleName($this->blogLang()) : '');
                } else {
                    $wanted[$path] = $this->blogOut()->archive($t['kind'], $t['id'], $t['name'], $t['description'], $list, $up, $categories, $header, $footer, $this->robots($head), $scripts, $this->withBlog() ? $this->blogIn($this->renderer, $d, $up) : null, $n, $this->titleName($this->blogLang()));
                }
            } catch (SourceError | RenderError | PartError | TemplateError $e) {
                // One that cannot be written (a bug) keeps the page it had; the others are written.
                error_log('wge: cannot render ' . $path . ': ' . $e->getMessage());
                $this->notWritten[] = $path;
                $wanted[$path] = null;
            }
        };
        // The contents' pages after its first, which writeBlog writes: two folders down (page/<n>/).
        $pages = Blog::pageCount(count($posts));
        $seen = $pages > 1 ? $seenFrom($posts, '../../') : [];
        for ($n = 2; $n <= $pages; $n++) {
            $page(null, $seen, $n);
        }
        foreach ([...$now['category'], ...$now['tag']] as $t) {
            if (($of[$t['id']] ?? []) === []) {
                continue;
            }
            $list = array_values(array_filter($posts, static fn (array $p): bool => isset($of[$t['id']][$p['id']])));
            $pages = Blog::pageCount(count($list));
            // Its first page two folders down (category/<slug>/), its others four (…/page/<n>/).
            $seen = [1 => $seenFrom($list, '../../'), 2 => $pages > 1 ? $seenFrom($list, '../../../../') : []];
            for ($n = 1; $n <= $pages; $n++) {
                $page($t, $seen[min($n, 2)], $n);
            }
        }
        // As writeOwned and removeOwned, but the ledger in one write for all (a blog may have hundreds
        // of these pages; a sync to the disk for each was most of the time). Rows go in before their
        // files and out after them, so a server that stops a long request never leaves a file WGE
        // wrote without its row (it would then never be written again, site.md §4): a row whose file
        // was not written yet is written by the next run.
        $write = [];
        foreach ($wanted as $path => $html) {
            $file = $this->siteDir . '/' . $path;
            if ($html === null || (in_array($path, $had, true) && is_file($file) && file_get_contents($file) === $html)) {
                continue;
            }
            if (!$this->mayWrite($path, '')) {
                error_log('wge: not writing ' . $path . ': a file WGE did not write is there');
                continue;
            }
            $write[$path] = $html;
        }
        $gone = array_values(array_filter($had, static fn (string $path): bool => !array_key_exists($path, $wanted)));
        if ($write !== []) {
            $this->inOneWrite(function () use ($write): void {
                $add = $this->db->prepare("INSERT OR REPLACE INTO site_files (path, page) VALUES (?, '')");
                foreach (array_keys($write) as $path) {
                    $add->execute([$path]);
                }
            });
            foreach ($write as $path => $html) {
                // Written whole or left as it was (writeAtomically notes the one that is not).
                $this->writeAtomically($this->siteDir . '/' . $path, $html);
            }
        }
        if ($gone !== []) {
            foreach ($gone as $path) {
                $this->removeWritten($path);
            }
            $this->inOneWrite(function () use ($gone): void {
                $drop = $this->db->prepare("DELETE FROM site_files WHERE path = ? AND page = ''");
                foreach ($gone as $path) {
                    $drop->execute([$path]);
                }
            });
        }
        if ($this->withBlog() && $this->termFiles(null, true) !== $had) {
            $this->writeSitemap();
        }
    }

    // Runs $work in one write of the database (one sync to the disk for many rows), or as a part of
    // the one its caller holds. (PDO's inTransaction() does not see a BEGIN sent by exec() on PHP 8.3.)
    private function inOneWrite(\Closure $work): void
    {
        try {
            $this->db->exec('BEGIN IMMEDIATE');
        } catch (\PDOException $e) {
            if (!str_contains($e->getMessage(), 'within a transaction')) {
                throw $e;
            }
            $work();
            return;
        }
        try {
            $work();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * GET /api/terms lists them; POST /api/terms makes one, POST /api/terms/{id} gives one a new name,
     * parent or description, and POST /api/terms/{id}/delete deletes one (taxonomy.md §4). Changing
     * and deleting write the published posts and the blog's pages again; making one writes nothing,
     * as no post has it yet.
     */
    private function termsWay(string $method, ?int $id, ?string $action, string $body, array $headers): array
    {
        if ($id === null && $method === 'GET') {
            return self::reply(200, ['ok' => true] + $this->termsList());
        }
        if ($method !== 'POST') {
            return self::reply(405, ['ok' => false, 'reason' => 'method']);
        }
        [$problem, $input] = self::postInput($body, $headers);
        if ($problem !== null) {
            return $problem;
        }
        $taxonomy = $this->taxonomy();
        if ($id === null) {
            $result = $taxonomy->create($input['kind'] ?? null, $input['name'] ?? null, $input['parent'] ?? null, $input['description'] ?? '');
        } elseif ($action === 'delete') {
            $result = $taxonomy->delete($id);
        } else {
            $result = $taxonomy->update($id, $input['name'] ?? null, array_key_exists('parent', $input), $input['parent'] ?? null, array_key_exists('description', $input), $input['description'] ?? null);
        }
        $this->termsNow = null;
        $this->blogNow = null;
        if (!$result['ok']) {
            return self::reply(['bad-request' => 400, 'not-found' => 404, 'name-taken' => 409, 'too-many' => 409][$result['reason']] ?? 422, $result);
        }
        if ($id !== null) {
            // Its name is in the posts that have it; its page and the list of categories change.
            $this->rewriteBlogPosts();
            $this->writeBlog();
            // The pages that list the categories and tags (§8.3 の 6).
            $this->rewriteBlogLists(false);
            $this->syncRedirects();
        }
        return self::reply(200, isset($result['term']) ? ['ok' => true, 'term' => $this->termOut($result['term'])] : $result);
    }

    /** One as the API gives it: its address from the blog's folder, and $more (its counts). */
    private function termOut(array $term, array $more = []): array
    {
        return ['id' => $term['id'], 'kind' => $term['kind'], 'name' => $term['name'], 'slug' => $term['slug']]
            + ($term['kind'] === 'category' ? ['parent' => $term['parent']] : [])
            + ['description' => $term['description'], 'address' => self::termAddress($term)] + $more;
    }

    /**
     * Both kinds in their order, each with how many posts have it ("posts", not those in the trash) and
     * how many of those are published; a category with its depth in the tree.
     *
     * @return array{categories: list<array<string, mixed>>, tags: list<array<string, mixed>>}
     */
    private function termsList(): array
    {
        $now = $this->termsNow();
        $published = [];
        foreach ($this->listPages(false, $this->withBlog() ? 'post' : null) as $p) {
            $published[$p['id']] = $p['published'];
        }
        $count = [];
        foreach ($now['posts'] as $page => $terms) {
            if (!isset($published[$page])) {
                continue;
            }
            foreach ([...$terms['categories'], ...$terms['tags']] as $id) {
                $count[$id] = [($count[$id][0] ?? 0) + 1, ($count[$id][1] ?? 0) + ($published[$page] ? 1 : 0)];
            }
        }
        $out = [];
        foreach (['category' => 'categories', 'tag' => 'tags'] as $kind => $key) {
            $out[$key] = array_map(fn (array $t): array => $this->termOut($t, ['posts' => $count[$t['id']][0] ?? 0, 'published' => $count[$t['id']][1] ?? 0] + ($kind === 'category' ? ['depth' => $t['depth']] : [])), $now[$kind]);
        }
        return $out;
    }

    /**
     * Writes $file whole or not at all: another file beside it, renamed over it once every byte of it is
     * written. One that cannot be written whole (the folder full, say) leaves the file there as it was,
     * the other taken away, said in the log and noted (notSaved): false. Before, a folder full made a
     * page empty, and the write was taken for done (the review of #182).
     */
    private function writeAtomically(string $file, string $content): bool
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return $this->notSaved($file, 'cannot make its folder');
        }
        $tmp = $dir . '/.' . basename($file) . '.' . bin2hex(random_bytes(4));
        $written = @file_put_contents($tmp, $content);
        if ($written !== strlen($content) || !@rename($tmp, $file)) {
            @unlink($tmp);
            return $this->notSaved($file, $written === false ? 'cannot write' : 'written in part only');
        }
        return true;
    }

    // A file not written (writeAtomically): said in the log, and its path in the site's folder noted.
    private function notSaved(string $file, string $why): bool
    {
        error_log('wge: ' . $why . ': ' . $file . ' (the file there, if any, is left as it was)');
        $this->notSaved[] = str_starts_with($file, $this->siteDir . '/') ? substr($file, strlen($this->siteDir) + 1) : basename($file);
        return false;
    }

    // Every reply carries "wge", so the editor can tell this API's answers from pages a
    // server's WAF or error handler returns in their place (requirements §3.3).
    private static function reply(int $status, array $body): array
    {
        return [$status, ['wge' => 1] + $body];
    }
}

/**
 * The limits of time and memory this server's PHP was found to have (php-limits.json in the data
 * folder: tools/installer.php's wge_measure_limits; docs/design/installer.md §16.1), read in one place:
 * {"v":1, "at", "php", "sapi", "time":{"limit":seconds (0: none), "extend":bool}, "memory":{"limit":
 * bytes (-1: none), "raise":bool|null}}. A record this version cannot read (no file, a link, not JSON,
 * "v" not 1, a limit not a whole number of 1 to 86400 seconds) is none. So is one of another PHP than
 * the one running (its "sapi": the web's PHP measured, read by the command line's cron, whose
 * max_execution_time is usually none). Measured again after setting up (measureAgain: the admins'
 * screen, POST /api/limits/measure, for the web's PHP; the entry's --measure-limits for the command
 * line's), each PHP in a file of its own (fileFor), so that neither takes the other's place. The
 * steps' memory is not gone by: the PHP running reads its own memory_limit (Rewrites); memory.raise
 * is, for the import (raiseMemory, memoryLow).
 */
final class Limits
{
    /** The same name as Rewrites::LIMITS_FILE and the installer's WGE_LIMITS_FILE: the web's PHP. */
    public const FILE = Rewrites::LIMITS_FILE;
    /** The command line's PHP (cron's, the entry's tasks), measured by --measure-limits. */
    public const CLI_FILE = 'php-limits-cli.json';
    /** What the import asks memory_limit to be where the record says it could be had (the measure tries it). */
    public const MEMORY_RAISE = 256 * 1024 * 1024;
    /** Below so many bytes, a memory_limit that could not be raised is said before the import. */
    public const MEMORY_LOW = 128 * 1024 * 1024;
    /**
     * Below so many seconds, a time limit set_time_limit(0) could not lift is said before the long ways
     * that cannot be split (a WordPress import, a backup taken out): a large one may be cut off there.
     */
    public const SHORT = 300;

    /** @var array{0: ?int, 1: ?bool}|null the seconds and whether they could be extended, once read */
    private ?array $time = null;
    /** @var array<string, mixed>|false|null the record as read (false: none), once read */
    private array|false|null $record = null;

    public function __construct(
        /** The record (fileFor() in the data folder); null: none. */
        private readonly ?string $file,
        /** The PHP running (PHP_SAPI; the tests give another). */
        private readonly string $sapi = PHP_SAPI,
        /** @var (\Closure(): string)|null the running PHP's memory_limit for memoryLow (the tests give one); null: ini_get */
        private readonly ?\Closure $memory = null,
    ) {
    }

    /** The record's file of a PHP: the command line's of its own, the web's the installer's. */
    public static function fileFor(string $sapi): string
    {
        return $sapi === 'cli' ? self::CLI_FILE : self::FILE;
    }

    /** The record of the PHP running (or the one named), in the data folder. */
    public static function in(string $data, string $sapi = PHP_SAPI): self
    {
        return new self($data . '/' . self::fileFor($sapi), $sapi);
    }

    /**
     * The limits of the PHP running, measured as tools/diagnose.php's wge_measure_limits measures them
     * (the installer's record; test-operations.php compares the two):
     * time: limit = max_execution_time before (seconds, 0: none), extend = whether set_time_limit(60)
     * made it 60, after = max_execution_time then; memory: limit = memory_limit (bytes, -1: none),
     * raise = whether it could be made 256M (null: not tried, being 256M or more, or none).
     * memory_limit is put back as it was, and, unlike diagnose's, the time limit too (where it moved).
     *
     * @return array{time: array{limit: int, extend: bool, after: int}, memory: array{limit: int, raise: ?bool}}
     */
    public static function measure(): array
    {
        $mb = 1024 * 1024;
        $memory = (string) ini_get('memory_limit');
        $memoryBytes = self::bytes($memory);
        $raise = null;
        if ($memoryBytes >= 0 && $memoryBytes < 256 * $mb) {
            $raise = false;
            if (function_exists('ini_set')) {
                $result = @ini_set('memory_limit', '256M');
                $raise = $result !== false && self::bytes((string) ini_get('memory_limit')) >= 256 * $mb;
                @ini_set('memory_limit', $memory);
            }
        }
        $limit = (int) ini_get('max_execution_time');
        $extend = false;
        if (function_exists('set_time_limit')) {
            $result = @set_time_limit(60);
            $extend = $result !== false && (int) ini_get('max_execution_time') === 60;
        }
        $after = (int) ini_get('max_execution_time');
        if ($extend) {
            @set_time_limit($limit);
        }
        return [
            'time' => ['limit' => $limit, 'extend' => $extend, 'after' => $after],
            'memory' => ['limit' => $memoryBytes, 'raise' => $raise],
        ];
    }

    /**
     * Measures the PHP running again and writes its record whole (beside it, then renamed over it; its
     * owner's alone), as the installer writes it; read again at once. The record as read, or null where
     * it could not be written (no file given, its folder not there, the folder full): the one before
     * stays.
     *
     * @return array<string, mixed>|null
     */
    public function measureAgain(int $at): ?array
    {
        if ($this->file === null || !is_dir(dirname($this->file))) {
            return null;
        }
        $measured = self::measure();
        $text = json_encode([
            'v' => 1,
            'at' => $at,
            'php' => PHP_VERSION,
            'sapi' => $this->sapi,
            'time' => ['limit' => $measured['time']['limit'], 'extend' => $measured['time']['extend']],
            'memory' => ['limit' => $measured['memory']['limit'], 'raise' => $measured['memory']['raise']],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        // Beside it, its owner's alone from the start (umask 0077, as ImportSteps::write; the review of
        // #319), then put in its place whole.
        $aside = $this->file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $umask = umask(0077);
        try {
            $put = @file_put_contents($aside, $text);
        } finally {
            umask($umask);
        }
        if ($put !== strlen($text) || !@chmod($aside, 0600) || !@rename($aside, $this->file)) {
            @unlink($aside);
            error_log('wge: the limits measured could not be written: ' . $this->file);
            return null;
        }
        $this->time = null;
        $this->record = null;
        return $this->record();
    }

    /**
     * The record of this PHP as read, for the screen: {sapi, php, at, time: {limit, extend}, memory:
     * {limit, raise}, short: cutShort()}; null: none to go by (none, unreadable, another PHP's).
     *
     * @return array<string, mixed>|null
     */
    public function record(): ?array
    {
        if ($this->record === null) {
            $this->record = false;
            $read = $this->read();
            $limit = $read['time']['limit'] ?? null;
            if ($read !== null && is_int($limit) && $limit >= 0 && $limit <= 86400) {
                $memory = is_array($read['memory'] ?? null) ? $read['memory'] : [];
                $this->record = [
                    'sapi' => $this->sapi,
                    'php' => is_string($read['php'] ?? null) ? mb_substr($read['php'], 0, 40) : '',
                    'at' => is_int($read['at'] ?? null) ? $read['at'] : 0,
                    'time' => ['limit' => $limit, 'extend' => is_bool($read['time']['extend'] ?? null) ? $read['time']['extend'] : null],
                    'memory' => ['limit' => is_int($memory['limit'] ?? null) && $memory['limit'] >= -1 ? $memory['limit'] : null, 'raise' => is_bool($memory['raise'] ?? null) ? $memory['raise'] : null],
                    'short' => $this->cutShort(),
                ];
            }
        }
        return $this->record === false ? null : $this->record;
    }

    /**
     * Before the import (installer.md §16.1, 2026-12-13): where the record says memory_limit could be
     * made 256M and it is less now, it is asked for. Whether it was raised.
     */
    public function raiseMemory(): bool
    {
        $now = self::bytes((string) ini_get('memory_limit'));
        if (($this->read()['memory']['raise'] ?? null) !== true || $now < 0 || $now >= self::MEMORY_RAISE || !function_exists('ini_set')) {
            return false;
        }
        return @ini_set('memory_limit', '256M') !== false && self::bytes((string) ini_get('memory_limit')) >= self::MEMORY_RAISE;
    }

    /**
     * The running PHP's memory_limit in bytes where the record says it could not be raised and it is
     * below MEMORY_LOW: a large import may stop there. Null: not known to be small.
     */
    public function memoryLow(): ?int
    {
        if (($this->read()['memory']['raise'] ?? null) !== false) {
            return null;
        }
        $now = self::bytes((string) ($this->memory === null ? ini_get('memory_limit') : ($this->memory)()));
        return $now > 0 && $now < self::MEMORY_LOW ? $now : null;
    }

    /** As diagnose's wge_bytes: "128M" in bytes, "-1" none, "" 0. */
    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        if ($value === '-1') {
            return -1;
        }
        $number = (float) $value;
        $number *= match (strtolower(substr($value, -1))) { 'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1 };
        return (int) $number;
    }

    /**
     * The record's file decoded, where it is version 1 of this PHP; null: none.
     *
     * @return array<string, mixed>|null
     */
    private function read(): ?array
    {
        $text = $this->file === null || is_link($this->file) ? false : @file_get_contents($this->file, false, null, 0, 4096);
        $record = is_string($text) ? json_decode($text, true) : null;
        return is_array($record) && ($record['v'] ?? null) === 1 && ($record['sapi'] ?? null) === $this->sapi && is_array($record['time'] ?? null) ? $record : null;
    }

    /** The record's max_execution_time, when it is of this PHP; null: none to go by. */
    public function seconds(): ?int
    {
        return $this->time()[0];
    }

    /**
     * The seconds the long ways are cut off at: the record's, where set_time_limit could not extend
     * them and they are below SHORT; null: not known to be short.
     */
    public function cutShort(): ?int
    {
        [$seconds, $extend] = $this->time();
        return $seconds !== null && $extend === false && $seconds < self::SHORT ? $seconds : null;
    }

    /** @return array{0: ?int, 1: ?bool} */
    private function time(): array
    {
        if ($this->time === null) {
            $this->time = [null, null];
            $time = $this->read()['time'] ?? null;
            $limit = $time['limit'] ?? null;
            if (is_int($limit) && $limit >= 1 && $limit <= 86400) {
                $this->time = [$limit, is_bool($time['extend'] ?? null) ? $time['extend'] : null];
            }
        }
        return $this->time;
    }
}


/**
 * The published pages written again a step at a time (site.md §3.2, classic-theme-import.md §8.3 の
 * 6), what is left kept in the data folder (rewrite.json):
 * - after a new version of WebGenEngine: every page, once the version is out of its trial (the update
 *   a success). The version that last wrote them all is noted ("writtenBy"): one other than the
 *   version running starts it again, whatever way the new version came (the updater, or files put by
 *   hand). A site that never noted one is written again once;
 * - after a post changed where pages list the posts (RecentPosts, TermList): the pages a request did
 *   not write in its time (Api::rewriteBlogLists), left to cron or to the editors' requests;
 * - after a file of the site could not be written when the theme, the types or the settings changed
 *   (the folder full: Api::rewriteLater, "unsaved"): every page, once it can be.
 * Cron writes what is left in steps that fit a run (CRON_SECONDS, less where the installer found the
 * server's time limit short: LIMITS_FILE; and below MEMORY_SHARE of PHP's memory), noting what is done every batch: a step stopped halfway (cut short, an error) is taken up
 * again by the next where it stood, what it wrote after its last note written once more. Each page is
 * written whole or not at all (Api writes a file beside it and renames it over it), so the site is
 * never broken meanwhile: a page is the old file or the new. A page whose source cannot be read any
 * more stays as it was, and is said ("failed"). A file that cannot be written whole (the folder full,
 * say) is left as it was too, and its unit set apart ("stuck", the queue "stalled"): the others are
 * written on, each step first tries the stuck ones again, and two failing in a row stop it (the folder
 * full). "@prepare" (what the pages load) is never set apart: not written, it stays first and the step
 * stops, so that no page is written before it. The rewrite is not finished (nor the version noted)
 * until every unit is written. Where cron does not run, the editors' requests (GET /api/ping) write a
 * few at a time (requestStep). One step at a time (a lock beside the file): another finds it taken and
 * leaves it. In this file, as Api is what it writes with.
 */
final class Rewrites
{
    public const FILE = 'rewrite.json';
    /**
     * In the data folder: the limits of time and memory the installer found this server's PHP to have
     * (tools/installer.php's WGE_LIMITS_FILE, the same name; docs/design/installer.md §16). Read by
     * Limits, here for the time of a step alone: {"v":1, "sapi", "time":{"limit":seconds, ...}, ...}.
     */
    public const LIMITS_FILE = 'php-limits.json';
    /** A cron run's time for writing, at most: a step stops after the page it is on (a page takes milliseconds). */
    public const CRON_SECONDS = 20.0;
    /** A request's (an editor publishing a post, or opening a screen where cron does not run) before the rest is left. */
    public const REQUEST_SECONDS = 3.0;
    /** The pages said not written again kept, at most, each cut to so many bytes (the review of #182). */
    public const FAILED_KEPT = 50;
    public const FAILED_BYTES = 200;
    /** The share of PHP's memory_limit a step stops at. */
    private const MEMORY_SHARE = 0.6;
    /** A unit as Api::rebuildUnits makes it. */
    private const UNIT = '/^(?:@[a-z]+|(?:page|post|site):[a-z0-9][a-z0-9-]{0,99})$/D';

    /** @var \Closure(): int */
    private \Closure $now;
    /** The installer's record of the limits (null: none to go by). */
    private readonly ?Limits $limits;

    public function __construct(
        private readonly string $file,
        ?\Closure $now = null,
        /** A request's time for writing before the rest is left to cron (0 in the tests: all to cron). */
        private readonly float $requestSeconds = self::REQUEST_SECONDS,
        /** The units written between two notes of what is left. */
        private readonly int $batch = 25,
        /** The units a request writes at most (requestStep, Api::rewriteBlogLists); null: as its time allows (the tests give a few). */
        private readonly ?int $requestUnits = null,
        /** The version running (Updates::VERSION; the tests give another); null: requests write nothing and progress() says nothing of a version. */
        private readonly ?string $version = null,
        /** @var (\Closure(): bool)|null whether the version running is on trial (Updates::onTrial); null: never */
        private readonly ?\Closure $onTrial = null,
        /** @var (\Closure(array): void)|null told when every page was written again for an update (the report of step()): the forms' pages, the update's history */
        private readonly ?\Closure $finished = null,
        /** The limits file (LIMITS_FILE in the data folder), or it read (Limits); null: the fixed seconds alone. */
        string|Limits|null $limits = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->limits = is_string($limits) ? new Limits($limits) : $limits;
    }

    /** A request's time for writing: REQUEST_SECONDS (or the one given), less where the server's limit is short. */
    public function requestSeconds(): float
    {
        return $this->underLimit($this->requestSeconds);
    }

    /** A cron run's time for writing: CRON_SECONDS, less where the server's limit is short. */
    public function cronSeconds(): float
    {
        return $this->underLimit(self::CRON_SECONDS);
    }

    // At most two thirds of the max_execution_time the installer found (the rest for what the request
    // or the run does besides, and for the page it is on when the time is up). Without a record, or
    // one this version cannot read, the seconds as they are (docs/design/site.md §3.2).
    // A record of another PHP (the web's, read by the command line's cron) is none (Limits::seconds).
    private function underLimit(float $seconds): float
    {
        $limit = $this->limits?->seconds();
        return $limit === null ? $seconds : min($seconds, $limit * 2 / 3);
    }

    /** The units a request writes at most (null: as its time allows). */
    public function requestUnits(): ?int
    {
        return $this->requestUnits;
    }

    /** Whether the editors' requests write what is left where cron does not run (requestStep): with the version running given. */
    public function onRequests(): bool
    {
        return $this->version !== null;
    }

    /** Whether a unit could not be written whole (the folder full, say) and waits to be tried again: set apart, or "@prepare". */
    public function stalled(): bool
    {
        return ($this->read()['queue']['stalled'] ?? null) !== null;
    }

    /**
     * What the screens say (the update's, the security status's): null when the published pages were
     * all written again by the version running (or it is on trial: they are after it; or no version
     * ever noted it wrote them: a site from before, whose first run says how many); else how many units
     * are left, those set apart among them (null: not counted yet, the rewrite not started), and
     * whether one could not be written whole.
     *
     * @return array{left: ?int, stalled: bool}|null
     */
    public function progress(): ?array
    {
        if ($this->onTrial !== null && ($this->onTrial)()) {
            return null;
        }
        $s = $this->read();
        if ($s['queue'] !== null) {
            return ['left' => count($s['queue']['left']) + count($s['queue']['stuck']), 'stalled' => $s['queue']['stalled'] !== null];
        }
        return $this->version !== null && $s['writtenBy'] !== null && $s['writtenBy'] !== $this->version ? ['left' => null, 'stalled' => false] : null;
    }

    /** The version that last wrote every published page, or null (none noted). */
    public function writtenBy(): ?string
    {
        return $this->read()['writtenBy'];
    }

    /**
     * What is left: why ("update", "blog-lists", "unsaved"), the version it is for (an update's), since when, the
     * units left, how many were written, the pages among them, those that could not be written, the
     * units set apart (a file of theirs not written whole), and since when a unit could not be written
     * whole (null: none waits).
     *
     * @return array{why: string, version: ?string, since: int, left: list<string>, written: int, pages: int, failed: list<string>, stuck: list<string>, stalled: ?int}|null
     */
    public function pending(): ?array
    {
        return $this->read()['queue'];
    }

    /** Every page written by $version now (the command line's --rebuild): nothing left, the version noted. */
    public function markWritten(string $version): void
    {
        $this->change(static fn (array $s): array => ['writtenBy' => $version, 'queue' => null] + $s);
    }

    /** Every page to be written again for $version ($units, Api::rebuildUnits): whatever was left is among them. */
    public function startAll(string $version, array $units): void
    {
        $this->change(fn (array $s): array => ['queue' => ['why' => 'update', 'version' => $version, 'since' => ($this->now)(), 'left' => array_values(array_unique($units)), 'written' => 0, 'pages' => 0, 'failed' => [], 'stuck' => [], 'stalled' => null]] + $s);
    }

    /** $units to be written after those left, for $why (what a request did not write); one set apart is tried again first anyway. */
    public function add(string $why, array $units): void
    {
        $this->change(function (array $s) use ($why, $units): array {
            $q = $s['queue'] ?? ['why' => $why, 'version' => null, 'since' => ($this->now)(), 'left' => [], 'written' => 0, 'pages' => 0, 'failed' => [], 'stuck' => [], 'stalled' => null];
            $q['left'] = array_values(array_unique([...$q['left'], ...array_diff($units, $q['stuck'])]));
            return ['queue' => $q] + $s;
        });
    }

    /**
     * Writes what is left with $write (Api::rebuildUnit: what it could not make, "failed", and the files
     * it could not write whole, "unsaved"), for $seconds at most and $limit units at most, noting what is
     * done after each batch: first the units set apart (the oldest first, until one fails again: it goes
     * last among them), then those left, in order. A unit with a file not written is set apart, and the
     * others are written on; two in a row stop the step (the folder full: a run fails twice at most).
     * "@prepare" not written stays first and stops the step (the pages load what it writes). Each unit is
     * tried once in a step. Null when nothing is left or another step is writing; else what was done:
     * why, the version, the units written now, those left (those set apart among them), the pages written
     * in all, those that could not be, the files not written now, whether a unit waits for its files to
     * be written, and whether it is finished (an update's version then noted as the one that wrote the
     * pages, and $finished told).
     *
     * @param \Closure(string): array{failed?: list<string>, unsaved?: list<string>, skipped?: bool} $write
     * @return array{why: string, version: ?string, written: int, left: int, stuck: int, pages: int, failed: list<string>, unsaved: list<string>, stalled: bool, finished: bool}|null
     */
    public function step(\Closure $write, float $seconds, ?int $limit = null): ?array
    {
        if ($this->read()['queue'] === null) {
            return null;
        }
        // One step at a time: cron and the editors' requests may come together. The pages would stay
        // whole either way; the counts would not.
        $lock = @fopen($this->file . '.step', 'c');
        if ($lock === false) {
            throw new \RuntimeException('cannot lock ' . $this->file . '.step');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }
        try {
            $report = $this->steps($write, $seconds, $limit);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        if ($report !== null && $report['finished'] && $report['why'] === 'update' && $report['version'] !== null && $this->finished !== null) {
            ($this->finished)($report);
        }
        return $report;
    }

    /** @return array<string, mixed>|null step()'s, under its lock */
    private function steps(\Closure $write, float $seconds, ?int $limit): ?array
    {
        $until = microtime(true) + $seconds;
        $memory = self::memoryLimit();
        // The units tried in this step (each once), and those written.
        $tried = [];
        $count = 0;
        $report = null;
        $unsaved = [];
        // Units in a row not written whole (two: the folder taken for full), and whether one set apart
        // failed again in this step (the others set apart wait for the next: it fails once a step).
        $inRow = 0;
        $skipStuck = false;
        while (true) {
            $q = $this->read()['queue'];
            if ($q === null) {
                return $report;
            }
            $next = array_values(array_filter([...($skipStuck ? [] : $q['stuck']), ...$q['left']], static fn (string $u): bool => !isset($tried[$u])));
            $take = array_slice($next, 0, $limit === null ? $this->batch : min($this->batch, $limit - count($tried)));
            if ($take === []) {
                // Nothing to try now; a queue with nothing in it at all (none of its units readable) ends.
                if ($q['left'] === [] && $q['stuck'] === []) {
                    $report = $this->noteDone([], [], false, 0, 0, [], $count) ?? $report;
                    if ($report !== null) {
                        $report['unsaved'] = self::names($unsaved);
                    }
                }
                return $report;
            }
            $done = [];
            $stuck = [];
            $hold = false;
            $wrote = 0;
            $pages = 0;
            $failed = [];
            $stop = false;
            foreach ($take as $unit) {
                if (microtime(true) >= $until || ($memory !== null && memory_get_usage() > $memory * self::MEMORY_SHARE)) {
                    $stop = true;
                    break;
                }
                $r = $write($unit);
                $tried[$unit] = true;
                if (($r['unsaved'] ?? []) !== []) {
                    // Not written whole: left as it was, and tried again by the next step.
                    $unsaved = [...$unsaved, ...$r['unsaved']];
                    if ($unit === '@prepare') {
                        // What the pages load (the plugins' scripts and pictures, Google's files): no page
                        // is written before it. It stays first, and the step stops.
                        $hold = true;
                        $stop = true;
                        break;
                    }
                    $stuck[] = $unit;
                    if (++$inRow >= 2) {
                        $stop = true;
                        break;
                    }
                    if (in_array($unit, $q['stuck'], true)) {
                        $skipStuck = true;
                        break;
                    }
                    continue;
                }
                $inRow = 0;
                $done[] = $unit;
                // One this site does not make (Api::rebuildUnit passed over it) is taken off, not counted.
                if ($r['skipped'] ?? false) {
                    continue;
                }
                $failed = [...$failed, ...($r['failed'] ?? [])];
                $pages += !str_starts_with($unit, '@') && ($r['failed'] ?? []) === [] ? 1 : 0;
                $wrote++;
                $count++;
            }
            $report = $this->noteDone($done, $stuck, $hold, $wrote, $pages, $failed, $count) ?? $report;
            if ($report !== null) {
                $report['unsaved'] = self::names($unsaved);
            }
            if ($report === null || $report['finished'] || $stop || ($limit !== null && count($tried) >= $limit)) {
                return $report;
            }
        }
    }

    /**
     * One cron run's step: for $version (the one running), once it is not on trial and the pages were
     * not written by it, every page is to be written again ($api->rebuildUnits()); a full rewrite left for
     * another version (one gone back from) is started again as its own. Then what is left is written for
     * CRON_SECONDS at most. On trial, a full rewrite is neither started nor written on (only after the
     * update is a success: a version that goes back leaves no page written by it). [] when nothing was
     * to be written (or another step is writing).
     *
     * @return array<string, mixed>
     */
    public function cronStep(Api $api, string $version, bool $trial): array
    {
        if (!$this->begin($api, $version, $trial)) {
            return [];
        }
        $report = $this->step(static fn (string $unit): array => $api->rebuildUnit($unit), $this->cronSeconds());
        return $report === null ? [] : ['rewrite' => $report];
    }

    /**
     * Whether requestStep() may have pages to write (or the version to note): read from the file alone,
     * nothing written, nothing started. What a ping asks before it leaves the writing for after its
     * answer (Api::catchUp, operations.md §1.2.1); may say yes where the step then finds nothing.
     */
    public function requestDue(): bool
    {
        if ($this->version === null) {
            return false;
        }
        $s = $this->read();
        $q = $s['queue'];
        $update = $q !== null && $q['why'] === 'update';
        $trial = $this->onTrial !== null && ($this->onTrial)();
        // begin(): a full rewrite to start (or the version to note) where the version running did not write the pages.
        if (!$trial && !($update && $q['version'] === $this->version) && ($s['writtenBy'] !== $this->version || $update)) {
            return true;
        }
        // step(): a queue, but an update's on trial. One with nothing left in it too: the step ends it (an
        // update's version then noted as the one that wrote the pages; the review of #385/#386, low 1).
        return $q !== null && !($trial && $update);
    }

    /**
     * An editor's request where cron does not run (Api, GET /api/ping, as it publishes the pages due):
     * as a cron run would, for the version running, for the request's time (and requestUnits) at most.
     * Null when nothing was written, or without a version (the tests' and the front's).
     *
     * @return array<string, mixed>|null
     */
    public function requestStep(Api $api): ?array
    {
        if ($this->version === null || !$this->begin($api, $this->version, $this->onTrial !== null && ($this->onTrial)())) {
            return null;
        }
        return $this->step(static fn (string $unit): array => $api->rebuildUnit($unit), $this->requestSeconds(), $this->requestUnits);
    }

    // Whether a step may write now, the full rewrite started first when the version running did not write
    // the pages (cronStep says how). On trial, a full rewrite is not written on: what a request left is.
    // A site with nothing published (one just set up: no page that a version before wrote) has nothing
    // to write again: the version is only noted. Before, the rewrite of a site set up a moment before
    // (its kind not chosen yet: pages without a site) wrote style.css in its folder, which the site's
    // first publish then refused as a file WGE did not write (the review of #182, test-apache.sh's D).
    private function begin(Api $api, string $version, bool $trial): bool
    {
        $s = $this->read();
        $q = $s['queue'];
        $update = $q !== null && $q['why'] === 'update';
        if ($trial) {
            return !$update;
        }
        if (!($update && $q['version'] === $version) && ($s['writtenBy'] !== $version || $update)) {
            if (!$api->hasPublished()) {
                $this->markWritten($version);
                return true;
            }
            $this->startAll($version, $api->rebuildUnits());
        }
        return true;
    }

    // What a step wrote, noted: taken from what is left now and from those set apart (read again: a request
    // may have added some meanwhile), those written ($wrote of $done: not those passed over) and the pages
    // counted, those that could not be written kept; the units with a file not written ($stuck) set apart,
    // last among them. "stalled" is the time a unit last could not be written whole ($stuck, or "@prepare"
    // held: $hold), until none waits. Finished (none left, none set apart), an update's version is noted as
    // the one that wrote the pages.
    private function noteDone(array $done, array $stuck, bool $hold, int $wrote, int $pages, array $failed, int $count): ?array
    {
        $report = null;
        $this->change(function (array $s) use ($done, $stuck, $hold, $wrote, $pages, $failed, $count, &$report): array {
            $q = $s['queue'];
            if ($q === null) {
                return $s;
            }
            $q['left'] = array_values(array_diff($q['left'], $done, $stuck));
            $q['stuck'] = array_values(array_unique([...array_diff($q['stuck'], $done, $stuck), ...$stuck]));
            if ($stuck !== [] || $hold) {
                $q['stalled'] = ($this->now)();
            } elseif ($q['stuck'] === [] && $done !== []) {
                $q['stalled'] = null;
            }
            $q['written'] += $wrote;
            $q['pages'] += $pages;
            $q['failed'] = self::names([...$q['failed'], ...$failed]);
            $finished = $q['left'] === [] && $q['stuck'] === [];
            $report = ['why' => $q['why'], 'version' => $q['version'], 'written' => $count, 'left' => count($q['left']) + count($q['stuck']), 'stuck' => count($q['stuck']), 'pages' => $q['pages'], 'failed' => $q['failed'], 'stalled' => $q['stalled'] !== null, 'finished' => $finished];
            if (!$finished) {
                return ['queue' => $q] + $s;
            }
            return ['queue' => null] + ($q['why'] === 'update' && $q['version'] !== null ? ['writtenBy' => $q['version']] : []) + $s;
        });
        return $report;
    }

    /**
     * Page ids and paths as said (failed, unsaved): strings only, each once, FAILED_KEPT at most, each
     * cut to FAILED_BYTES (whole characters: a page's file is UTF-8) without control characters.
     *
     * @return list<string>
     */
    public static function names(array $names): array
    {
        $out = [];
        foreach ($names as $n) {
            if (!is_string($n) || !mb_check_encoding($n, 'UTF-8')) {
                continue;
            }
            $n = mb_strcut((string) preg_replace('/[\x00-\x1f\x7f]/', '', $n), 0, self::FAILED_BYTES, 'UTF-8');
            if ($n !== '' && !in_array($n, $out, true)) {
                $out[] = $n;
            }
            if (count($out) >= self::FAILED_KEPT) {
                break;
            }
        }
        return $out;
    }

    /** @return array{writtenBy: ?string, queue: ?array} the file as it is; nothing noted when it cannot be read */
    private function read(): array
    {
        $text = is_file($this->file) && !is_link($this->file) ? @file_get_contents($this->file) : false;
        $s = is_string($text) ? json_decode($text, true) : null;
        $s = is_array($s) ? $s : [];
        // Only what this writes: a version's name, units as Api::rebuildUnits makes them (one put there
        // by hand is not taken for a page to write).
        $version = static fn (mixed $v): ?string => is_string($v) && preg_match('/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}$/D', $v) === 1 ? $v : null;
        $units = static fn (mixed $list): array => is_array($list) ? array_values(array_unique(array_filter($list, static fn (mixed $u): bool => is_string($u) && preg_match(self::UNIT, $u) === 1))) : [];
        $q = is_array($s['queue'] ?? null) && in_array($s['queue']['why'] ?? null, ['update', 'blog-lists', 'unsaved'], true) ? $s['queue'] : null;
        return [
            'writtenBy' => $version($s['writtenBy'] ?? null),
            'queue' => $q === null ? null : [
                'why' => $q['why'],
                'version' => $version($q['version'] ?? null),
                'since' => is_int($q['since'] ?? null) ? $q['since'] : 0,
                'left' => $units($q['left'] ?? null),
                'written' => is_int($q['written'] ?? null) ? $q['written'] : 0,
                'pages' => is_int($q['pages'] ?? null) ? $q['pages'] : 0,
                'failed' => is_array($q['failed'] ?? null) ? self::names($q['failed']) : [],
                'stuck' => $units($q['stuck'] ?? null),
                'stalled' => is_int($q['stalled'] ?? null) ? $q['stalled'] : null,
            ],
        ];
    }

    // The file changed by $change, one change at a time (a lock beside it): read, changed, written
    // whole (another file renamed over it).
    private function change(\Closure $change): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('cannot lock ' . $this->file);
        }
        try {
            $s = $change($this->read());
            $tmp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, json_encode(['v' => 1] + $s, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false || !@rename($tmp, $this->file)) {
                @unlink($tmp);
                throw new \RuntimeException('cannot write ' . $this->file);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // PHP's memory_limit in bytes, or null when there is none.
    private static function memoryLimit(): ?int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return null;
        }
        $n = (int) $limit;
        return match (strtolower(substr($limit, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
