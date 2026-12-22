<?php
// The site on its own (standalone.md) as its admins set it up from the screen (2026-12-09,
// docs/design/site-settings.md): what kind of site it is, its names, languages, icon and share
// picture (site.json in the data folder, of an edition's form: editions.md §4), its theme and its
// data types (theme.json and types.json, as SiteFiles changes them for an edition too). What the
// operator wrote (settings.php, or the environment) comes first and is never changed here: a value
// there is the value, and the screen shows it read only. Opening the site from all of these is here
// too, for the entry (standalone-entry.php) and the tests alike.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;
use WebGenEngine\Source\RenderError;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

final class SiteAdmin
{
    /**
     * The settings the screen may set, by their key in site.json (Editions::SETTINGS, whose values
     * are the environment's names): the name in settings.php. A key added to both (and to the
     * screen's list, settings-core.mjs) is read, checked and written as these are.
     */
    public const KEYS = [
        'name' => 'siteName',
        'nameEn' => 'siteNameEn',
        'nameJa' => 'siteNameJa',
        'langs' => 'siteLangs',
        'icon' => 'siteIcon',
        'image' => 'siteImage',
        'pageType' => 'sitePageType',
        'blogTitle' => 'blogTitle',
        // Search Console's token and Google Analytics' measurement ID (docs/design/analytics.md).
        'verification' => 'siteVerification',
        'analytics' => 'siteAnalytics',
        // Google Tag Manager's container ID (docs/design/tag-manager.md).
        'tagManager' => 'siteTagManager',
        // The site's time zone (site-settings.md §12): a site on its own's only, not an edition's
        // (Editions::SETTINGS has none; the front's is the server's, WGE_TIME_ZONE). Its environment's
        // name is ENV's.
        'timeZone' => 'timeZone',
    ];
    /** The environment's names of the keys of KEYS that are not an edition's (Editions::SETTINGS). */
    public const ENV = ['timeZone' => 'WGE_TIME_ZONE'];
    /** Why Google Analytics cannot be turned on where the site shares the editor's origin (analytics.md). */
    public const ANALYTICS_REFUSED = 'アクセス解析は、ここでは有効にできません。編集画面と公開サイトが同じアドレス（オリジン）にあるため、Google のスクリプトが管理画面と同じ権限で動いてしまいます。公開サイトを別のサブドメインに分けるか、サーバー管理者に相談してください';
    /**
     * Why Google Tag Manager cannot be turned on there (tag-manager.md §5): more so than Google
     * Analytics, as whoever may publish the container runs any script they write on the pages.
     */
    public const TAG_MANAGER_REFUSED = 'Google タグ マネージャーは、ここでは有効にできません。編集画面と公開サイトが同じアドレス（オリジン）にあるため、タグ マネージャーで公開したスクリプトが管理画面と同じ権限で動いてしまいます。公開サイトを別のサブドメインに分けるか、サーバー管理者に相談してください';
    /** Where the screen's settings are kept, in the data folder (as an edition's, editions.md §3). */
    public const FILE = 'site.json';
    /** The kinds of site, by whether it has a name and a blog (site.md, blog.md §1, site.md §9). */
    public const KINDS = ['none', 'site', 'blog', 'site-blog'];

    public function __construct(
        /** The data folder: site.json, theme.json, types.json, plugins/ */
        private readonly string $dataDir,
        /** @var \Closure(string): string the operator's value of a key of KEYS ("" for none) */
        private readonly \Closure $operator,
        /**
         * Opens the site as its files are now (open() below): a string says why it cannot be.
         *
         * @var \Closure(): (array{api: Api, forms: ?Forms}|string)
         */
        private readonly \Closure $open,
        private readonly PDO $db,
        /** packages/source */
        private readonly string $source,
        /** For the tests only: a point (lock, write, rebuild) to wait at or fail at. Null: nothing. */
        private readonly ?\Closure $testHook = null,
        /**
         * Whether the site's own scripts may run on its pages (the entry's $viewerScripts: the site is
         * on an origin apart from the editor's, or the operator said so, standalone.md §8.3): only then
         * is Google Analytics (or Google Tag Manager, tag-manager.md) turned on here (analytics.md); a
         * value kept from before is held, not written.
         */
        private readonly bool $scriptsAllowed = false,
    ) {
    }

    // ------------------------------------------------------------ reading the settings

    /**
     * The screen's settings in $file: its keys of KEYS, each a string (trimmed; others are let be,
     * so that a later version's keys do not stop this one). [] without the file; a string says what is
     * wrong with it.
     *
     * @return array<string, string>|string
     */
    public static function readScreen(string $file): array|string
    {
        if (!is_file($file)) {
            return [];
        }
        try {
            $value = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::FILE . ' is not JSON';
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return self::FILE . ' is not a JSON object';
        }
        $out = [];
        foreach (self::KEYS as $key => $_) {
            if (!array_key_exists($key, $value)) {
                continue;
            }
            if (!is_string($value[$key])) {
                return self::FILE . ": {$key} must be a string";
            }
            if (trim($value[$key]) !== '') {
                $out[$key] = trim($value[$key]);
            }
        }
        return $out;
    }

    /**
     * The settings the site is served with: the operator's value where there is one, else the
     * screen's. A getter by key of KEYS ("" for none).
     *
     * @param \Closure(string): string $operator
     * @param array<string, string> $screen
     * @return \Closure(string): string
     */
    public static function merged(\Closure $operator, array $screen): \Closure
    {
        return static function (string $key) use ($operator, $screen): string {
            $given = trim($operator($key));
            return $given !== '' ? $given : ($screen[$key] ?? '');
        };
    }

    /** The kind of site the settings make: with a name, a site of pages; with a blog's title, a blog (in the site, or alone). */
    public static function kindOf(\Closure $get): string
    {
        $named = $get('name') !== '';
        $blog = $get('blogTitle') !== '';
        return $named ? ($blog ? 'site-blog' : 'site') : ($blog ? 'blog' : 'none');
    }

    /**
     * How a setting is named in what is wrong with it, as the entry always said (settings.php's name
     * with the environment's): the same words whichever way the value came.
     */
    public static function nameOf(string $key): string
    {
        return match ($key) {
            'blogTitle' => 'the blog\'s title',
            'name' => 'the site\'s name',
            'langs' => 'the site\'s languages (siteLangs / WGE_SITE_LANGS)',
            'nameJa' => 'siteNameJa (WGE_SITE_NAME_EN, WGE_SITE_NAME_JA)',
            'pageType' => 'sitePageType (WGE_SITE_ICON, WGE_SITE_IMAGE, WGE_SITE_PAGE_TYPE)',
            'verification' => 'siteVerification (WGE_SITE_VERIFICATION)',
            'analytics' => 'siteAnalytics (WGE_SITE_ANALYTICS)',
            'tagManager' => 'siteTagManager (WGE_SITE_TAG_MANAGER)',
            'timeZone' => 'the time zone (timeZone / WGE_TIME_ZONE)',
            default => self::KEYS[$key] ?? $key,
        };
    }

    /**
     * The site's time zone (site-settings.md §12): as the settings give it (the operator's, else the
     * screen's), else $else (Asia/Tokyo). One PHP does not know is taken as none: the screen's,
     * written by hand or dropped by a later PHP, never stops the site (the operator's is refused
     * by the entry, as before).
     *
     * @param \Closure(string): string $settings
     */
    public static function timeZoneOf(\Closure $settings, string $else = Schedules::DEFAULT_TIME_ZONE): string
    {
        $zone = trim($settings('timeZone'));
        return $zone !== '' && Schedules::validTimeZone($zone) ? $zone : $else;
    }

    // ------------------------------------------------------------ opening the site

    /**
     * Opens the site from its files and settings, as it is served (standalone-entry.php): its
     * theme (with the fonts chosen on the screen, design.md), its kind and names ($settings, as
     * merged() gives them), its data types and plugins, its contact forms, and the Api over them. A
     * string says why it cannot be served (said as the entry always said it).
     *
     * @param \Closure(string): string $settings
     * @param list<string>|null $origins where the editor is opened (null: from the command line, unknown)
     * @param list<string> $hosts the Host headers to answer
     * @param string $mailFrom the operator's mailFrom (checked by the entry), '' for noreply@ the site's domain (mail.md)
     * @param string $timeZone the site's time zone where $settings give none (timeZoneOf): for the times
     *        e-mail notices say, the blog's feed, and $schedules (made again when the settings' differs)
     * @param bool $onlyBundled the site shares the editor's origin and the operator did not allow
     *        scripts there: only WGE's own plugins' scripts run (plugins.md §9, standalone.md §8.3)
     * @param Smtp|null $smtp the SMTP server the operator named, in place of mail() (mail.md §16)
     * @param Outbox|null $outbox where the contact forms' notices wait for the visitor's answer to be out (mail.md §22); null: sent at once
     * @param Redirects|null $redirects old addresses sent on (redirects.md); null: none, as before
     * @param Rewrites|null $rewrites the published pages written again (site.md §3.3), as the entry makes it
     *        (the version running: the editors' requests write them where cron does not run); null: one
     *        of the data folder's without a version (a post's change leaves what it did not write to cron)
     * @param bool $rawHtml raw HTML of admins: the operator allowed it and the site is apart from the
     *        editor's origin (rendering.md §7.23); false: every Html sanitized, as before
     * @return array{api: Api, forms: ?Forms, formsOff: ?string, notices: ?FormNotices, rules: ?FormRules, plugins: ?Plugins, design: Design, theme: ?array, copySamples: bool, mail: Mail, mailName: string, data: ?Data, unused: array<string, list<string>>}|string
     */
    public static function open(
        string $packages,
        string $data,
        string $siteDir,
        ?string $siteUrl,
        PDO $db,
        SourceFormat $format,
        \Closure $settings,
        ?array $origins,
        ?string $base,
        array $hosts,
        Schedules $schedules,
        Cron $cron,
        Backups $backups,
        string $mailFrom = '',
        string $timeZone = Schedules::DEFAULT_TIME_ZONE,
        bool $onlyBundled = true,
        ?Smtp $smtp = null,
        ?Outbox $outbox = null,
        ?Redirects $redirects = null,
        ?Rewrites $rewrites = null,
        bool $rawHtml = false,
        /**
         * The edition opened, where it is not the one served at the site's root (standalone-editions.md
         * §2.4): its id, name tag and state, said by ping. Its pages take no contact form (written as
         * forms that cannot send, as behind a front) and nothing at the site's root is written for it
         * (no .htaccess, no page for addresses not found). Null: the site as it always was.
         *
         * @var array{id: string, label: string, state: string}|null
         */
        ?array $edition = null,
        /** Its pages say noindex, and no sitemap nor feed is written (editions.md §5): an edition's, or the site at the root shown so (standalone-editions.md §3). */
        bool $noindex = false,
        /**
         * Where the server keeps editions (standalone-editions.md §2.4): the past editions' first folders,
         * which its pages may not use (editions.md §5). None: as before.
         *
         * @var list<string>
         */
        array $reserved = [],
        /** The pages switches put at the root (editions.md §9.2), for the live edition written there; null: none */
        ?MovedPages $moved = null,
        /**
         * A past edition, in a folder of the site (editions.md §9): its addresses from the root stay in
         * it, but those to the blog and to the other past editions; its blog is not written. Null: as before.
         *
         * @var array{depth: int, first: list<string>, urls?: array<string, string>}|null
         */
        ?array $outer = null,
        /**
         * Whether it is written as a past one (its blog not written, no old address sent on): by
         * default where it has $outer. An edition in its own folder of the site has $outer but writes
         * as a live one (editions.md §14.3, standalone-editions.md §0.5).
         */
        ?bool $past = null,
        /**
         * The site's top (siteUrl), where the site is an edition seen at an address of its own
         * (editions.md §14.11, standalone-editions.md §0.6): its contact forms take what is sent from
         * the top's origin too (the same files are at <top>/<folder>/, as before the address was set),
         * and e-mail goes from noreply@ the top's domain, not the edition's; its old addresses' pages are
         * put as a folder's too (Api's siteAway). Null: the site's address alone, as before.
         */
        ?string $siteTop = null,
    ): array|string {
        $theme = null;
        $unused = [];
        if (is_file($data . '/theme.json')) {
            $theme = json_decode((string) file_get_contents($data . '/theme.json'), true);
            if (!is_array($theme)) {
                return 'theme.json is not a JSON object';
            }
            // What this version does not know (a later version's) is left out, and the site served with
            // the rest; the file stays as it is, and the security screen says so (updates.md §11).
            [$theme, $unused['theme.json']] = Renderer::knownTheme(json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR), $theme);
        }
        $unused['site.json'] = self::unusedKeys($data . '/' . self::FILE);
        try {
            $renderer = Renderer::fromFiles($packages . '/source', $theme);
        } catch (RenderError $e) {
            return 'theme.json: ' . $e->getMessage();
        }
        // The fonts admins chose on the screen, over the theme (design.md): each page is written with the
        // theme they make when it is written, so publishing a design writes every page with it at once.
        $design = Design::open($db, $packages . '/source', $theme);
        $renderer = $renderer->withTheme($design->theme(...));
        // The site's style.css has the contact forms' rules while a published page has a form (forms.md §6).
        $renderer = $renderer->withFormStyles(static fn (): bool => Forms::anyPublished($db));
        // And the layouts' rules while it uses layouts or their parts (rendering.md §7.21).
        $renderer = $renderer->withLayoutStyles(static fn (): bool => Api::layoutsUsed($db));
        // And the styles of the plugins that are on, at its end (plugins.md §12): asked when it is
        // written, of the plugins read below (none until then; none where there are none).
        $stylesFrom = null;
        $renderer = $renderer->withPluginStyles(static function () use (&$stylesFrom): array {
            return $stylesFrom instanceof Plugins ? $stylesFrom->styles() : [];
        });
        // The site's name, languages, icon and blog, checked as they always were (site.md, i18n.md,
        // blog.md) and as an edition's are (Editions::checkSettings).
        $checked = Editions::checkSettings($settings, self::nameOf(...));
        if (is_string($checked)) {
            return $checked;
        }
        ['blogTitle' => $blogTitle, 'siteName' => $siteName, 'langs' => $langs, 'names' => $names, 'share' => $share, 'google' => $google] = $checked;
        // The site's time zone as the settings give it now (site-settings.md §12): the pages written
        // again in the request that chose it are written with it (the feed's dates, a post's
        // dateModified), and the times given for publishing at a set time are read in it.
        $timeZone = self::timeZoneOf($settings, $timeZone);
        if ($timeZone !== $schedules->timeZone()) {
            $schedules = new Schedules($db, $timeZone);
        }
        // Google Analytics only where the site's own scripts may run (analytics.md): where the site
        // shares the editor's origin and the operator did not allow them, a value kept is held. Google
        // Tag Manager the same (tag-manager.md).
        $analytics = $onlyBundled ? null : ($google['analytics'] ?? null);
        $tagManager = $onlyBundled ? null : ($google['tagManager'] ?? null);
        // With both, the blog is the site's blog/ (site.md §9).
        $blogUrl = $siteName !== '' && $siteUrl !== null ? rtrim($siteUrl, '/') . '/blog/' : $siteUrl;
        $blog = $blogTitle === '' ? null : new Blog($blogTitle, $format, $renderer, $blogUrl, timeZone: $timeZone, noindex: $noindex);
        $sitePages = $siteName === '' ? null : new Site($siteName, json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR), $langs, $share, $names);
        if ($sitePages !== null && $outer !== null) {
            $sitePages = $sitePages->withOuter($outer['depth'], $outer['first'], $outer['urls'] ?? []);
        }
        $types = null;
        $declared = null;
        if ($sitePages !== null && is_file($data . '/types.json')) {
            try {
                $declared = json_decode((string) file_get_contents($data . '/types.json'), true, 64, JSON_THROW_ON_ERROR);
                $types = Data::fromDeclaration($declared);
            } catch (\JsonException) {
                return 'types.json is not JSON';
            } catch (DataError $e) {
                return 'types.json: ' . $e->getMessage();
            }
        }
        // Telling people by e-mail that a form took a message, once admins turn it on in the list of
        // messages (mail.md): sent from mailFrom, else noreply@ the site's domain; through SMTP when
        // the operator named a server (§16). The people's own notices send with it too (§12). Once the
        // visitor is answered, with the entry's $outbox (§22).
        $mail = new Mail(Mail::fromSetting($mailFrom, $siteTop ?? $siteUrl), $siteName ?: $blogTitle, null, $smtp);
        // An edition not at the root takes no form, nor their notices and rules (§2.4).
        $notices = $edition === null && $origins !== null && $base !== null && $siteUrl !== null
            ? new FormNotices($db, $mail, $siteName ?: ($blogTitle ?: (string) parse_url($siteUrl, PHP_URL_HOST)), $origins[0] . $base . '/editor/inquiries.html', $timeZone, outbox: $outbox, siteLang: $langs[0] ?? null)
            : null;
        // The forms' rules (rules.md): what admins write in rules.json, run after a message is kept. They
        // make drafts through the Api made below, and read the data types it has; then the rules of the
        // plugins that are on, read below too (nocode-plugins.md §5.9).
        $late = ['api' => null, 'data' => null, 'plugins' => null];
        $rules = $notices !== null ? new FormRules($db, $data, $notices, static function () use (&$late): array {
            return $late;
        }, outbox: $outbox) : null;
        // Contact forms (forms.md): sent to the editor's address and answered with the site's own pages, so
        // only with the site's address; without it the forms say they cannot be sent.
        // Sent from the site's top too, where the site is seen at an address of its own ($siteTop).
        $topOrigin = $siteTop === null ? null : Standalone::originOf($siteTop);
        $forms = $edition === null && $origins !== null && $base !== null && $siteUrl !== null
            ? new Forms($db, $format, $renderer, $siteDir, $siteUrl, $origins[0] . $base, $topOrigin === null ? $origins : [...$origins, $topOrigin], $langs, notices: $notices, analytics: $analytics, rules: $rules, tagManager: $tagManager,
                // Their pages are titled with the site's name, as its pages are (rendering.md §5.2).
                nameIn: $sitePages !== null ? $sitePages->nameIn(...) : static fn (): string => $blogTitle,
                // The CSV of the messages is made in the data folder, never the system's temporary one (forms.md §7.2).
                timeZone: $timeZone, dataDir: $data)
            : null;
        // The plugins, read as trusted-front.php reads them (plugins.md), with those that come with WGE
        // (§9): only admins turn one on (Standalone::ROUTES). Where only WGE's own scripts may run, those
        // are written with the bytes checked against what WGE ships.
        // Those admins added from the screen (plugins-added/, no scripts) are read after them, with
        // their parts' definitions (nocode-plugins.md §4.4).
        $plugins = $sitePages !== null ? self::plugins($packages, $data, $db, $declared, $onlyBundled, $format) : null;
        if ($plugins !== null) {
            $types = $plugins->resolve()['data'];
        }
        $stylesFrom = $plugins;
        // The uploaded files to choose again (media.md): the icon and share picture as merged, and
        // site.json as it is (a value the operator's settings hide is kept there), name files too.
        // The pictures the parts and displays of the plugins that are on use are in use too
        // (nocode-plugins.md §4.2, display-templates.md §4).
        $media = new Media($db, $siteDir, static fn (): array => ['icon' => $settings('icon'), 'image' => $settings('image'), 'site' => (string) @file_get_contents($data . '/' . self::FILE)],
            others: $plugins === null ? null : static fn (): array => Plugins::mediaInUse($plugins->resolve()));
        // The pages a post's change asks for that a request does not write in its time, left to cron
        // (Rewrites, site.md §3.2): the data folder keeps what is left. Where cron does not run, the
        // editors' requests write it, and the pages after a new version (§3.3). The day's backup they
        // take while cron has stopped waits for the answer to be out, with the entry's $outbox (operations.md §3.2).
        $api = new Api($db, $siteDir, $format, $renderer, hosts: $hosts, siteUrl: $siteUrl, blog: $blog, site: $sitePages, data: $types, plugins: $plugins, schedules: $schedules, cron: $cron, backups: $backups, design: $design, formAction: $forms === null ? null : $forms->actionFor(...), verification: $google['verification'] ?? null, analytics: $analytics, tagManager: $tagManager, media: $media, redirects: $redirects, rewrites: $rewrites ?? new Rewrites($data . '/' . Rewrites::FILE), outbox: $outbox, rawHtml: $rawHtml, noForms: $edition !== null, edition: $edition, noindex: $noindex,
            past: $past ?? $outer !== null, reserved: $reserved, moved: $moved,
            // Links that show a draft to someone not signed in, at the root only (editor-ux.md §3.15).
            previewLinks: $edition === null, atRoot: $edition === null,
            // Seen at an address of its own: its 301 lines go to its folder's .htaccess, and its pages for
            // old addresses are put as a folder's too (standalone-editions.md §0.7).
            siteAway: $siteTop !== null);
        // Data is a site's only (data.md §2): a blog's rules make no drafts.
        $late = ['api' => $api, 'data' => $sitePages !== null ? $types : null, 'plugins' => $plugins];
        return [
            'api' => $api,
            'forms' => $forms,
            // Why the forms are off, for their ways' 404 to say (Standalone::formsOffReply).
            'formsOff' => $forms === null && $siteUrl === null && $edition === null ? 'no-site-url' : null,
            'notices' => $notices,
            'rules' => $forms === null ? null : $rules,
            'plugins' => $plugins,
            'design' => $design,
            'theme' => $theme,
            'copySamples' => $blog === null && $sitePages === null,
            'mail' => $mail,
            'mailName' => $siteName ?: $blogTitle,
            // The data types as Api has them, for taking the site's source out and back (site-export.md).
            'data' => $types,
            // The keys of theme.json and site.json this version does not use, by file (none: no file).
            'unused' => array_filter($unused),
        ];
    }

    /**
     * The keys of a site.json (readScreen's file) this version does not use: a later version's, or one
     * an earlier version had; readScreen passes them over and a save keeps them. In the order of their
     * bytes. None when the file cannot be read (readScreen says why).
     *
     * @return list<string>
     */
    public static function unusedKeys(string $file): array
    {
        [$value] = is_file($file) ? SiteFiles::readJson($file, true) : [null];
        if (!is_array($value)) {
            return [];
        }
        $keys = array_values(array_diff(array_map('strval', array_keys($value)), array_keys(self::KEYS)));
        usort($keys, 'strcmp');
        return $keys;
    }

    // ------------------------------------------------------------ the ways (GET|POST /api/settings, /api/theme, /api/types)

    /**
     * One of the screen's ways, after Standalone let an admin in: $what is settings, theme or types,
     * or the theme's versions before (GET theme/history) and one put back (POST theme/restore,
     * site-settings.md §6.1), the types' alike (GET types/history, POST types/restore: §6.2), and the
     * settings' (GET settings/history, POST settings/restore: §6.2.6).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(string $method, string $what, string $body): array
    {
        $ways = [
            'GET' => ['settings', 'theme', 'types', 'theme/history', 'types/history', 'settings/history'],
            'POST' => ['settings', 'theme', 'types', 'theme/restore', 'types/restore', 'settings/restore'],
        ];
        if (!in_array($what, $ways[$method] ?? [], true)) {
            return [405, ['ok' => false, 'reason' => 'method']];
        }
        if ($method === 'GET') {
            return match ($what) {
                'settings' => $this->settings(),
                'theme' => $this->files()->theme(),
                'theme/history' => $this->files()->themeHistory(),
                'types' => $this->notASite() ?? $this->files()->types(),
                'types/history' => $this->notASite() ?? $this->files()->typesHistory(),
                // Read as the site reads site.json (readScreen): a key this version does not know is passed over.
                'settings/history' => $this->files()->settingsHistory(array_keys(self::KEYS), false),
            };
        }
        $input = json_decode($body, true);
        // Decoded again keeping {} as objects, for what is written and said back as it was sent.
        $raw = json_decode($body, false);
        $raw = $raw === [] ? new \stdClass() : $raw;
        if (!is_array($input) || ($input !== [] && array_is_list($input)) || !$raw instanceof \stdClass) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        return match ($what) {
            'settings' => $this->putSettings($input),
            'theme' => $this->files()->checkTheme($input, $raw) ?? $this->locked(fn (): array => $this->files()->putTheme($input, $raw)),
            'theme/restore' => $this->files()->checkRestore($input) ?? $this->locked(fn (): array => $this->files()->restoreTheme($input)),
            'types' => $this->putTypes($input, $raw),
            'types/restore' => $this->restoreTypes($input),
            'settings/restore' => $this->restoreSettings($input),
        };
    }

    // A version before of the types put back (site-settings.md §6.2): its look first (dryRun, not held), as a save is.
    private function restoreTypes(array $input): array
    {
        $refused = $this->notASite() ?? $this->files()->checkTypesRestore($input);
        if ($refused !== null) {
            return $refused;
        }
        if ($input['dryRun'] ?? false) {
            [$status, $reply] = $this->files()->restoreTypes($input);
            // Put back where there is no types.json: the pages of data- ids it would close, named (closedPages).
            $closed = $status === 200 ? $this->files()->closedPages(json_decode(json_encode($reply['types']), true)) : null;
            return [$status, $reply + ($closed === null ? [] : ['dataPages' => $closed])];
        }
        return $this->locked(fn (): array => $this->files()->restoreTypes($input));
    }

    private function putTypes(array $input, \stdClass $raw): array
    {
        $refused = $this->notASite() ?? $this->files()->checkTypes($input, $raw);
        if ($refused !== null) {
            return $refused;
        }
        if ($input['dryRun'] ?? false) {
            [$refused, $affected, $unchecked] = $this->files()->lookTypes($input['types']);
            // A first declaration: the pages of data- ids it would close, named (closedPages).
            $closed = $this->files()->closedPages($input['types']);
            return $refused ?? [200, ['ok' => true, 'affected' => $affected] + $unchecked + ($closed === null ? [] : ['dataPages' => $closed])];
        }
        return $this->locked(fn (): array => $this->files()->putTypes($input, $raw));
    }

    // ------------------------------------------------------------ the settings (site-settings.md §3)

    private function settings(): array
    {
        $file = $this->dataDir . '/' . self::FILE;
        $screen = self::readScreen($file);
        $get = self::merged($this->operator, is_array($screen) ? $screen : []);
        return [200, ['ok' => true] + $this->said($get) + [
            'hash' => is_file($file) ? hash_file('sha256', $file) : null,
            // The first time (site-settings.md §5): a site of no kind yet, which no one has begun to
            // write, and whose kind the operator left to the screen. The editor asks for its kind then.
            'firstTime' => self::kindOf($get) === 'none' && !in_array('name', $this->fixed(), true) && !in_array('blogTitle', $this->fixed(), true)
                && $this->neverPublished() && (int) $this->db->query('SELECT COUNT(*) FROM pages')->fetchColumn() === 0,
            // The time zones to choose from (site-settings.md §12): PHP's, as the server checks them.
            'timeZones' => \DateTimeZone::listIdentifiers(),
        ] + (is_string($screen) ? ['problem' => $screen] : [])];
    }

    /**
     * What GET and POST say of the settings: each value as served, those the operator fixed, the kind,
     * the kinds it may become now, and whether anything was ever published (then the kind stays).
     */
    private function said(\Closure $get): array
    {
        $values = [];
        foreach (array_keys(self::KEYS) as $key) {
            $values[$key] = $get($key);
        }
        // A zone PHP does not know is none (Japan's, as the site is served: timeZoneOf).
        if ($values['timeZone'] !== '' && !Schedules::validTimeZone($values['timeZone'])) {
            $values['timeZone'] = '';
        }
        $kinds = [];
        foreach (['site', 'blog', 'site-blog'] as $kind) {
            $as = self::withKind($get, $kind, $this->fixed());
            // A kind the operator's names do not let it be is not offered (a name fixed: never a blog alone).
            if ($kind === self::kindOf($get) || (self::kindOf($as) === $kind && $this->kindRefusal($get, $as) === null)) {
                $kinds[] = $kind;
            }
        }
        // Whether Google Analytics may be on here (analytics.md): the screen says why not, and that a value kept is held.
        // The same answer for Google Tag Manager (tag-manager.md): where Google's scripts may run.
        return ['settings' => $values, 'fixed' => $this->fixed(), 'kind' => self::kindOf($get), 'kinds' => $kinds, 'published' => !$this->neverPublished(), 'analyticsAllowed' => $this->scriptsAllowed];
    }

    /** The keys the operator gave a value (settings.php, or the environment): read only here. @return list<string> */
    private function fixed(): array
    {
        return array_values(array_filter(array_keys(self::KEYS), fn (string $k): bool => trim(($this->operator)($k)) !== ''));
    }

    /**
     * The settings $get with the kind $kind: a name or a blog's title given where the kind has one
     * and there is none ("x", for telling only), taken away where it has none (unless the operator
     * fixed it: then the kind cannot be had, and the refusal says so).
     */
    private static function withKind(\Closure $get, string $kind, array $fixed): \Closure
    {
        $named = in_array($kind, ['site', 'site-blog'], true);
        $blog = in_array($kind, ['blog', 'site-blog'], true);
        return static function (string $key) use ($get, $named, $blog, $fixed): string {
            $now = $get($key);
            if ($key === 'name' && !in_array($key, $fixed, true)) {
                return $named ? ($now === '' ? 'x' : $now) : '';
            }
            if ($key === 'blogTitle' && !in_array($key, $fixed, true)) {
                return $blog ? ($now === '' ? 'x' : $now) : '';
            }
            return $now;
        };
    }

    /**
     * A version before of the settings put back (site-settings.md §6.2.6): saved as the screen saves them
     * (putSettings: the kind once published, Editions::checkSettings, the time zone, Google's scripts),
     * site.json before kept in history/ (so going back is a version too). What the operator wrote is
     * never the version's: it is not sent, and the screen's value for it stays in site.json as it is
     * now, as a save keeps it. A key this version does not know stays as it is now too. Its look first
     * (dryRun, not held), as the types'.
     */
    private function restoreSettings(array $input): array
    {
        $files = $this->files();
        $refused = $files->checkSettingsRestore($input);
        if ($refused !== null) {
            return $refused;
        }
        [$refused, $values] = $files->settingsToRestore($input, array_keys(self::KEYS), false);
        if ($refused !== null) {
            return $refused;
        }
        $sent = ['settings' => array_diff_key($values, array_flip($this->fixed())), 'expectedHash' => $input['expectedHash']];
        return $this->putSettings($sent, (string) $input['name'], $input['dryRun'] ?? false);
    }

    /**
     * POST /api/settings (site-settings.md §3), and a version before put back ($restored: its name,
     * said in the answer). $dry: checked as it would be written, but not held nor written: the
     * settings as they would be served, and the hash now.
     */
    private function putSettings(array $input, ?string $restored = null, bool $dry = false): array
    {
        $refuse = static fn (?string $key, string $message): array => [422, ['ok' => false, 'reason' => 'site-settings', 'key' => $key, 'message' => $message]];
        if (!array_key_exists('expectedHash', $input) || !SiteFiles::hashOrNull($input['expectedHash'])) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => 'expectedHash（読んだときの hash。無ければ null）が要ります']];
        }
        $given = $input['settings'] ?? null;
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            return $refuse(null, 'settings はオブジェクトです');
        }
        $fixed = $this->fixed();
        $screen = [];
        foreach ($given as $key => $value) {
            $key = (string) $key;
            if (!array_key_exists($key, self::KEYS)) {
                return $refuse($key, "settings.{$key} は使えない項目です");
            }
            if (!is_string($value)) {
                return $refuse($key, "settings.{$key} は文字列です");
            }
            $value = trim($value);
            // What the operator wrote is the value: sent as it is (or not at all); what the screen had
            // chosen for it before stays in site.json as it was (it is the value again once the
            // operator's is taken away, rather than a kind of site no one chose).
            if (in_array($key, $fixed, true)) {
                if ($value !== '' && $value !== trim(($this->operator)($key))) {
                    return $refuse($key, 'この項目は設定ファイル（settings.php）で決まっています。画面からは変更できません');
                }
                continue;
            }
            if ($value !== '') {
                $screen[$key] = $value;
            }
        }
        // The time zone (site-settings.md §12): one PHP knows; Japan's, the default, is not kept.
        if (isset($screen['timeZone']) && !Schedules::validTimeZone($screen['timeZone'])) {
            return $refuse('timeZone', 'タイムゾーンは一覧から選んでください');
        }
        if (($screen['timeZone'] ?? '') === Schedules::DEFAULT_TIME_ZONE) {
            unset($screen['timeZone']);
        }
        $after = self::merged($this->operator, $screen);
        $key = null;
        $nameOf = static fn (string $k): string => 'settings.' . $k;
        // Each value the screen writes, those the kind does not use now too: the operator's file may
        // give a name or languages later, and a site whose settings are wrong is not served then
        // (site-settings.md §3). The operator's own values are not the screen's to check: it cannot
        // change them. Then all of them together, as the site is served.
        $checked = Editions::checkSettings(static fn (string $k): string => $screen[$k] ?? '', $nameOf, $key, true);
        if (!is_string($checked)) {
            $checked = Editions::checkSettings($after, $nameOf, $key);
        }
        if (is_string($checked)) {
            return $refuse($key, $checked);
        }
        $change = function () use ($screen, $after, $refuse, $input, $fixed, $restored, $dry): array {
            $file = $this->dataDir . '/' . self::FILE;
            $hash = is_file($file) ? hash_file('sha256', $file) : null;
            if ($hash !== $input['expectedHash']) {
                return [409, ['ok' => false, 'reason' => 'settings-changed', 'hash' => $hash, 'message' => 'サイト設定がほかの人によって変更されました。再読み込みしてから編集してください']];
            }
            $now = self::readScreen($file);
            $before = self::merged($this->operator, is_array($now) ? $now : []);
            $refused = $this->kindRefusal($before, $after);
            if ($refused !== null) {
                return $refuse(...$refused);
            }
            // Google Analytics is turned on only where the site's own scripts may run (analytics.md):
            // where the site shares the editor's origin, Google's script would run as the admins' screen
            // does. A value kept from before may stay (held, not written), so the rest can be saved.
            // Google Tag Manager the same, and more so (tag-manager.md §5): the container's own scripts run there.
            foreach (['analytics' => self::ANALYTICS_REFUSED, 'tagManager' => self::TAG_MANAGER_REFUSED] as $k => $why) {
                $value = $screen[$k] ?? '';
                if (!$this->scriptsAllowed && $value !== '' && $value !== (is_array($now) ? ($now[$k] ?? '') : '')) {
                    return $refuse($k, $why);
                }
            }
            // Keys this version does not know stay as they were (a later version's), and so do those
            // the operator's file gives now.
            [$kept] = SiteFiles::readJson($file, true);
            $object = is_array($kept) ? array_diff_key($kept, array_diff_key(self::KEYS, array_flip($fixed))) : [];
            foreach (self::KEYS as $k => $_) {
                if (isset($screen[$k])) {
                    $object[$k] = $screen[$k];
                }
            }
            $bytes = $object === [] ? null : SiteFiles::encode((object) $object);
            if ($dry) {
                return [200, ['ok' => true] + $this->said($after) + ['hash' => $hash]];
            }
            $this->hook('write');
            // site.json before kept in history/ (site-settings.md §6.2.6). Nothing ever published: nothing
            // is written again (files() says so); the site is only opened with them.
            [$error, $rewrote, $unserved, $more] = $this->files()->replace($file, $bytes, 'site');
            if ($error !== null) {
                return $error;
            }
            return [200, ['ok' => true] + $this->said($after) + ['hash' => $bytes === null ? null : hash('sha256', $bytes), 'rewrote' => $rewrote]
                + ($restored === null ? [] : ['restored' => $restored]) + ($unserved === null ? [] : ['unserved' => $unserved]) + $more];
        };
        return $dry ? $change() : $this->locked($change);
    }

    /**
     * Why the kind of site may not go from $before's to $after's (site-settings.md §3.2): [key,
     * message], or null when it may (it stays, or nothing was ever published). The addresses of what
     * was published follow from the kind: a page of a site at its path, a post in blog/ or at the root.
     * Once something was, a site may only be given a blog while none of its pages would become a post,
     * as an edition (editions.md §4).
     *
     * @return array{0: string, 1: string}|null
     */
    private function kindRefusal(\Closure $before, \Closure $after): ?array
    {
        $wasNamed = $before('name') !== '';
        $isNamed = $after('name') !== '';
        $wasBlog = $before('blogTitle') !== '';
        $isBlog = $after('blogTitle') !== '';
        // (A name the operator gave stays in both: merged() gives it first.)
        if ($wasNamed === $isNamed && $wasBlog === $isBlog) {
            return null;
        }
        if ($this->neverPublished()) {
            return null;
        }
        if ($wasNamed && $isNamed && !$wasBlog && $isBlog) {
            return $this->files()->pathless() === 0 ? null
                : ['blogTitle', 'ブログを追加できるのは、アドレスの無いページが無いときだけです（追加すると、そのページはブログの記事になります）'];
        }
        return [$wasNamed !== $isNamed ? 'name' : 'blogTitle', '一度公開したサイトの形は変更できません（公開したページのアドレスが変わるため）。ホームページにブログを追加することだけはできます'];
    }

    /** Whether nothing was ever published: no page's version was, none waits for its time, and no file is in the ledger. */
    private function neverPublished(): bool
    {
        if ($this->db->query("SELECT 1 FROM versions WHERE kind = 'publish' LIMIT 1")->fetchColumn() !== false) {
            return false;
        }
        if ($this->db->query("SELECT 1 FROM site_files LIMIT 1")->fetchColumn() !== false) {
            return false;
        }
        $schedules = $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schedules'")->fetchColumn() !== false;
        return !$schedules || $this->db->query('SELECT 1 FROM schedules LIMIT 1')->fetchColumn() === false;
    }

    /** 409 not-a-site where the site is not one of pages (types are a site's only, data.md §2), as an edition's way says it. */
    private function notASite(): ?array
    {
        $get = $this->current();
        if (is_string($get)) {
            return [409, ['ok' => false, 'reason' => 'not-a-site', 'message' => 'サイト設定を読み込めません: ' . $get]];
        }
        return $get('name') === '' ? [409, ['ok' => false, 'reason' => 'not-a-site', 'message' => 'データの種類は、サイト名を設定したサイトでだけ使えます']] : null;
    }

    /** The settings as served now, or what is wrong with site.json. @return (\Closure(string): string)|string */
    private function current(): \Closure|string
    {
        $screen = self::readScreen($this->dataDir . '/' . self::FILE);
        return is_string($screen) ? $screen : self::merged($this->operator, $screen);
    }

    // ------------------------------------------------------------ inside

    /** The site's files as SiteFiles changes them; the pages a contact form answers with are written again with the pages. */
    private function files(): SiteFiles
    {
        return new SiteFiles(
            $this->dataDir,
            $this->open,
            fn (): PDO => $this->db,
            $this->source,
            fn (): \Closure|string => $this->current(),
            $this->testHook,
            rebuilt: static function (array $site): void {
                $site['forms']?->writePages();
            },
            // While nothing was ever published, a change writes nothing in the site's folder (§4).
            published: fn (): bool => !$this->neverPublished(),
            // The plugins as the site opens them, those added from the screen too (open(); the review of 2026-12-11).
            plugins: fn (?array $base): ?Plugins => self::plugins(dirname($this->source), $this->dataDir, $this->db, $base, !$this->scriptsAllowed, SourceFormat::fromSchemaFile($this->source . '/schema.json')),
            // The site on its own has the forms' rules (rules.json): a version's look says those it leaves wrong.
            rules: true,
        );
    }

    /**
     * The site's plugins, read as the site is opened (open(), and the data types' screen, SiteFiles):
     * the operator's plugins/, WGE's own (packages/plugins) and those added from the screen
     * (plugins-added/, with their parts' definitions and their rules); null when there is none of the
     * three folders.
     */
    public static function plugins(string $packages, string $data, PDO $db, ?array $declared, bool $onlyBundled, SourceFormat $format): ?Plugins
    {
        return is_dir($data . '/plugins') || is_dir($packages . '/plugins') || is_dir($data . '/' . Plugins::ADDED)
            ? Plugins::open($db, $data . '/plugins', $declared, $packages . '/plugins', $onlyBundled, $data . '/' . Plugins::ADDED, $format, rules: true, styles: true) : null;
    }

    /**
     * Runs $change holding the site's own lock (the data folder's .admin.lock, as an edition's): one
     * change of its files at a time; a second waits, then finds the hash changed.
     *
     * @param \Closure(): array{0: int, 1: array<string, mixed>} $change
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function locked(\Closure $change): array
    {
        $this->hook('lock');
        $own = @fopen($this->dataDir . '/.admin.lock', 'c');
        if ($own === false || !flock($own, LOCK_EX)) {
            throw new \RuntimeException('cannot hold the site\'s lock');
        }
        try {
            return $change();
        } finally {
            flock($own, LOCK_UN);
            fclose($own);
        }
    }

    private function hook(string $point): void
    {
        if ($this->testHook !== null) {
            ($this->testHook)($point);
        }
    }
}
