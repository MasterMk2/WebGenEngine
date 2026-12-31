<?php
// Plugins (docs/design/plugins.md): folders the site's operator puts in WGE_DATA/plugins/<id>/,
// each with a plugin.json declaring what it adds and the rights it asks for. A plugin does nothing
// until an admin turns it on, approving those rights; when the rights it declares change, it waits
// for a new approval. Nothing in a plugin is ever run by the server. A plugin adds data types
// (data.md), parts pages place (共通パーツ, nocode-plugins.md §4) and scripts that run in the
// browsers of the site's visitors (plugins.md §8), each with the right it needs. On its own
// (standalone-entry.php) the plugins that come with WGE are listed too, without being copied
// (plugins.md §9); a plugin is WGE's own only while its bytes are those WGE ships (BUNDLED).
// Admins may add plugins without scripts from the screen (PluginFiles.php, nocode-plugins.md §4.4):
// those are kept apart in WGE_DATA/plugins-added/<id>/, and one read from there never has scripts,
// whatever its plugin.json says (the owner's decision of 2026-12-11; foundation.md §1).

declare(strict_types=1);

namespace WebGenEngine\Server;

// The words of its rights and its refusals, in the language of the request (admin-english.md §30).
require_once __DIR__ . '/Words.php';

use PDO;
use WebGenEngine\Source\Displays;
use WebGenEngine\Source\Document;
use WebGenEngine\Source\Node;
use WebGenEngine\Source\Parts;
use WebGenEngine\Source\SourceError;
use WebGenEngine\Source\SourceFormat;

final class Plugins
{
    /** A plugin's id: its folder's name. */
    public const ID = '[a-z][a-z0-9-]{0,31}';
    public const MAX_PLUGINS = 50;
    public const MAX_MANIFEST = 65_536;
    private const MAX_NAME = 60;
    private const MAX_DESCRIPTION = 300;
    private const VERSION = '/^[0-9A-Za-z][0-9A-Za-z.+-]{0,31}$/D';
    private const KEYS = ['$schema', 'version', 'id', 'name', 'description', 'pluginVersion', 'permissions', 'types', 'scripts', 'parts', 'rules', 'styles', 'displays', 'adminUi'];
    /**
     * A screen in the admin (plugin-admin-ui.md §2.5): its keys; its modules, files of the plugin's own
     * folder (.mjs or .js), 1–5, each as large as a viewer's script; its stylesheets, 0–3, each as large as
     * the site's; who may open it, beside admins (§2.4: each with a right of its own); its label's length.
     */
    private const ADMIN_UI_KEYS = ['label', 'who', 'scripts', 'styles', 'drafts'];
    public const ADMIN_UI_SCRIPT = '/^[a-z0-9][a-z0-9_-]{0,63}\.(?:mjs|js)$/D';
    private const ADMIN_UI_MAX_SCRIPTS = 5;
    private const ADMIN_UI_MAX_STYLES = 3;
    public const ADMIN_UI_WHO = ['admin' => null, 'publish' => 'admin-ui-publish', 'edit' => 'admin-ui-edit'];
    private const MAX_LABEL = 20;
    /**
     * The names of WGE's own screens, a screen's label may not take, in both of the admin's languages:
     * the editor menu's items, lists and groups (words/ja|en/nav.json), each screen's name and title in
     * the words' tables, and every editor page's <title> (those not in the tables yet: Japanese); test.php
     * part 36 holds them to those. Compared as screenName() writes both, and refused followed by a bracket
     * too (the menu's items with a count: 「セキュリティ（要対応 1）」; plugin-admin-ui.md §9.2, §9.3; the
     * review of #299, low 1).
     */
    public const SCREEN_NAMES = ['ホーム', '記事', '記事一覧', 'ページ', 'ページ一覧', 'データ', 'メディア', 'お問い合わせ', 'パーツ・レイアウト', 'テーマ・フォント', '色・スタイル', 'フォント', 'プラグイン', 'ユーザー', 'ユーザー管理', 'セキュリティ', 'サイト設定', 'システム・ツール', 'データの種類', 'エディション', 'アドレスの転送', 'バックアップと定期実行', 'エクスポート・インポート', 'WordPress からインポート',
        'コンテンツ', 'デザイン', '管理・運用', '管理メニュー', 'アカウント', 'ログイン', 'セットアップ', '本人確認', 'フォームのルール', 'カテゴリー・タグ', 'プラグインの画面', 'AI エージェントの接続（MCP）', 'AI からの確認待ち',
        'Home', 'Posts', 'Pages', 'Data', 'Media', 'Inquiries', 'Parts & layouts', 'Theme & fonts', 'Colors & style', 'Fonts', 'Plugins', 'Users', 'Security', 'Site settings', 'System & tools', 'Editions', 'Redirects', 'Backups & scheduled tasks', 'Export & import', 'Import from WordPress',
        'Content', 'Design', 'Admin', 'Admin menu', 'Account', 'Sign in', 'Setup', 'Confirm it’s you', 'Plugin screen', 'AI agent connections (MCP)', 'Changes from AI waiting for you'];
    /** Why a plugin with styles does not read where they are not written (behind a front, router.php; plugins.md §12.1). */
    private const NO_STYLES_HERE = 'plugins.here.no-styles';
    /** The styles of all the plugins read, at most (plugins.md §12.3): checking them takes a request's time. */
    private const MAX_STYLES_ALL = 262_144;
    /** A plugin's rules for the site's forms (nocode-plugins.md §5.9): as rules.json's, this many at most. */
    public const MAX_RULES = 10;
    /** The right each action of a rule needs (nocode-plugins.md §4.2). */
    private const RULE_RIGHTS = ['notify' => 'rule-mail', 'entry' => 'rule-entries'];
    /** Why a plugin with rules does not read where rules are not read (behind a front, router.php: no forms there). */
    private const NO_RULES_HERE = 'plugins.here.no-rules';
    /**
     * What may never be in the words a plugin shows before it is approved (its name and description, a
     * rule's label, subject and a condition's value; the review of ⑤b, 低-1): what turns or hides the text
     * around it (the bidi controls), C1 controls, and the line and paragraph separators.
     */
    private const SPOOF = '/[\x{0080}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{2028}\x{2029}\x{FFF9}-\x{FFFB}]/u';
    /**
     * Nor, anywhere (the second review of ⑤b, 低-a): any format character (Cf: zero widths, the tags that
     * hide an ASCII text, the soft hyphen, WJ, the BOM, U+180E…), a variation selector (U+FE0F after an
     * emoji too: the emoji is shown without it), the Mongolian ones, CGJ, the Hangul fillers and the Khmer
     * signs that show nothing.
     */
    private const HIDDEN = '/[\p{Cf}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}\x{180B}-\x{180D}\x{180F}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{17B4}\x{17B5}]/u';
    /** A script is a file in the plugin's own folder (no folders below it), run on the pages it is for. */
    private const SCRIPT_FILE = '/^[a-z0-9][a-z0-9_-]{0,63}\.js$/D';
    /**
     * Which pages a script goes in: those with a list of data, those with a menu that folds (plugins.md §8),
     * all the site's pages (§8.6; asking viewer-script-all-pages besides).
     */
    private const SCRIPT_ON = ['collection', 'nav', 'all'];
    private const MAX_SCRIPTS = 5;
    /** The scripts a page may load at most (Renderer's MAX_SCRIPTS): the plugins on together, never more (§8.6). */
    public const MAX_PAGE_SCRIPTS = 10;
    private const MAX_SCRIPT_BYTES = 262_144;
    /** A stylesheet is a .css file in the plugin's own folder (plugins.md §12): this many, this large, this many rules. */
    private const STYLE_FILE = '/^[a-z0-9][a-z0-9_-]{0,63}\.css$/D';
    private const MAX_STYLES = 3;
    public const MAX_STYLE_BYTES = 65_536;
    private const MAX_STYLE_RULES = 500;
    /**
     * The checker's version, part of the key what it said is kept by (checkedStyles): a checker changed
     * (what it takes or how it writes it) changes this, so that nothing it said before is used.
     * 2: the selectors' brackets nested (the review of #263, low 1).
     */
    private const STYLE_CHECKER = 2;
    /**
     * The functions a plugin's styles may call (plugins.md §12.2), by their names in small letters: colours,
     * sums, gradients, grids, transforms, timing, filters, counters. Any other name( is refused: url,
     * image-set, image, cross-fade, element, src, attr, env, paint, expression and those yet to come.
     */
    private const STYLE_FUNCTIONS = [
        'rgb', 'rgba', 'hsl', 'hsla', 'hwb', 'lab', 'lch', 'oklab', 'oklch', 'color-mix',
        'calc', 'min', 'max', 'clamp', 'var',
        'linear-gradient', 'radial-gradient', 'conic-gradient', 'repeating-linear-gradient', 'repeating-radial-gradient', 'repeating-conic-gradient',
        'repeat', 'minmax', 'fit-content',
        'translate', 'translatex', 'translatey', 'rotate', 'scale', 'scalex', 'scaley', 'skew', 'skewx', 'skewy', 'matrix',
        'cubic-bezier', 'steps',
        'blur', 'brightness', 'contrast', 'drop-shadow', 'grayscale', 'hue-rotate', 'invert', 'opacity', 'saturate', 'sepia',
        'counter', 'counters',
    ];
    /** The pseudo-classes with a list a selector may use (after ":"). */
    private const STYLE_PSEUDO = ['not', 'is', 'where', 'has', 'nth-child', 'nth-last-child', 'nth-of-type', 'nth-last-of-type', 'lang', 'dir'];
    /** Why a stylesheet is refused, by the code checkStyles gives (fixtures/plugin-styles.json): each its words' key. */
    private const STYLE_WORDS = [
        'escape' => 'plugins.style.escape',
        'character' => 'plugins.style.character',
        'comment' => 'plugins.style.comment',
        'string' => 'plugins.style.string',
        'at-rule' => 'plugins.style.at-rule',
        'function' => 'plugins.style.function',
        'parenthesis' => 'plugins.style.parenthesis',
        'selector' => 'plugins.style.selector',
        'declaration' => 'plugins.style.declaration',
        'block' => 'plugins.style.block',
        'rules' => 'plugins.style.rules',
        'size' => 'plugins.style.size',
    ];

    /** A part's definition: a .wge file in the plugin's own folder (nocode-plugins.md §4.2). */
    public const PART_FILE = '/^[a-z0-9][a-z0-9_-]{0,63}\.wge$/D';
    public const MAX_PARTS = 20;
    public const MAX_PART_BYTES = 262_144;
    /** A part's name to show and each slot's, as a part the site's people make (Api::MAX_PART_LABEL). */
    private const MAX_PART_LABEL = 40;
    private const MAX_SLOTS = 50;
    /** A picture or PDF a part links to, in the plugin's media/: named as Api names the files it keeps. */
    public const MEDIA_FILE = '/^[0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf)$/D';
    private const MEDIA_REF = '#^\.\./media/([0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf))$#D';
    public const MAX_MEDIA = 50;
    /**
     * A data type's display (表示の形, display-templates.md §2.1): how a list writes each thing of a type,
     * its definition a .wge of the folder (as a part's: PART_FILE, MAX_PART_BYTES), its slots filled by
     * the fields "fields" names. As many as parts at most.
     */
    public const MAX_DISPLAYS = 20;
    private const DISPLAY_KEYS = ['name', 'label', 'type', 'file', 'fields'];
    /** Why a plugin with displays does not read where definitions are not read (behind a front, router.php). */
    private const NO_DISPLAYS_HERE = 'plugins.here.no-displays';
    /** Where the plugins admins added from the screen are kept, beside the operator's plugins/. */
    public const ADDED = 'plugins-added';

    /**
     * The rights a plugin may ask for, in the words the admin reads before turning it on. The
     * words are WGE's, never the plugin's, so a plugin cannot describe its rights as less than they are.
     * Each names its words (words/<language>/plugins.json), said in the reader's language by rights().
     */
    public const RIGHTS = [
        'data-types' => 'plugins.right.data-types',
        'viewer-script' => 'plugins.right.viewer-script',
        // A script on every page (plugins.md §8.6): asked besides viewer-script, so that a version going
        // from some pages to all of them is approved again (changed).
        'viewer-script-all-pages' => 'plugins.right.viewer-script-all-pages',
        'parts' => 'plugins.right.parts',
        // The rules (nocode-plugins.md §5.9): they attach to the site's forms by their names, as a site's own rule does.
        'rule-mail' => 'plugins.right.rule-mail',
        // As the rules screen says it (rules-core.mjs's PRIVACY_NOTE; the review of ⑤b, 低-4), and the limits shared (低-3).
        'rule-entries' => 'plugins.right.rule-entries',
        // The styles (plugins.md §12.1): every page's, not scoped; nothing loaded from elsewhere (the checker).
        'styles' => 'plugins.right.styles',
        // The displays (display-templates.md §4): no script, no picture nor embed of another site (§6), but
        // links may lead out, as a part's (the review of #272, I-3).
        'displays' => 'plugins.right.displays',
        // A screen in the admin (plugin-admin-ui.md §2.4): what it reads may leave the site (WebRTC is
        // open), the visitors' words the forms' rules copy into its types too; who may open it, beside admins.
        'admin-ui' => 'plugins.right.admin-ui',
        'admin-ui-drafts' => 'plugins.right.admin-ui-drafts',
        'admin-ui-publish' => 'plugins.right.admin-ui-publish',
        'admin-ui-edit' => 'plugins.right.admin-ui-edit',
    ];

    /**
     * The rights as the screens are given them, in the language of now.
     *
     * @param list<string> $ids of RIGHTS
     * @return list<array{id: string, label: string}>
     */
    public static function rights(array $ids): array
    {
        return array_map(static fn (string $r): array => ['id' => $r, 'label' => Words::say(self::RIGHTS[$r])], $ids);
    }

    /**
     * The plugins that come with WGE (packages/plugins/<id>/, plugins.md §9): the SHA-256 of each of
     * their files as WGE ships them. A plugin with one of these ids whose plugin.json and scripts are
     * exactly these bytes is WGE's own, read from WGE's folder or from a copy the operator put in
     * plugins/; with one byte changed it is not. Only WGE's own may run its scripts on a site that
     * shares the editor's origin when the operator did not allow scripts there (standalone.md §8.3).
     * test-standalone.php checks these against the files, so a change to a file is made here too.
     */
    public const BUNDLED = [
        'collection-filter' => [
            'plugin.json' => '15165bb730ff04d00c3335082221b3671138036cfdab3739b8eabe276d270deb',
            'filter.js' => '63ec477cbc0a9874cf24d5c5840521044d49fbf693509f5448347bc662f3cee2',
        ],
        'nav-menu' => [
            'plugin.json' => '7cdd715b074cfdbdfd149f14c101bb3043c276d9cfbbd5d8ff89ed0d80cddadf',
            'menu.js' => 'c35a0ea1080852a062f6674ad8b8ed9e6a73a0f177f31f64dd2ac1c7d7e2508c',
        ],
    ];
    /**
     * What the screens call each of them and say it does, as the keys of WGE's words (admin-english.md §38):
     * in the reader's language, for the bytes above alone. Their plugin.json is not changed for it: a copy
     * the operator put in plugins/ would be WGE's own no more, and held.
     */
    private const BUNDLED_WORDS = [
        'collection-filter' => ['plugins.bundled.filter-name', 'plugins.bundled.filter-about'],
        'nav-menu' => ['plugins.bundled.menu-name', 'plugins.bundled.menu-about'],
    ];

    /** @var list<array<string, mixed>> the plugins as read, by id (read()) */
    private array $found;
    /** The styles' bytes read so far in this reading of the folders (MAX_STYLES_ALL). */
    private int $styleBytes = 0;
    /** @var array{0: string, 1: list<array{id: string, css: string}>}|null styles() kept, by what it was of */
    private ?array $stylesNow = null;

    /**
     * @param list<array<string, mixed>> $base the types of types.json, which come first and always win
     */
    private function __construct(
        private readonly PDO $db,
        private readonly string $dir,
        private readonly array $base,
        private readonly ?string $bundled,
        private readonly bool $onlyBundled,
        private readonly ?string $added,
        private readonly ?SourceFormat $format,
        private readonly bool $rules,
        private readonly bool $styles = false,
    ) {
        $this->found = $this->readAll();
    }

    /**
     * Reads every plugin in $dir (its plugin.json, and the parts' files it names). A plugin that
     * cannot be read is listed with why, and never turns on; the others are not affected. $base is
     * the decoded types.json, already read by Data::fromDeclaration, or null.
     *
     * $bundled is WGE's own folder of plugins (packages/plugins), read where WGE runs on its own: each
     * of its plugins is listed too, unless the operator's folder has one of the same id, which is
     * used in its place (plugins.md §9). Null: the operator's folder only, as before.
     *
     * $onlyBundled: the site shares the editor's origin and the operator did not allow scripts there
     * (standalone.md §8.3). A plugin with scripts that is not WGE's own then is not turned on, and one
     * with the id of WGE's own whose bytes are not those any more is "held": it writes nothing. WGE's
     * own scripts are written with the very bytes checked here.
     *
     * $added is the folder of the plugins admins added from the screen (ADDED, nocode-plugins.md
     * §4.4), read where WGE runs on its own: listed after the operator's and WGE's own, never in
     * place of one of the same id. $format reads the parts' definitions; without it (behind a front,
     * where a source with a Part is refused, §8 の 14) a plugin with parts cannot be read.
     *
     * $rules: the plugins' rules for the site's forms are read (where WGE runs on its own and takes the
     * forms, FormRules.php loaded; nocode-plugins.md §5.9). Without (behind a front, router.php: no
     * forms there), a plugin with rules cannot be read, as one with parts.
     */
    public static function open(PDO $db, string $dir, ?array $base, ?string $bundled = null, bool $onlyBundled = false, ?string $added = null, ?SourceFormat $format = null, bool $rules = false, bool $styles = false): self
    {
        $db->exec('CREATE TABLE IF NOT EXISTS plugin_state (
            id TEXT PRIMARY KEY,
            permissions TEXT NOT NULL,
            approved_at INTEGER NOT NULL,
            scripts INTEGER
        )');
        // How many scripts it had when last counted (enable(); plugins.md §8.6.1 の 5, 2026-12-12). A table
        // made before gets the column, NULL in its rows: not counted yet.
        if (!in_array('scripts', array_column($db->query('PRAGMA table_info(plugin_state)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) {
            $db->exec('ALTER TABLE plugin_state ADD COLUMN scripts INTEGER');
        }
        if ($styles) {
            // What the checker said of each stylesheet's bytes (checkedStyles), kept to be read at each request.
            $db->exec('CREATE TABLE IF NOT EXISTS plugin_styles (
                hash TEXT PRIMARY KEY,
                result TEXT NOT NULL,
                at INTEGER NOT NULL
            )');
        }
        return new self($db, $dir, $base['types'] ?? [], $bundled, $onlyBundled, $added, $format, $rules, $styles);
    }

    /** How long what the checker said is used (checkedStyles): then the file is checked again. */
    private const STYLES_KEPT = 30 * 86400;

    /**
     * checkStyles() of $bytes, kept in the database (plugin_styles) by styleKey(), worked out again at each
     * reading (the review of #263, low 2: each request opens the plugins, and checking 256 KB took up to
     * 280 ms). Never beside the plugin's files: what a plugin's folder holds is never taken as checked. A
     * bytes' change, or a checker changed, is a new key, so checked again. An answer is used for 30 days
     * from when it was worked out, read or not (the second review of #263, low 1), then worked out again.
     * A row that does not read as one checkStyles() gives is checked again too. Why one is refused is kept
     * as Words::keep makes it and said in the reader's language (admin-english.md §31): one row, whoever
     * reads it. One kept before that is a sentence (Japanese), given as it is.
     *
     * @return array{0: ?string, 1: ?array{0: string, 1: string, 2: int}}
     */
    private function checkedStyles(string $bytes): array
    {
        $key = self::styleKey($bytes);
        $now = time();
        try {
            $q = $this->db->prepare('SELECT result FROM plugin_styles WHERE hash = ? AND at >= ?');
            $q->execute([$key, $now - self::STYLES_KEPT]);
            $kept = json_decode((string) $q->fetchColumn(), true);
            // Closed before the write below: else it fails at once under another's lock (operations.md §8.2).
            $q->closeCursor();
        } catch (\PDOException) {
            $kept = null;
        }
        if (is_array($kept) && array_keys($kept) === ['css'] && is_string($kept['css'])) {
            return [$kept['css'], null];
        }
        if (is_array($kept) && array_keys($kept) === ['problem'] && is_array($kept['problem']) && count($kept['problem']) === 3
            && is_string($kept['problem'][0]) && (is_string($kept['problem'][1]) || self::isKept($kept['problem'][1])) && is_int($kept['problem'][2])) {
            return [null, self::styleSaid($kept['problem'])];
        }
        $result = self::checkStylesKept($bytes);
        try {
            $this->db->prepare('INSERT OR REPLACE INTO plugin_styles (hash, result, at) VALUES (?, ?, ?)')
                ->execute([$key, json_encode($result[0] !== null ? ['css' => $result[0]] : ['problem' => $result[1]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $now]);
            // Those past their time go (never used, above; one in use was just worked out again).
            $this->db->prepare('DELETE FROM plugin_styles WHERE at < ?')->execute([$now - self::STYLES_KEPT]);
        } catch (\PDOException) {
            // Not kept (a database read only): checked again next time, as before.
        }
        return [$result[0], $result[1] === null ? null : self::styleSaid($result[1])];
    }

    /** Whether $v is words as Words::keep() makes them. */
    private static function isKept(mixed $v): bool
    {
        return is_array($v) && array_keys($v) === ['word', 'with'] && is_string($v['word']) && is_array($v['with']);
    }

    /**
     * Why a stylesheet is refused, its words as kept said in the language of now.
     *
     * @param array{0: string, 1: string|array{word: string, with: array<string, mixed>}, 2: int} $why
     * @return array{0: string, 1: string, 2: int}
     */
    private static function styleSaid(array $why): array
    {
        return [$why[0], Words::now()->read($why[1]), $why[2]];
    }

    /**
     * What checkStyles() said of $bytes is kept by (checkedStyles): the SHA-256 of the checker's version,
     * the running code's WGE version (Updates::VERSION), the checker's own source on disk (this file's
     * bytes: whatever of it changes, nothing said before is used, the version raised or not; the second
     * review of #263, low 1) and the very bytes read.
     */
    public static function styleKey(string $bytes, ?string $version = null): string
    {
        static $source = null;
        $source ??= hash_file('sha256', __FILE__) ?: '';
        // The running code's WGE version too (the entry loads Updates.php before any request): during an
        // update, a process still running the older code (opcache) reads the new file's fingerprint but
        // keeps its older version, so what it says is kept apart. Where Updates.php is not loaded (the
        // tools), none: the fingerprint still tells checkers apart. $version: for the tests.
        $version ??= class_exists(Updates::class, false) ? Updates::VERSION : '';
        return hash('sha256', self::STYLE_CHECKER . "\n" . $version . "\n" . $source . "\n" . $bytes);
    }

    /**
     * Reads the folders again (after a plugin was added, updated or deleted from the screen), so that
     * what is resolved and written next is what is there now.
     */
    public function reread(): void
    {
        $this->found = $this->readAll();
    }

    /**
     * The styles of the plugins that are on, as resolve() gives them (plugins.md §12): what style.css
     * ends with. Asked each time a style.css is written (once a page as the site is written again), so
     * kept while the plugins read and those approved are the same; none at once where no plugin read has
     * styles (the stylesheet as before, no question of the database).
     *
     * @return list<array{id: string, css: string}>
     */
    public function styles(): array
    {
        if (array_filter($this->found, static fn (array $p): bool => isset($p['css'])) === []) {
            return [];
        }
        $approved = $this->approved();
        $key = json_encode([array_map(static fn (array $p): string => $p['id'] . ':' . md5($p['css'] ?? ''), $this->found), $approved], JSON_THROW_ON_ERROR);
        if ($this->stylesNow === null || $this->stylesNow[0] !== $key) {
            $this->stylesNow = [$key, $this->resolve($approved)['styles']];
        }
        return $this->stylesNow[1];
    }

    /** @return list<array<string, mixed>> */
    private function readAll(): array
    {
        $this->styleBytes = 0;
        $found = [];
        foreach (self::folders($this->dir) as $name) {
            if (count($found) === self::MAX_PLUGINS) {
                error_log('wge: more than ' . self::MAX_PLUGINS . ' plugins; the rest are left out');
                break;
            }
            $found[$name] = $this->read($this->dir, $name, 'operator');
        }
        foreach ($this->bundled === null ? [] : self::folders($this->bundled) as $name) {
            $found[$name] ??= $this->read($this->bundled, $name, 'wge');
        }
        foreach ($this->added === null ? [] : self::folders($this->added) as $name) {
            // The operator's and WGE's own come first (plugins.md §9.2): one added of the same id
            // is not used. The screen refuses to add one (PluginFiles), so only a later one does so.
            if (isset($found[$name]) || isset(self::BUNDLED[$name])) {
                error_log('wge: the plugin ' . $name . ' added from the screen has the id of the operator\'s or WebGenEngine\'s own; it is not used');
                continue;
            }
            if (count($found) >= self::MAX_PLUGINS) {
                error_log('wge: more than ' . self::MAX_PLUGINS . ' plugins; the rest are left out');
                break;
            }
            $found[$name] = $this->read($this->added, $name, 'added');
        }
        ksort($found, SORT_STRING);
        return array_values($found);
    }

    /** @return list<string> the folders in $dir by name, not those whose names start with "." */
    private static function folders(string $dir): array
    {
        $names = is_dir($dir) && !is_link($dir) ? (scandir($dir) ?: []) : [];
        sort($names, SORT_STRING);
        return array_values(array_filter($names, static fn (string $n): bool => $n !== '' && $n[0] !== '.' && is_dir($dir . '/' . $n)));
    }

    /** Whether the plugin $id is WGE's own (BUNDLED): its bytes are, wherever it was read from. */
    public function isBundled(string $id): bool
    {
        return ($this->find($id)['bundled'] ?? null) === true;
    }

    /** The folder of the plugins admins add from the screen, where they may be (null: none here). */
    public function addedDir(): ?string
    {
        return $this->added;
    }

    /** Whether parts' definitions are read here (the site on its own). */
    public function readsParts(): bool
    {
        return $this->format !== null;
    }

    /** Whether the plugins' rules are read here (the site on its own, open()'s $rules). */
    public function readsRules(): bool
    {
        return $this->rules;
    }

    /**
     * Whether a plugin read has rules (on or not): without any, the forms need not ask resolve() for
     * them (FormRules), and a site runs as before ⑤b.
     */
    public function hasRules(): bool
    {
        foreach ($this->found as $p) {
            if (isset($p['manifest']['rules'])) {
                return true;
            }
        }
        return false;
    }

    /** How many rules the plugins added from the screen have, but the one of $except (it is replaced). */
    public function addedRuleCount(string $except): int
    {
        $n = 0;
        foreach ($this->found as $p) {
            if ($p['from'] === 'added' && $p['id'] !== $except && is_array($p['manifest']['rules'] ?? null)) {
                $n += count($p['manifest']['rules']);
            }
        }
        return $n;
    }

    /** The types of types.json (an export offers those, never a plugin's). @return list<array<string, mixed>> */
    public function baseTypes(): array
    {
        return $this->base;
    }

    /**
     * Whose the id $id is when a plugin of it may not be added from the screen: "operator" (a folder
     * of that name in the operator's plugins/, read or not) or "wge" (one of WebGenEngine's own, the
     * folder given or not); null when it may be. One added before is not either.
     */
    public function reservedBy(string $id): ?string
    {
        if (is_dir($this->dir . '/' . $id) || is_link($this->dir . '/' . $id)) {
            return 'operator';
        }
        if (isset(self::BUNDLED[$id]) || ($this->bundled !== null && is_dir($this->bundled . '/' . $id))) {
            return 'wge';
        }
        return null;
    }

    /** The plugin added from the screen as read, or null (none of that id, or another's). @return array<string, mixed>|null */
    public function addedOne(string $id): ?array
    {
        $p = $this->find($id);
        return $p !== null && $p['from'] === 'added' ? $p : null;
    }

    /** Forgets what was approved for $id (a plugin added anew, or deleted): it waits for an admin again. */
    public function forget(string $id): void
    {
        $this->db->prepare('DELETE FROM plugin_state WHERE id = ?')->execute([$id]);
    }

    // ------------------------------------------------------------ the rules an admin turned off (nocode-plugins.md §5.9, A9)

    /**
     * The rules of plugins an admin turned off one by one, on the rules' screen (FormRules): by plugin id,
     * each rule's id => when. Kept apart from the approvals (plugin_state, which turning a plugin off
     * takes away): a rule stays off while its plugin is turned off and on, and across new versions of it,
     * by the plugin's id and the rule's; deleted with the plugin, or a plugin added anew, they are
     * forgotten (forgetRuleOffs). The table is made when one is first turned off: a site that never does
     * has the tables it had.
     *
     * @return array<string, array<string, int>>
     */
    public function ruleOffs(): array
    {
        if (!$this->hasRuleOffs()) {
            return [];
        }
        $out = [];
        foreach ($this->db->query('SELECT plugin, rule, off_at FROM plugin_rule_offs ORDER BY plugin, rule')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['plugin']][(string) $r['rule']] = (int) $r['off_at'];
        }
        return $out;
    }

    /** Turns the rule $rule of the plugin $id off (not to run) or back on (as its plugin says). */
    public function setRuleOff(string $id, string $rule, bool $off, int $now): void
    {
        if ($off) {
            $this->db->exec('CREATE TABLE IF NOT EXISTS plugin_rule_offs ( plugin TEXT NOT NULL, rule TEXT NOT NULL, off_at INTEGER NOT NULL, PRIMARY KEY (plugin, rule) )');
            $this->db->prepare('INSERT OR IGNORE INTO plugin_rule_offs (plugin, rule, off_at) VALUES (?, ?, ?)')->execute([$id, $rule, $now]);
        } elseif ($this->hasRuleOffs()) {
            $this->db->prepare('DELETE FROM plugin_rule_offs WHERE plugin = ? AND rule = ?')->execute([$id, $rule]);
        }
    }

    /**
     * Forgets the rules turned off of $id: a plugin deleted from the screen, or one added anew (not one
     * whose approval a clash took). A table of that name not as made here (the review of #216): said in
     * the log, and the deleting or adding goes on; what is turned off cannot be read then either, and no
     * plugin's rule runs (FormRules), so nothing turned off of it runs by this.
     */
    public function forgetRuleOffs(string $id): void
    {
        try {
            if ($this->hasRuleOffs()) {
                $this->db->prepare('DELETE FROM plugin_rule_offs WHERE plugin = ?')->execute([$id]);
            }
        } catch (\Throwable $e) {
            error_log('wge: the plugins\' rules turned off could not be forgotten: ' . $e->getMessage());
        }
    }

    private function hasRuleOffs(): bool
    {
        return $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'plugin_rule_offs'")->fetchColumn() !== false;
    }

    // ------------------------------------------------------------ what this site exported (nocode-plugins.md §4.9, A5)

    /** The exports kept of each part's or type's name, the newest ones. */
    public const MAX_EXPORTED = 20;

    /**
     * Keeps that this site exported $kind ('part' or 'type') $name as it was then ($sha256), so that a
     * zip taken back in is judged by the server's record of what was exported, never by what the zip says
     * it was (the review of #233, low 2). The newest MAX_EXPORTED of each name. The table is made with
     * the first export.
     */
    public function noteExported(string $kind, string $name, string $sha256, int $at): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS plugin_exports ( kind TEXT NOT NULL, name TEXT NOT NULL, sha256 TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY (kind, name, sha256) )');
        $this->db->prepare('INSERT INTO plugin_exports (kind, name, sha256, at) VALUES (?, ?, ?, ?) ON CONFLICT(kind, name, sha256) DO UPDATE SET at = excluded.at')->execute([$kind, $name, $sha256, $at]);
        $q = $this->db->prepare('SELECT sha256 FROM plugin_exports WHERE kind = ? AND name = ? ORDER BY at DESC, sha256');
        $q->execute([$kind, $name]);
        $drop = $this->db->prepare('DELETE FROM plugin_exports WHERE kind = ? AND name = ? AND sha256 = ?');
        foreach (array_slice($q->fetchAll(PDO::FETCH_COLUMN), self::MAX_EXPORTED) as $old) {
            $drop->execute([$kind, $name, (string) $old]);
        }
    }

    /** Whether this site exported $kind $name as $sha256 (noteExported); false where none is kept. */
    public function exportedHere(string $kind, string $name, string $sha256): bool
    {
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'plugin_exports'")->fetchColumn() === false) {
            return false;
        }
        $q = $this->db->prepare('SELECT 1 FROM plugin_exports WHERE kind = ? AND name = ? AND sha256 = ?');
        $q->execute([$kind, $name, $sha256]);
        return $q->fetchColumn() !== false;
    }

    /**
     * Runs $change, a change of which plugins are on (turning one on or off, adding, updating or deleting
     * one from the screen), one at a time: holding plugins-added/.lock, with the folders read again
     * first, so that it judges what is there now, not what this request read when it began (the review
     * of 2026-12-11). Without plugins-added/ there is no lock to take (no plugin was added from the
     * screen, and a new one is always off): the folders are read again all the same.
     *
     * @param \Closure(): array{0: int, 1: array<string, mixed>} $change
     * @param array{0: int, 1: array<string, mixed>} $cannot what is answered when the lock cannot be taken
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function locked(\Closure $change, array $cannot = [500, ['ok' => false, 'reason' => 'storage']]): array
    {
        $added = $this->added;
        $lock = null;
        if ($added !== null && is_dir($added) && !is_link($added)) {
            $lock = @fopen($added . '/.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX)) {
                return $cannot;
            }
        }
        try {
            $this->reread();
            return $change();
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * A plugin that is not on never comes on by itself (the review of 2026-12-11): what resolve() comes to
     * with $approvals (and $instead, as there), and the ids of those not on in $now that would be on there,
     * $except apart (the one an admin is adding). Each was approved and left off by a name another had
     * (clash): its approval is to be forgotten, so it stays off until an admin turns it on again, seeing
     * what it does. Without them, again, until none would.
     *
     * @param array<string, mixed> $now resolve() as it is
     * @param array<string, list<string>> $approvals
     * @param array<string, array<string, mixed>|null>|null $instead
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public function comingOn(array $now, array $approvals, ?array $instead = null, ?string $except = null): array
    {
        $wasOn = array_fill_keys(array_map('strval', array_column(array_filter($now['list'], static fn (array $r): bool => $r['state'] === 'on'), 'id')), true);
        $forget = [];
        while (true) {
            $tried = $this->resolve($approvals, $instead);
            $new = [];
            foreach ($tried['list'] as $row) {
                $one = (string) $row['id'];
                if ($row['state'] === 'on' && $one !== $except && !isset($wasOn[$one])) {
                    $new[] = $one;
                }
            }
            if ($new === []) {
                return [$tried, $forget];
            }
            foreach ($new as $one) {
                unset($approvals[$one]);
                $forget[] = $one;
            }
        }
    }

    /** The rights approved for $id, or null when none were. @return list<string>|null */
    public function approvedFor(string $id): ?array
    {
        return $this->approved()[$id] ?? null;
    }

    /**
     * A plugin as read: its manifest or why it cannot be read, where it is and from whom (the
     * operator's plugins/, WGE's own folder, or added from the screen), its parts; for an id of
     * BUNDLED, whether its files are those bytes, with its scripts' bytes kept when they are.
     *
     * @return array<string, mixed>
     */
    private function read(string $dir, string $name, string $from): array
    {
        $read = $this->readManifest($dir, $name, $from);
        $text = $read['text'] ?? null;
        unset($read['text']);
        // Its plugin.json's hash: a screen's version (plugin-admin-ui.md §1.3), the text not kept.
        $plugin = $read + ['dir' => $dir . '/' . $name, 'from' => $from, 'wge' => $from === 'wge', 'bundled' => null, 'bytes' => [], 'parts' => $read['parts'] ?? [], 'displays' => $read['displays'] ?? []] + ($text === null ? [] : ['sha256' => hash('sha256', $text)]);
        if (!isset(self::BUNDLED[$name]) || $from === 'added') {
            return $plugin;
        }
        $plugin['bundled'] = false;
        $want = self::BUNDLED[$name];
        $scripts = array_column($plugin['manifest']['scripts'] ?? [], 'file');
        // The plugin.json that was read (its text, not the file again), then each script it names.
        if ($text === null || count($scripts) + 1 !== count($want) || !hash_equals($want['plugin.json'], hash('sha256', $text))) {
            return $plugin;
        }
        $bytes = [];
        foreach ($scripts as $file) {
            $got = isset($want[$file]) && $file !== 'plugin.json' ? @file_get_contents($dir . '/' . $name . '/' . $file) : false;
            if ($got === false || !hash_equals($want[$file], hash('sha256', $got))) {
                return $plugin;
            }
            $bytes[$file] = $got;
        }
        return ['bundled' => true, 'bytes' => $bytes] + $plugin;
    }

    /** @return array<string, mixed> the plugin.json as read, with its text and its parts */
    private function readManifest(string $dir, string $name, string $from): array
    {
        $broken = static fn (string $key, string $message): array => ['id' => $name, 'manifest' => null, 'problem' => ['key' => $key, 'message' => $message]];
        if (preg_match('/^' . self::ID . '$/D', $name) !== 1) {
            return $broken('id', Words::say('plugins.folder.name'));
        }
        if (is_link($dir . '/' . $name)) {
            return $broken('id', Words::say('plugins.folder.link'));
        }
        $file = $dir . '/' . $name . '/plugin.json';
        if (!is_file($file) || is_link($file)) {
            return $broken('plugin.json', Words::say('plugins.file.missing', ['file' => 'plugin.json']));
        }
        if (filesize($file) > self::MAX_MANIFEST) {
            return $broken('plugin.json', Words::say('plugins.file.size', ['size' => '64 KB']));
        }
        $text = (string) file_get_contents($file);
        [$manifest, $problem] = self::decode($name, $text, $from === 'added', $this->rules);
        if ($problem !== null) {
            return $broken($problem[0], $problem[1]);
        }
        // The scripts must be there, as files of the folder itself.
        foreach ($manifest['scripts'] ?? [] as $i => $script) {
            $path = $dir . '/' . $name . '/' . $script['file'];
            if (!is_file($path) || is_link($path)) {
                return $broken("scripts[{$i}].file", Words::say('plugins.file.missing', ['file' => $script['file']]));
            }
            if (filesize($path) > self::MAX_SCRIPT_BYTES) {
                return $broken("scripts[{$i}].file", Words::say('plugins.file.size', ['size' => '256 KB']));
            }
        }
        // A screen's modules and stylesheets (plugin-admin-ui.md §2.5): files of the folder itself, as
        // large as a viewer's script and the site's stylesheets at most. Given as they are, in its frame only.
        foreach (['scripts' => [self::MAX_SCRIPT_BYTES, '256 KB'], 'styles' => [self::MAX_STYLE_BYTES, '64 KB']] as $key => [$max, $size]) {
            foreach ($manifest['adminUi'][$key] ?? [] as $i => $file) {
                $path = $dir . '/' . $name . '/' . $file;
                if (!is_file($path) || is_link($path)) {
                    return $broken("adminUi.{$key}[{$i}]", Words::say('plugins.file.missing', ['file' => $file]));
                }
                if (filesize($path) > $max) {
                    return $broken("adminUi.{$key}[{$i}]", Words::say('plugins.file.size-of', ['file' => $file, 'size' => $size]));
                }
            }
        }
        // The styles (plugins.md §12.2): files of the folder itself, each checked and written again here;
        // what goes on the pages is that, never the files as they are.
        $css = null;
        if (isset($manifest['styles'])) {
            if (!$this->styles) {
                return $broken('styles', Words::say(self::NO_STYLES_HERE));
            }
            $written = [];
            foreach ($manifest['styles'] as $i => $style) {
                $path = $dir . '/' . $name . '/' . $style['file'];
                if (!is_file($path) || is_link($path)) {
                    return $broken("styles[{$i}].file", Words::say('plugins.file.missing', ['file' => $style['file']]));
                }
                $size = (int) filesize($path);
                if ($size > self::MAX_STYLE_BYTES) {
                    return $broken("styles[{$i}].file", Words::say('plugins.file.size-of', ['file' => $style['file'], 'size' => '64 KB']));
                }
                $this->styleBytes += $size;
                if ($this->styleBytes > self::MAX_STYLES_ALL) {
                    return $broken('styles', Words::say('plugins.styles.total'));
                }
                [$one, $why] = $this->checkedStyles((string) file_get_contents($path));
                if ($one === null) {
                    return $broken("styles[{$i}].file", Words::say('plugins.styles.at', ['file' => $style['file'], 'line' => $why[2], 'problem' => $why[1]]));
                }
                if ($one !== '') {
                    $written[] = $one;
                }
            }
            $css = implode("\n", $written);
        }
        $parts = [];
        $displays = [];
        if (isset($manifest['parts']) || isset($manifest['displays'])) {
            if ($this->format === null) {
                return isset($manifest['parts']) ? $broken('parts', Words::say('plugins.here.no-parts')) : $broken('displays', Words::say(self::NO_DISPLAYS_HERE));
            }
            // One added from the screen as it was checked then, its files not read again (the review
            // of 2026-12-11); else read whole, its definitions kept as their hashes only (partSource).
            $folder = $dir . '/' . $name;
            $checked = $from === 'added' ? self::checkedParts($folder, $text, $manifest) : null;
            if ($checked === null) {
                [$problem, $parts, $displays] = self::readParts($manifest, self::folderReader($folder), $this->format);
                if ($problem !== null) {
                    return $broken($problem[0], $problem[1]);
                }
                $parts = self::withoutSources($parts, $folder);
                $displays = self::withoutSources($displays, $folder);
            } else {
                [$parts, $displays] = $checked;
            }
        }
        return ['id' => $name, 'manifest' => $manifest, 'problem' => null, 'text' => $text, 'parts' => $parts, 'displays' => $displays] + ($css === null ? [] : ['css' => $css]);
    }

    /**
     * A plugin.json's text as the manifest, or what is wrong with it as [where, why] (check()). One
     * added from the screen ($added) may have no scripts, whatever else it is: the same rule the
     * screen refuses one with (PluginFiles), kept here too so that no file put in plugins-added/
     * by any way runs a script on the site.
     *
     * $rules: rules are read here (open()'s $rules); else one with rules is refused before they are
     * checked. Its rules are checked as rules.json's (FormRules), read from the text as objects, so
     * that {} is told from [] as there.
     *
     * @return array{0: ?array<string, mixed>, 1: ?array{0: string, 1: string}}
     */
    public static function decode(string $folder, string $text, bool $added, bool $rules = false): array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return [null, ['plugin.json', Words::say('plugins.file.utf-8')]];
        }
        try {
            $manifest = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [null, ['plugin.json', Words::say('plugins.manifest.not-json')]];
        }
        if ($added && is_array($manifest) && array_key_exists('scripts', $manifest)) {
            return [null, ['scripts', Words::say('plugins.added.no-scripts')]];
        }
        // Nor styles (plugins.md §12.1): they change every page's look, with the checker alone to guard.
        if ($added && is_array($manifest) && array_key_exists('styles', $manifest)) {
            return [null, ['styles', Words::say('plugins.added.no-styles')]];
        }
        // Nor a screen in the admin (plugin-admin-ui.md §4.1): its scripts run in the browsers of those signed in.
        if ($added && is_array($manifest) && array_key_exists('adminUi', $manifest)) {
            return [null, ['adminUi', Words::say('plugins.added.no-scripts')]];
        }
        $raw = null;
        if (is_array($manifest) && array_key_exists('rules', $manifest)) {
            if (!$rules) {
                return [null, ['rules', Words::say(self::NO_RULES_HERE)]];
            }
            $object = json_decode($text, false, 64);
            $raw = $object instanceof \stdClass && property_exists($object, 'rules') ? $object->rules : null;
        }
        $problem = self::check($folder, $manifest, $raw);
        return $problem === null ? [$manifest, null] : [null, $problem];
    }

    /**
     * What is wrong with a manifest, as [where, why], or null (plugins.md §2, nocode-plugins.md
     * §4.2). Unknown names are refused too, so a mistyped one is never silently left out. The parts'
     * files are read by readParts(). The rules are checked as rules.json's (FormRules::checkEach), from
     * $rawRules (decoded as objects, decode()) when given, else from the arrays of $m.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function check(string $folder, mixed $m, mixed $rawRules = null): ?array
    {
        if (!is_array($m) || array_is_list($m)) {
            return ['plugin.json', Words::say('plugins.manifest.object')];
        }
        foreach (array_keys($m) as $k) {
            if (!in_array($k, self::KEYS, true)) {
                return [(string) $k, Words::say('plugins.manifest.unknown')];
            }
        }
        if (($m['version'] ?? null) !== 1) {
            return ['version', Words::say('plugins.manifest.version')];
        }
        if (($m['id'] ?? null) !== $folder) {
            return ['id', Words::say('plugins.folder.same', ['folder' => $folder])];
        }
        foreach (['name' => true, 'description' => false] as $key => $needed) {
            if (($needed || array_key_exists($key, $m)) && is_string($m[$key] ?? null) && ($problem = self::wordsProblem($m[$key])) !== null) {
                return [$key, $problem];
            }
        }
        if (!self::oneLine($m['name'] ?? null, self::MAX_NAME)) {
            return ['name', Words::say('plugins.manifest.one-line', ['max' => self::MAX_NAME])];
        }
        if (array_key_exists('description', $m) && !self::oneLine($m['description'], self::MAX_DESCRIPTION)) {
            return ['description', Words::say('plugins.manifest.one-line', ['max' => self::MAX_DESCRIPTION])];
        }
        if (array_key_exists('pluginVersion', $m) && (!is_string($m['pluginVersion']) || preg_match(self::VERSION, $m['pluginVersion']) !== 1)) {
            return ['pluginVersion', Words::say('plugins.manifest.plugin-version')];
        }
        $asked = $m['permissions'] ?? null;
        if (!is_array($asked) || !array_is_list($asked) || count(array_unique($asked, SORT_REGULAR)) !== count($asked)) {
            return ['permissions', Words::say('plugins.manifest.permissions')];
        }
        foreach ($asked as $i => $right) {
            if (!is_string($right) || !array_key_exists($right, self::RIGHTS)) {
                return ["permissions[{$i}]", Words::say('plugins.manifest.one-of', ['list' => implode(Words::say('plugins.list.separator'), array_keys(self::RIGHTS))])];
            }
        }
        if (!array_key_exists('types', $m) && !array_key_exists('scripts', $m) && !array_key_exists('parts', $m) && !array_key_exists('rules', $m) && !array_key_exists('styles', $m) && !array_key_exists('displays', $m) && !array_key_exists('adminUi', $m)) {
            return ['types', Words::say('plugins.manifest.nothing')];
        }
        if (array_key_exists('adminUi', $m) && ($problem = self::checkAdminUi($m['adminUi'], array_key_exists('types', $m))) !== null) {
            return $problem;
        }
        if (array_key_exists('styles', $m)) {
            $styles = $m['styles'];
            if (!is_array($styles) || !array_is_list($styles) || $styles === [] || count($styles) > self::MAX_STYLES) {
                return ['styles', Words::say('plugins.styles.count', ['max' => self::MAX_STYLES])];
            }
            $files = [];
            foreach ($styles as $i => $style) {
                if (!is_array($style) || array_is_list($style)) {
                    return ["styles[{$i}]", Words::say('plugins.manifest.braces')];
                }
                foreach (array_keys($style) as $k) {
                    if ($k !== 'file') {
                        return ["styles[{$i}].{$k}", Words::say('plugins.manifest.unknown')];
                    }
                }
                $file = $style['file'] ?? null;
                if (!is_string($file) || preg_match(self::STYLE_FILE, $file) !== 1) {
                    return ["styles[{$i}].file", Words::say('plugins.styles.name')];
                }
                if (in_array($file, $files, true)) {
                    return ["styles[{$i}].file", Words::say('plugins.manifest.twice', ['name' => $file])];
                }
                $files[] = $file;
            }
        }
        if (array_key_exists('types', $m)) {
            try {
                // Its refs point to its own types only, naming no plugin (data.md §9.15).
                Data::fromDeclaration(['version' => 1, 'types' => $m['types']], ofPlugin: true);
            } catch (DataError $e) {
                return [$e->key, $e->getMessage()];
            }
            // The labels of its types and their fields (and their translations), said before it is approved,
            // are words of the plugin's too (the second review of ⑤b, 低-b). types.json is as it was.
            foreach ($m['types'] as $i => $t) {
                $words = ["types[{$i}].label" => $t['label']];
                foreach ($t['fields'] as $j => $f) {
                    $words["types[{$i}].fields[{$j}].label"] = $f['label'];
                }
                foreach ($t['i18n'] ?? [] as $lang => $w) {
                    if (isset($w['label'])) {
                        $words["types[{$i}].i18n.{$lang}.label"] = $w['label'];
                    }
                    foreach ($w['fields'] ?? [] as $name => $fw) {
                        if (isset($fw['label'])) {
                            $words["types[{$i}].i18n.{$lang}.fields.{$name}.label"] = $fw['label'];
                        }
                    }
                }
                foreach ($words as $at => $word) {
                    if (is_string($word) && ($bad = self::wordsProblem($word)) !== null) {
                        return [$at, $bad];
                    }
                }
            }
        }
        if (array_key_exists('scripts', $m)) {
            $scripts = $m['scripts'];
            if (!is_array($scripts) || !array_is_list($scripts) || $scripts === [] || count($scripts) > self::MAX_SCRIPTS) {
                return ['scripts', Words::say('plugins.scripts.count', ['max' => self::MAX_SCRIPTS])];
            }
            $files = [];
            foreach ($scripts as $i => $script) {
                if (!is_array($script) || array_is_list($script)) {
                    return ["scripts[{$i}]", Words::say('plugins.manifest.braces')];
                }
                foreach (array_keys($script) as $k) {
                    if ($k !== 'file' && $k !== 'on') {
                        return ["scripts[{$i}].{$k}", Words::say('plugins.manifest.unknown')];
                    }
                }
                $file = $script['file'] ?? null;
                if (!is_string($file) || preg_match(self::SCRIPT_FILE, $file) !== 1) {
                    return ["scripts[{$i}].file", Words::say('plugins.scripts.name')];
                }
                if (in_array($file, $files, true)) {
                    return ["scripts[{$i}].file", Words::say('plugins.manifest.twice', ['name' => $file])];
                }
                $files[] = $file;
                if (!in_array($script['on'] ?? null, self::SCRIPT_ON, true)) {
                    return ["scripts[{$i}].on", Words::say('plugins.scripts.on', ['list' => implode(Words::say('plugins.list.separator'), self::SCRIPT_ON)])];
                }
            }
        }
        if (array_key_exists('parts', $m) && ($problem = self::checkParts($m['parts'])) !== null) {
            return $problem;
        }
        if (array_key_exists('rules', $m) && ($problem = self::checkRules($m['rules'], $rawRules)) !== null) {
            return $problem;
        }
        if (array_key_exists('displays', $m) && ($problem = self::checkDisplays($m['displays'])) !== null) {
            return $problem;
        }
        // The rights must be exactly what the plugin uses: approving them is approving all it does. A
        // rule that tells by e-mail needs rule-mail, one that makes a draft rule-entries (§4.2).
        $actions = array_merge([], ...array_map(static fn (array $r): array => array_column($r['do'], 'action'), array_key_exists('rules', $m) ? $m['rules'] : []));
        // A script on every page asks viewer-script-all-pages besides (§8.6).
        $everywhere = array_key_exists('scripts', $m) && in_array('all', array_column($m['scripts'], 'on'), true);
        // A screen in the admin asks admin-ui; its drafts admin-ui-drafts; who may open it beside admins its
        // own right (plugin-admin-ui.md §2.4), so that opening it to more people, or fewer, is approved again.
        $ui = array_key_exists('adminUi', $m) ? $m['adminUi'] : null;
        $uiNeeds = $ui === null ? [] : array_values(array_filter(['admin-ui', ($ui['drafts'] ?? false) === true ? 'admin-ui-drafts' : null, self::ADMIN_UI_WHO[$ui['who'] ?? 'admin']]));
        $needs = array_merge(array_key_exists('types', $m) ? ['data-types'] : [], array_key_exists('scripts', $m) ? ['viewer-script'] : [], $everywhere ? ['viewer-script-all-pages'] : [], array_key_exists('parts', $m) ? ['parts'] : [],
            array_values(array_unique(array_map(static fn (string $a): string => self::RULE_RIGHTS[$a], $actions))), array_key_exists('styles', $m) ? ['styles'] : [], array_key_exists('displays', $m) ? ['displays'] : [], $uiNeeds);
        foreach ($needs as $right) {
            if (!in_array($right, $asked, true)) {
                return ['permissions', Words::say('plugins.manifest.right-missing', ['right' => $right])];
            }
        }
        foreach ($asked as $right) {
            if (!in_array($right, $needs, true)) {
                return ['permissions', Words::say('plugins.manifest.right-unused', ['right' => $right])];
            }
        }
        return null;
    }

    /**
     * A screen in the admin (plugin-admin-ui.md §2.5): {label, who?, scripts, styles?, drafts?}. One
     * screen (an object, not a list). Its label of one line, 20 letters at most, none of the words a
     * plugin may not show, and never the name of one of WGE's own screens; who one of admin, publish,
     * edit; its modules and stylesheets files of the folder itself, each once; drafts true or false, and
     * true only with types to write in (the drafts are its own types' entries).
     *
     * @return array{0: string, 1: string}|null
     */
    private static function checkAdminUi(mixed $ui, bool $types): ?array
    {
        if (!is_array($ui) || array_is_list($ui)) {
            return ['adminUi', Words::say('plugins.screen.braces')];
        }
        foreach (array_keys($ui) as $k) {
            if (!in_array($k, self::ADMIN_UI_KEYS, true)) {
                return ["adminUi.{$k}", Words::say('plugins.manifest.unknown')];
            }
        }
        $label = $ui['label'] ?? null;
        if (is_string($label) && ($problem = self::wordsProblem($label)) !== null) {
            return ['adminUi.label', $problem];
        }
        if (!self::oneLine($label, self::MAX_LABEL)) {
            return ['adminUi.label', Words::say('plugins.manifest.one-line', ['max' => self::MAX_LABEL])];
        }
        // A WGE screen's name, or one followed by a bracket as the menu's items with a count are (「セキュリ
        // ティ（要対応 1）」: screenName() makes the full-width bracket a plain one).
        $asShown = self::screenName($label);
        foreach (self::SCREEN_NAMES as $taken) {
            $name = self::screenName($taken);
            if ($asShown === $name || str_starts_with($asShown, $name . '(')) {
                return ['adminUi.label', Words::say('plugins.screen.taken')];
            }
        }
        if (array_key_exists('who', $ui) && !array_key_exists((string) (is_string($ui['who']) ? $ui['who'] : ''), self::ADMIN_UI_WHO)) {
            return ['adminUi.who', Words::say('plugins.manifest.one-of', ['list' => implode(Words::say('plugins.list.separator'), array_keys(self::ADMIN_UI_WHO))])];
        }
        $scripts = $ui['scripts'] ?? null;
        if (!is_array($scripts) || !array_is_list($scripts) || $scripts === [] || count($scripts) > self::ADMIN_UI_MAX_SCRIPTS) {
            return ['adminUi.scripts', Words::say('plugins.scripts.count', ['max' => self::ADMIN_UI_MAX_SCRIPTS])];
        }
        $styles = $ui['styles'] ?? [];
        if (!is_array($styles) || !array_is_list($styles) || count($styles) > self::ADMIN_UI_MAX_STYLES) {
            return ['adminUi.styles', Words::say('plugins.screen.styles', ['max' => self::ADMIN_UI_MAX_STYLES])];
        }
        foreach (['scripts' => [$scripts, self::ADMIN_UI_SCRIPT, 'plugins.screen.module'], 'styles' => [$styles, self::STYLE_FILE, 'plugins.styles.name']] as $key => [$files, $pattern, $word]) {
            $seen = [];
            foreach ($files as $i => $file) {
                if (!is_string($file) || preg_match($pattern, $file) !== 1) {
                    return ["adminUi.{$key}[{$i}]", Words::say($word)];
                }
                if (in_array($file, $seen, true)) {
                    return ["adminUi.{$key}[{$i}]", Words::say('plugins.manifest.twice', ['name' => $file])];
                }
                $seen[] = $file;
            }
        }
        if (array_key_exists('drafts', $ui) && !is_bool($ui['drafts'])) {
            return ['adminUi.drafts', Words::say('plugins.manifest.true-false')];
        }
        if (($ui['drafts'] ?? false) === true && !$types) {
            return ['adminUi.drafts', Words::say('plugins.screen.no-types')];
        }
        return null;
    }

    /**
     * The parts' list in plugin.json (nocode-plugins.md §4.2): 1–20, each {name, label, file, slots?}:
     * a name a source may name in <Part name> that a part the site's people make could take too (no
     * header, footer nor the templates' kept names), once; a label of one line; a .wge of the folder
     * itself; the slots' names and labels, each name once.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function checkParts(mixed $parts): ?array
    {
        if (!is_array($parts) || !array_is_list($parts) || $parts === [] || count($parts) > self::MAX_PARTS) {
            return ['parts', Words::say('plugins.parts.count', ['max' => self::MAX_PARTS])];
        }
        $names = [];
        foreach ($parts as $i => $part) {
            if (!is_array($part) || array_is_list($part)) {
                return ["parts[{$i}]", Words::say('plugins.manifest.braces')];
            }
            foreach (array_keys($part) as $k) {
                if (!in_array($k, ['name', 'label', 'file', 'slots'], true)) {
                    return ["parts[{$i}].{$k}", Words::say('plugins.manifest.unknown')];
                }
            }
            $name = $part['name'] ?? null;
            if (!is_string($name) || !Site::isUserPart(Site::PART_PREFIX . $name)) {
                return ["parts[{$i}].name", Words::say('plugins.parts.name')];
            }
            if (isset($names[$name])) {
                return ["parts[{$i}].name", Words::say('plugins.manifest.twice', ['name' => $name])];
            }
            $names[$name] = true;
            if (!self::oneLine($part['label'] ?? null, self::MAX_PART_LABEL)) {
                return ["parts[{$i}].label", Words::say('plugins.manifest.one-line', ['max' => self::MAX_PART_LABEL])];
            }
            if (!is_string($part['file'] ?? null) || preg_match(self::PART_FILE, $part['file']) !== 1) {
                return ["parts[{$i}].file", Words::say('plugins.parts.file')];
            }
            $slots = $part['slots'] ?? [];
            if (!is_array($slots) || !array_is_list($slots) || count($slots) > self::MAX_SLOTS) {
                return ["parts[{$i}].slots", Words::say('plugins.parts.slot-count', ['max' => self::MAX_SLOTS])];
            }
            $seen = [];
            foreach ($slots as $j => $slot) {
                if (!is_array($slot) || array_is_list($slot) || array_diff(array_keys($slot), ['name', 'label']) !== []) {
                    return ["parts[{$i}].slots[{$j}]", Words::say('plugins.parts.slot-form')];
                }
                $slotName = $slot['name'] ?? null;
                if (!is_string($slotName) || strlen($slotName) > SourceFormat::MAX_IDENT || preg_match(SourceFormat::IDENT, $slotName) !== 1) {
                    return ["parts[{$i}].slots[{$j}].name", Words::say('plugins.manifest.name')];
                }
                if (isset($seen[$slotName])) {
                    return ["parts[{$i}].slots[{$j}].name", Words::say('plugins.manifest.twice', ['name' => $slotName])];
                }
                $seen[$slotName] = true;
                if (!self::oneLine($slot['label'] ?? null, self::MAX_PART_LABEL)) {
                    return ["parts[{$i}].slots[{$j}].label", Words::say('plugins.manifest.one-line', ['max' => self::MAX_PART_LABEL])];
                }
            }
        }
        return null;
    }

    /**
     * The displays' list in plugin.json (display-templates.md §2.1): 1–20, each {name, label, type, file,
     * fields}: a name a list names in display="…" (an ident), once in the plugin (across plugins, the one
     * on first keeps it: resolve()); a label of one line; the id of the data type it writes (its form
     * only: whether the type has the fields is checked with its definition, readParts(), and when a list
     * uses it); a .wge of the folder itself; each slot's name (an ident) and the field it takes (a field's
     * name), 50 at most. Whether the slots are exactly those the definition marks is readParts()'s.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function checkDisplays(mixed $displays): ?array
    {
        if (!is_array($displays) || !array_is_list($displays) || $displays === [] || count($displays) > self::MAX_DISPLAYS) {
            return ['displays', Words::say('plugins.displays.count', ['max' => self::MAX_DISPLAYS])];
        }
        $names = [];
        foreach ($displays as $i => $display) {
            if (!is_array($display) || array_is_list($display)) {
                return ["displays[{$i}]", Words::say('plugins.manifest.braces')];
            }
            foreach (array_keys($display) as $k) {
                if (!in_array($k, self::DISPLAY_KEYS, true)) {
                    return ["displays[{$i}].{$k}", Words::say('plugins.manifest.unknown')];
                }
            }
            $name = $display['name'] ?? null;
            if (!is_string($name) || strlen($name) > SourceFormat::MAX_IDENT || preg_match(SourceFormat::IDENT, $name) !== 1) {
                return ["displays[{$i}].name", Words::say('plugins.manifest.name')];
            }
            if (isset($names[$name])) {
                return ["displays[{$i}].name", Words::say('plugins.manifest.twice', ['name' => $name])];
            }
            $names[$name] = true;
            if (!self::oneLine($display['label'] ?? null, self::MAX_PART_LABEL)) {
                return ["displays[{$i}].label", Words::say('plugins.manifest.one-line', ['max' => self::MAX_PART_LABEL])];
            }
            if (!is_string($display['type'] ?? null) || preg_match(Data::TYPE_ID, $display['type']) !== 1) {
                return ["displays[{$i}].type", Words::say('plugins.displays.type')];
            }
            if (!is_string($display['file'] ?? null) || preg_match(self::PART_FILE, $display['file']) !== 1) {
                return ["displays[{$i}].file", Words::say('plugins.parts.file')];
            }
            // An object of slot => field ({} decodes as []); a slot as a source's (an ident), a field as a type's.
            $fields = $display['fields'] ?? null;
            $shaped = is_array($fields) && ($fields === [] || !array_is_list($fields)) && count($fields) <= self::MAX_SLOTS;
            foreach ($shaped ? $fields : [] as $slot => $field) {
                $shaped = $shaped && is_string($slot) && strlen($slot) <= SourceFormat::MAX_IDENT && preg_match(SourceFormat::IDENT, $slot) === 1 && is_string($field) && preg_match(Data::FIELD_NAME, $field) === 1;
            }
            if (!$shaped) {
                return ["displays[{$i}].fields", Words::say('plugins.displays.fields', ['max' => self::MAX_SLOTS])];
            }
        }
        return null;
    }

    /**
     * The rules in plugin.json (nocode-plugins.md §5.9): 1–10, each by the very rules of rules.json
     * (FormRules::checkEach, the cases of fixtures/rules.json), at the same places ("rules[0].do[1]…").
     * $raw is the list decoded as objects ({} told from []); without it, the arrays of a manifest made in
     * code are read so. Where FormRules is not loaded (behind a front) none is ever checked here: one
     * with rules is refused before (decode()), and this refuses it too rather than stop.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function checkRules(mixed $rules, mixed $raw): ?array
    {
        if ($raw === null) {
            $json = json_encode($rules, JSON_UNESCAPED_UNICODE);
            $raw = $json === false ? null : json_decode($json, false, 64);
        }
        if (!is_array($raw) || !is_array($rules) || !array_is_list($rules) || $raw === [] || count($raw) > self::MAX_RULES) {
            return ['rules', Words::say('plugins.rules.count', ['max' => self::MAX_RULES])];
        }
        if (!class_exists(FormRules::class, false)) {
            return ['rules', Words::say(self::NO_RULES_HERE)];
        }
        $problem = FormRules::checkEach($raw, 'rules');
        if ($problem !== null) {
            return [$problem['at'], $problem['message']];
        }
        // The words of the rules an admin reads before approving them: never one that can pass for other
        // words (the review of ⑤b, 低-1). Only here: rules.json, written by the site's own admins, is as it was.
        foreach ($raw as $i => $rule) {
            $words = ["rules[{$i}].label" => $rule->label];
            foreach (['all', 'any'] as $how) {
                foreach (isset($rule->if) && is_array($rule->if->{$how} ?? null) ? $rule->if->{$how} : [] as $j => $c) {
                    if (isset($c->value)) {
                        $words["rules[{$i}].if.{$how}[{$j}].value"] = $c->value;
                    }
                }
            }
            foreach ($rule->do as $k => $action) {
                if (isset($action->subject)) {
                    $words["rules[{$i}].do[{$k}].subject"] = $action->subject;
                }
            }
            foreach ($words as $at => $word) {
                if (($bad = self::wordsProblem((string) $word)) !== null) {
                    return [$at, $bad];
                }
            }
        }
        return null;
    }

    /**
     * A screen's name as it reads (plugin-admin-ui.md §9.2), to tell a label that reads as one of WGE's
     * screens (SCREEN_NAMES): its widths made one (half-width kana and their sound marks, full-width
     * letters, digits and signs: mbstring's, which every server WGE runs on has, so a plugin is taken or
     * refused alike everywhere, intl or not), every space and blank taken out wherever it is (U+2800
     * too; the invisible ones wordsProblem refuses before), its letters in one case. Letters of other
     * scripts that look the same, and kana that differ (ユ and ュ, a long sound mark), are not made one.
     */
    public static function screenName(string $s): string
    {
        $s = mb_convert_kana($s, 'KVas', 'UTF-8');
        return mb_strtolower((string) preg_replace('/[\s\p{Z}\x{2800}]+/u', '', $s), 'UTF-8');
    }

    /**
     * What is wrong with words a plugin shows before it is approved (SPOOF, HIDDEN), or null: a character
     * that turns or hides the words around it, one that shows nothing, or no character to see at all (a
     * letter, a digit, a punctuation mark or a symbol other than the braille blank; the second review of
     * ⑤b, 低-a: spaces, combining marks, enclosing marks alone are none). The names to show of the parts
     * people make hold to it too (Api::partLabelOk; the review of E3b, L-1).
     */
    public static function wordsProblem(string $s): ?string
    {
        if (preg_match(self::SPOOF, $s) === 1) {
            return Words::say('plugins.words.direction');
        }
        if (preg_match(self::HIDDEN, $s) === 1) {
            return Words::say('plugins.words.hidden');
        }
        if (preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', str_replace("\u{2800}", '', $s)) !== 1) {
            return Words::say('plugins.words.none');
        }
        return null;
    }

    /**
     * Reads the parts a checked manifest names, through $read (a file of the plugin's folder by its
     * name, "card.wge" or "media/<name>": its bytes, null when it is not there, false when it is
     * larger than a picture may be): the one check for a plugin read from its folder and for one
     * checked before it is added from a zip (PluginFiles), so the two never differ. Each definition
     * must read (the parser), keep a definition's rules (Parts::definitionProblem, nocode-plugins.md
     * §2.4), and mark exactly the slots plugin.json names; each picture or PDF it links to (by an
     * attribute of type url or embed, as a page shows it, never a name in a text or a comment) must
     * be in its media/, named by its own SHA-256 and of the kind its name says, as Api keeps those
     * sent from the editor. Mistakes say the file, the line and the column. And the displays the
     * manifest names (display-templates.md §2.1), read the same way, given apart (the third).
     *
     * @param array<string, mixed> $manifest as check() passed it
     * @param \Closure(string): (string|false|null) $read
     * @return array{0: ?array{0: string, 1: string}, 1: array<string, array{name: string, label: string, slots: list<array{name: string, label: string}>, file: string, source: string, media: array<string, string>}>, 2: array<string, array{name: string, label: string, type: string, fields: array<string, string>, file: string, source: string, media: array<string, true>, external: list<string>}>}
     */
    public static function readParts(array $manifest, \Closure $read, SourceFormat $format): array
    {
        $out = [];
        $parts = new Parts($format);
        $links = self::linkAttributes($format);
        $media = [];
        foreach ($manifest['parts'] ?? [] as $i => $part) {
            $file = $part['file'];
            $where = "parts[{$i}].file";
            $bytes = $read($file);
            if ($bytes === null) {
                return [[$where, Words::say('plugins.file.missing', ['file' => $file])], [], []];
            }
            if ($bytes === false || strlen($bytes) > self::MAX_PART_BYTES) {
                return [[$where, Words::say('plugins.definition.size', ['file' => $file, 'size' => '256 KB'])], [], []];
            }
            if (!mb_check_encoding($bytes, 'UTF-8')) {
                return [[$where, Words::say('plugins.definition.utf-8', ['file' => $file])], [], []];
            }
            try {
                $doc = $format->parse($bytes);
            } catch (SourceError $e) {
                return [[$where, self::definitionProblem($file, $e->sourceLine, $e->sourceColumn, (string) preg_replace('/^\S+ \(\d+:\d+\) /', '', $e->getMessage()))], [], []];
            }
            $problem = $parts->definitionProblem($doc);
            if ($problem !== null) {
                return [[$where, self::definitionProblem($file, $problem['line'], $problem['column'], $problem['message'])], [], []];
            }
            // The slots plugin.json names are exactly those the definition marks: none missing, none more.
            $marked = [];
            self::slotsIn($doc->children, $marked);
            $named = array_column($part['slots'] ?? [], 'name');
            $sortedMarked = $marked;
            $sortedNamed = $named;
            sort($sortedMarked, SORT_STRING);
            sort($sortedNamed, SORT_STRING);
            if ($sortedMarked !== $sortedNamed) {
                return [["parts[{$i}].slots", $marked === [] ? Words::say('plugins.parts.slots-none', ['file' => $file]) : Words::say('plugins.parts.slots-marked', ['file' => $file, 'list' => implode(Words::say('plugins.list.separator'), $marked)])], [], []];
            }
            $used = [];
            self::linksIn($doc, $links, $used);
            foreach (array_keys($used) as $name) {
                $name = (string) $name;
                if (!isset($media[$name])) {
                    if (count($media) >= self::MAX_MEDIA) {
                        return [[$where, Words::say('plugins.parts.media-count', ['max' => self::MAX_MEDIA])], [], []];
                    }
                    $problem = self::mediaProblem($name, $read('media/' . $name));
                    if ($problem !== null) {
                        return [[$where, Words::say('plugins.media.at', ['file' => $file, 'name' => $name, 'problem' => $problem])], [], []];
                    }
                    $media[$name] = true;
                }
            }
            $out[$part['name']] = [
                'name' => $part['name'],
                'label' => $part['label'],
                'slots' => array_map(static fn (array $s): array => ['name' => $s['name'], 'label' => $s['label']], $part['slots'] ?? []),
                'file' => $file,
                'source' => $bytes,
                'media' => array_fill_keys(array_map('strval', array_keys($used)), true),
                'external' => self::externalIn($doc, $format),
            ];
        }
        // The displays (display-templates.md §2, §6): read as the parts are, each held to a display's rules
        // (Displays::displayProblem: the parts allowed, no picture from another site, its slots exactly
        // those "fields" names), against the plugin's own type when it writes one of its own (§2.3);
        // their pictures counted with the parts'.
        $displays = [];
        $check = new Displays($format);
        $own = array_column($manifest['types'] ?? [], null, 'id');
        foreach ($manifest['displays'] ?? [] as $i => $display) {
            $file = $display['file'];
            $where = "displays[{$i}].file";
            $bytes = $read($file);
            if ($bytes === null) {
                return [[$where, Words::say('plugins.file.missing', ['file' => $file])], [], []];
            }
            if ($bytes === false || strlen($bytes) > self::MAX_PART_BYTES) {
                return [[$where, Words::say('plugins.definition.size', ['file' => $file, 'size' => '256 KB'])], [], []];
            }
            if (!mb_check_encoding($bytes, 'UTF-8')) {
                return [[$where, Words::say('plugins.definition.utf-8', ['file' => $file])], [], []];
            }
            try {
                $doc = $format->parse($bytes);
            } catch (SourceError $e) {
                return [[$where, self::definitionProblem($file, $e->sourceLine, $e->sourceColumn, (string) preg_replace('/^\S+ \(\d+:\d+\) /', '', $e->getMessage()))], [], []];
            }
            $declaration = isset($own[$display['type']]) ? array_column($own[$display['type']]['fields'], null, 'name') : null;
            $problem = $check->displayProblem($doc, $display['fields'], $declaration);
            if ($problem !== null) {
                $key = str_starts_with($problem['code'], 'display-field') ? "displays[{$i}].fields" : $where;
                return [[$key, self::definitionProblem($file, $problem['line'], $problem['column'], $problem['message'])], [], []];
            }
            $used = [];
            self::linksIn($doc, $links, $used);
            foreach (array_keys($used) as $name) {
                $name = (string) $name;
                if (!isset($media[$name])) {
                    if (count($media) >= self::MAX_MEDIA) {
                        return [[$where, Words::say('plugins.displays.media-count', ['max' => self::MAX_MEDIA])], [], []];
                    }
                    $problem = self::mediaProblem($name, $read('media/' . $name));
                    if ($problem !== null) {
                        return [[$where, Words::say('plugins.media.at', ['file' => $file, 'name' => $name, 'problem' => $problem])], [], []];
                    }
                    $media[$name] = true;
                }
            }
            $displays[$display['name']] = [
                'name' => $display['name'],
                'label' => $display['label'],
                'type' => $display['type'],
                'fields' => $display['fields'],
                'file' => $file,
                'source' => $bytes,
                'media' => array_fill_keys(array_map('strval', array_keys($used)), true),
                'external' => self::externalIn($doc, $format),
            ];
        }
        return [null, $out, $displays];
    }

    /** What is wrong with a definition, where in it when that is known: the parser's words, and the definitions' rules', as they say it. */
    private static function definitionProblem(string $file, ?int $line, ?int $column, string $problem): string
    {
        return $line === null ? Words::say('plugins.definition.problem', ['file' => $file, 'problem' => $problem])
            : Words::say('plugins.definition.at', ['file' => $file, 'line' => $line, 'column' => $column, 'problem' => $problem]);
    }

    /**
     * The hosts of other sites a definition shows or links to (the review of 2026-12-11): the values of
     * the attributes of type url or embed that are http(s) or protocol-relative addresses, and those an
     * Html block keeps once sanitized as a page writes it (img src, a href, cite). Said before a plugin
     * is added; only plain host names (ASCII), each once, sorted.
     *
     * @return list<string>
     */
    public static function externalIn(Document $doc, SourceFormat $format): array
    {
        $schema = $format->schema();
        $attrs = [];
        $sanitizers = [];
        foreach ($schema['components'] ?? [] as $c) {
            foreach ($c['attributes'] ?? [] as $a) {
                if (in_array($a['type'] ?? null, ['url', 'embed'], true)) {
                    $attrs[$c['name']][] = $a['name'];
                }
            }
            if (($c['kind'] ?? null) === 'raw' && isset($c['sanitize'])) {
                $sanitizers[$c['name']] = new \WebGenEngine\Source\HtmlSanitizer($c['sanitize'], $schema['urlSchemes'] ?? []);
            }
        }
        $hosts = [];
        $note = static function (string $url) use (&$hosts): void {
            $host = self::hostOf($url);
            if ($host !== null) {
                $hosts[$host] = true;
            }
        };
        $walk = static function (array $list) use (&$walk, $attrs, $sanitizers, $note): void {
            foreach ($list as $n) {
                if (!$n instanceof Node) {
                    continue;
                }
                foreach ($attrs[$n->type] ?? [] as $a) {
                    if (is_string($n->props[$a] ?? null)) {
                        $note($n->props[$a]);
                    }
                }
                if (isset($sanitizers[$n->type]) && is_string($n->raw ?? null)) {
                    preg_match_all('/\s(?:src|href|cite)="([^"]*)"/', $sanitizers[$n->type]->sanitize($n->raw), $m);
                    foreach ($m[1] as $url) {
                        $note(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    }
                }
                if ($n->children !== null) {
                    $walk($n->children);
                }
            }
        };
        $walk($doc->children);
        $out = array_map('strval', array_keys($hosts));
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * The host of another site a browser goes to for $url, read as a browser reads it (the URL
     * standard): tabs and line breaks dropped, "\" as "/", any number of slashes after "http(s):",
     * two or more on their own ("//", "///", "/\", "\\\"…: a browser skips them all before the host;
     * the review of 2026-12-11); the user's part up to the last "@" and the port left out,
     * percent-escapes decoded. An ASCII name (or [IPv6]) as it is; one that cannot be shown so (an
     * IDN's own letters, a name a look-alike could hide in, one of dots only) as "?" and a hash of it,
     * counted apart (PluginFiles::externalOf). Null: not another site's. A number for an IPv4 address
     * (0x7f.1) is said as written. fixtures/external-hosts.json has the cases, with how a browser reads them.
     */
    public static function hostOf(string $url): ?string
    {
        $url = str_replace(["\t", "\n", "\r"], '', trim($url, "\x00..\x20"));
        if (preg_match('#^(?:https?:[/\\\\]*|[/\\\\]{2,})([^/\\\\?\#]*)#i', $url, $m) !== 1) {
            return null;
        }
        $at = strrpos($m[1], '@');
        $host = $at === false ? $m[1] : substr($m[1], $at + 1);
        if (preg_match('/^\[[0-9a-f:.]+\](?::\d*)?$/iD', $host) === 1) {
            return strtolower(substr($host, 0, (int) strpos($host, ']') + 1));
        }
        $written = strtolower(rawurldecode((string) preg_replace('/:\d*$/D', '', $host)));
        if ($written === '') {
            return null;
        }
        // Never shown, only counted: kept by a hash of the name (any bytes, one entry for one name).
        $host = rtrim($written, '.');
        return preg_match('/^[a-z0-9.-]{1,253}$/D', $host) === 1 ? $host : '?' . substr(hash('sha256', $written), 0, 16);
    }

    /** The name of what was checked when a plugin was added from the screen, beside its files: never one a zip writes. */
    public const CHECKED = '.checked.json';

    /**
     * What was checked of a plugin when it was added (PluginFiles), kept beside its files as CHECKED:
     * plugin.json's hash and, for each part, its definition's hash, size and time, the pictures it
     * links to and the other sites it shows. $parts as readParts() gave them, written in $folder. Its
     * displays (readParts()'s third) the same way, under "displays", only when it has any: the record of
     * one without is as it was.
     */
    public static function checkedRecord(string $text, array $parts, string $folder, array $displays = []): string
    {
        $out = ['version' => 1, 'manifest' => hash('sha256', $text), 'parts' => []];
        $entry = static function (array $part) use ($folder): array {
            clearstatcache(true, $folder . '/' . $part['file']);
            return [
                'file' => $part['file'],
                'sha256' => hash('sha256', $part['source']),
                'bytes' => strlen($part['source']),
                'mtime' => (int) filemtime($folder . '/' . $part['file']),
                'media' => array_map('strval', array_keys($part['media'])),
                'external' => $part['external'] ?? [],
            ];
        };
        foreach ($parts as $name => $part) {
            $out['parts'][$name] = $entry($part);
        }
        foreach ($displays as $name => $display) {
            $out['displays'][$name] = $entry($display);
        }
        return json_encode($out, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * A plugin added from the screen as it was checked when it was added, without reading its
     * definitions or its pictures again (the review of 2026-12-11, medium): its record is there, says
     * this plugin.json, names its parts and their files, and each file is of the size and time it says.
     * Null when it does not (a folder put by hand, a file changed): it is read whole then. A definition is
     * still checked against its hash when it is used (partSource). Its displays the same way, from the
     * record's "displays" (none in a record of one without). [parts, displays], or null.
     *
     * @param array<string, mixed> $manifest
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>}|null
     */
    private static function checkedParts(string $folder, string $text, array $manifest): ?array
    {
        $file = $folder . '/' . self::CHECKED;
        if (is_link($file) || !is_file($file) || filesize($file) > self::MAX_MANIFEST * 4) {
            return null;
        }
        $record = json_decode((string) @file_get_contents($file), true);
        if (!is_array($record) || ($record['version'] ?? null) !== 1 || !is_string($record['manifest'] ?? null) || !hash_equals($record['manifest'], hash('sha256', $text)) || !is_array($record['parts'] ?? null)
            || !is_array($record['displays'] ?? [])) {
            return null;
        }
        // Each as it was checked: its file of the size and time kept, its hash, pictures and other sites.
        $kept = static function (array $kept, string $name) use ($folder): ?array {
            $path = $folder . '/' . $name;
            if (($kept['file'] ?? null) !== $name || !is_string($kept['sha256'] ?? null) || !is_array($kept['media'] ?? null) || !is_array($kept['external'] ?? null)
                || is_link($path) || !is_file($path) || filesize($path) !== ($kept['bytes'] ?? null) || filemtime($path) !== ($kept['mtime'] ?? null)) {
                return null;
            }
            $media = array_values(array_filter($kept['media'], static fn (mixed $m): bool => is_string($m) && preg_match(self::MEDIA_FILE, $m) === 1));
            return [
                'file' => $name,
                'path' => $path,
                'sha256' => $kept['sha256'],
                'media' => array_fill_keys($media, true),
                'external' => array_values(array_filter($kept['external'], 'is_string')),
            ];
        };
        $out = [];
        foreach ($manifest['parts'] ?? [] as $part) {
            $one = is_array($record['parts'][$part['name']] ?? null) ? $kept($record['parts'][$part['name']], $part['file']) : null;
            if ($one === null) {
                return null;
            }
            $out[$part['name']] = [
                'name' => $part['name'],
                'label' => $part['label'],
                'slots' => array_map(static fn (array $s): array => ['name' => $s['name'], 'label' => $s['label']], $part['slots'] ?? []),
            ] + $one;
        }
        $displays = [];
        foreach ($manifest['displays'] ?? [] as $display) {
            $one = is_array($record['displays'][$display['name']] ?? null) ? $kept($record['displays'][$display['name']], $display['file']) : null;
            if ($one === null) {
                return null;
            }
            $displays[$display['name']] = ['name' => $display['name'], 'label' => $display['label'], 'type' => $display['type'], 'fields' => $display['fields']] + $one;
        }
        return count($out) === count($record['parts']) && count($displays) === count($record['displays'] ?? []) ? [$out, $displays] : null;
    }

    /** Parts as readParts() gave them, without their sources (read when used, partSource), in $folder. @return array<string, array<string, mixed>> */
    public static function withoutSources(array $parts, string $folder): array
    {
        foreach ($parts as $name => $part) {
            $parts[$name] = ['path' => $folder . '/' . $part['file'], 'sha256' => hash('sha256', $part['source'])] + array_diff_key($part, ['source' => true]);
        }
        return $parts;
    }

    /**
     * A part's definition when it is used (a page written or published with it, the editor's list):
     * read from its file, and used only when its bytes are those checked (their hash). Null otherwise,
     * as for a part that is not there.
     *
     * @param array<string, mixed> $part as resolve() gives it
     */
    public static function partSource(array $part): ?string
    {
        $path = $part['path'] ?? null;
        if (!is_string($path) || !is_string($part['sha256'] ?? null) || is_link($path) || !is_file($path) || filesize($path) > self::MAX_PART_BYTES) {
            return null;
        }
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || !hash_equals($part['sha256'], hash('sha256', $bytes))) {
            error_log('wge: the part ' . ($part['name'] ?? '') . ' of the plugin ' . ($part['plugin'] ?? '') . ' is not as it was checked; not used');
            return null;
        }
        return $bytes;
    }

    /** What is wrong with a picture or PDF of a plugin's media/ named $name, or null (as Api::saveMedia keeps them). */
    public static function mediaProblem(string $name, string|false|null $bytes): ?string
    {
        if ($bytes === null) {
            return Words::say('plugins.media.missing');
        }
        if ($bytes === false || strlen($bytes) > Api::MAX_IMAGE || $bytes === '') {
            return Words::say('plugins.media.size');
        }
        $ext = substr($name, 17);
        $kind = $ext === 'pdf' ? Api::documentType($bytes) : Api::imageType($bytes);
        // A WebP Api::imageType no longer takes (made firm in D15, media.md §10.2 の 7): said as such,
        // so a plugin made before says why it stopped reading.
        if ($ext === 'webp' && $kind === null && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return Words::say('plugins.media.webp');
        }
        if ($kind !== $ext) {
            return Words::say('plugins.media.kind');
        }
        if (substr(hash('sha256', $bytes), 0, 16) !== substr($name, 0, 16)) {
            return Words::say('plugins.media.hash');
        }
        // As an upload is held to (Api::headProblem): put in the site's media/ as one, so refused here
        // first, not when it is put (the review of #260, low 2).
        $head = $ext === 'pdf' ? null : Api::headProblem($bytes, $ext);
        if ($head === 'too-many-pixels') {
            return Words::say('plugins.media.pixels');
        }
        if ($head !== null) {
            return Words::say('plugins.media.head');
        }
        return null;
    }

    /**
     * The reader of a plugin's folder for readParts(): only its own plain files (a part's .wge at its
     * top, a picture in its media/), never a link nor what one points to, at most a picture's bytes.
     *
     * @return \Closure(string): (string|false|null)
     */
    private static function folderReader(string $folder): \Closure
    {
        return static function (string $name) use ($folder): string|false|null {
            if (preg_match(self::PART_FILE, $name) !== 1 && (!str_starts_with($name, 'media/') || preg_match(self::MEDIA_FILE, substr($name, 6)) !== 1)) {
                return null;
            }
            if (str_starts_with($name, 'media/') && (is_link($folder . '/media') || !is_dir($folder . '/media'))) {
                return null;
            }
            $path = $folder . '/' . $name;
            if (is_link($path) || !is_file($path)) {
                return null;
            }
            if (filesize($path) > Api::MAX_IMAGE) {
                return false;
            }
            $bytes = @file_get_contents($path);
            return $bytes === false ? null : $bytes;
        };
    }

    /**
     * The attributes that link to a file as a page shows them (site-export.md §4.3, as SiteSource
     * reads them): those of type url or embed, a caption's link only when the caption has words.
     *
     * @return array<string, array<string, ?string>> component => attribute => the attribute whose words make it a link (null: none)
     */
    private static function linkAttributes(SourceFormat $format): array
    {
        $out = [];
        foreach ($format->schema()['components'] ?? [] as $component) {
            $caption = $component['render']['caption'] ?? null;
            foreach ($component['attributes'] ?? [] as $attribute) {
                if (in_array($attribute['type'] ?? null, ['url', 'embed'], true)) {
                    $out[$component['name']][$attribute['name']] = is_array($caption) && ($caption['href'] ?? null) === $attribute['name'] ? (string) $caption['attr'] : null;
                }
            }
        }
        return $out;
    }

    /**
     * The pictures and PDFs $node and those in it link to (../media/<name>, the whole value).
     *
     * @param array<string, array<string, ?string>> $links
     * @param array<string, true> $names added to
     */
    private static function linksIn(Node|Document $node, array $links, array &$names): void
    {
        if ($node instanceof Node) {
            foreach ($links[$node->type] ?? [] as $attribute => $wordsIn) {
                if ($wordsIn !== null && (!is_string($node->props[$wordsIn] ?? null) || $node->props[$wordsIn] === '')) {
                    continue;
                }
                if (is_string($node->props[$attribute] ?? null) && preg_match(self::MEDIA_REF, $node->props[$attribute], $m) === 1) {
                    $names[$m[1]] = true;
                }
            }
        }
        foreach ($node->children ?? [] as $child) {
            self::linksIn($child, $links, $names);
        }
    }

    /**
     * The pictures and PDFs the parts and displays of the plugins that are on use (resolve()'s "parts"
     * and "displays"), each with the name Media lists them under ("plugin:<id>").
     *
     * @param array<string, mixed> $resolved resolve() as it is
     * @return array<string, list<string>>
     */
    public static function mediaInUse(array $resolved): array
    {
        return self::mediaOwners([...array_values($resolved['parts']), ...array_values($resolved['displays'] ?? [])]);
    }

    /**
     * The pictures and PDFs the parts of the plugins that are on use (resolve()'s "parts"), each with
     * the names Media lists them under ("plugin:<id>"): those are in use while the plugin is on.
     *
     * @param array<array-key, array<string, mixed>> $parts
     * @return array<string, list<string>>
     */
    public static function mediaOwners(array $parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            foreach (array_keys($part['media']) as $file) {
                $owner = 'plugin:' . $part['plugin'];
                if (!in_array($owner, $out[(string) $file] ?? [], true)) {
                    $out[(string) $file][] = $owner;
                }
            }
        }
        return $out;
    }

    /** @param list<string> $names the slots marked in $list and below, in the order of the source, added to */
    private static function slotsIn(array $list, array &$names): void
    {
        foreach ($list as $n) {
            if ($n->type === 'text' || $n->type === 'comment') {
                continue;
            }
            if (is_string($n->props['slot'] ?? null) && !in_array($n->props['slot'], $names, true)) {
                $names[] = $n->props['slot'];
            }
            if ($n->children !== null) {
                self::slotsIn($n->children, $names);
            }
        }
    }

    /**
     * The names of the parts the site's people made (part-<name> rows), those in the bin too: a
     * plugin's part of one of them clashes, so a part restored from the bin never meets one.
     *
     * @return list<string>
     */
    private function siteParts(): array
    {
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'pages'")->fetchColumn() === false) {
            return [];
        }
        $out = [];
        foreach ($this->db->query("SELECT id FROM pages WHERE substr(id, 1, 5) = 'part-'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (Site::isUserPart((string) $id)) {
                $out[] = Site::partName((string) $id);
            }
        }
        return $out;
    }

    /**
     * The order in which the plugins take names (of types and parts; the review of 2026-12-11): after
     * types.json and the site's own parts, the operator's (by id), then WGE's own, then those added
     * from the screen in the order they were approved (one not approved, or $newest, last). So the one
     * on first keeps a name, never the one whose id comes first.
     *
     * @param list<array<string, mixed>> $found
     * @param array<string, list<string>> $approved
     * @return list<array<string, mixed>>
     */
    private function claimOrder(array $found, array $approved, ?string $newest): array
    {
        $group = ['operator' => 0, 'wge' => 1, 'added' => 2];
        $at = $this->approvedAt();
        $when = static fn (array $p): int => $p['id'] === $newest || !isset($approved[$p['id']]) ? PHP_INT_MAX : ($at[$p['id']] ?? PHP_INT_MAX);
        usort($found, static function (array $a, array $b) use ($group, $when): int {
            $order = ($group[$a['from']] ?? 0) <=> ($group[$b['from']] ?? 0);
            if ($order === 0 && $a['from'] === 'added') {
                $order = $when($a) <=> $when($b);
            }
            return $order !== 0 ? $order : strcmp((string) $a['id'], (string) $b['id']);
        });
        return $found;
    }

    /**
     * Each plugin as the admin's list shows it (in the order of their ids), and the site's types:
     * those of types.json, then those of each plugin that is on, in the order of their ids. The names
     * are taken in claimOrder(): a plugin whose type has the name of one already taken is left off
     * ("clash"), and the others still count; so is one whose part has the name of the site's own part
     * (the bin's too) or of a part of a plugin before it. And the parts of the plugins that are on, by
     * name, which pages place as the site's own (§4.5), each with its definition's file and hash (the
     * bytes are read when used, partSource).
     *
     * And the rules of the plugins that are on (nocode-plugins.md §5.9), in claimOrder(): the order they
     * run in after the site's own rules.json (FormRules), so one approved later never comes before one on
     * before it. Each as declared, its actions those its approved rights allow (they are all, as check()
     * made the rights exactly what the rules do). A row lists the rules a plugin declares, on or not.
     *
     * The scripts of the plugins that are on always fit a page, MAX_PAGE_SCRIPTS at most, whichever pages
     * they are for (plugins.md §8.6.1 の 5; the review of #256, 低-1): past it, some wait to be approved
     * again, as one with new rights does ("changed", with reason "scripts-many" and why), and add nothing
     * (pastCap() says which). Tried again without them, until it fits.
     *
     * @param array<string, list<string>>|null $approved by id, in place of what is saved (to try a change first)
     * @param array<string, array<string, mixed>|null>|null $instead plugins as read, by id, in place of those read (null: none), to try one first (candidate())
     * @param string|null $newest the one approved now, after all the others (to try turning it on)
     * @return array{data: ?Data, list: list<array<string, mixed>>, scripts: list<array{plugin: string, file: string, on: string, path: string, bytes?: string}>, parts: array<string, array<string, mixed>>, rules: list<array{plugin: string, pluginName: string, rule: array<string, mixed>}>, styles: list<array{id: string, css: string}>}
     */
    public function resolve(?array $approved = null, ?array $instead = null, ?string $newest = null): array
    {
        // What is saved and read, not a change tried first: its counts are kept when it fits (keepCounts()).
        $asItIs = $approved === null && $instead === null && $newest === null;
        $approved ??= $this->approved();
        $waiting = [];
        while (true) {
            $resolved = $this->resolveWith($approved, $instead, $newest, $waiting);
            $more = $this->pastCap($resolved['scripts'], $newest);
            if ($more === []) {
                if ($asItIs && $waiting === []) {
                    $this->keepCounts($resolved['list'], $approved);
                }
                return $resolved;
            }
            $waiting += $more;
        }
    }

    /**
     * The scripts of each approval as they fit now (plugins.md §8.6.1 の 5; the second review of #256,
     * L1 and I1), written to plugin_state.scripts: each plugin on, its scripts; each approved and not on
     * (new rights, held, not read, its folder away), none. Done by resolve() whenever what is saved fits,
     * and by enable(); so "grew" is always "more than when they last fitted", and approvals from before the
     * count (NULL) are counted at the first request that reads them. Written only where a count changed
     * (resolve() runs for every request that reads), under the write lock, and only while the folders are
     * as this one read them: a request that read them before a new version never writes its counts back
     * over one that read them after. Written or not, what was resolved stands (a database that cannot be
     * written now is counted by a later request).
     *
     * @param list<array<string, mixed>> $list resolve()'s list
     * @param array<string, list<string>> $approved
     */
    private function keepCounts(array $list, array $approved): void
    {
        $rows = array_column($list, null, 'id');
        $now = [];
        foreach (array_keys($approved) as $id) {
            $id = (string) $id;
            $now[$id] = ($rows[$id]['state'] ?? null) === 'on' ? count($rows[$id]['scripts'] ?? []) : 0;
        }
        $counted = $this->scriptCounts();
        $changed = array_filter($now, static fn (int $n, string $id): bool => array_key_exists($id, $counted) && $counted[$id] !== $n, ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return;
        }
        $own = !$this->db->inTransaction();
        // What was begun here, kept by hand: PDO of PHP 8.3 does not know of one begun by exec()
        // (inTransaction() says false), and it would stay open to the request's end (operations.md §8.2.2).
        $begun = false;
        try {
            if ($own) {
                $this->db->exec('BEGIN IMMEDIATE');
                $begun = true;
            }
            // The folders as read: each approval's manifest then, and as it is on the disk now.
            $read = [];
            foreach ($this->found as $p) {
                $read[$p['id']] = $p['manifest'];
            }
            foreach (array_keys($now) as $id) {
                if (json_encode($read[$id] ?? null) !== json_encode($this->manifestOnDisk($id))) {
                    if ($begun) {
                        $begun = false;
                        $this->db->exec('ROLLBACK');
                    }
                    return;
                }
            }
            $q = $this->db->prepare('UPDATE plugin_state SET scripts = ? WHERE id = ?');
            foreach ($changed as $id => $n) {
                $q->execute([$n, $id]);
            }
            if ($begun) {
                $this->db->exec('COMMIT');
            }
        } catch (\Throwable $e) {
            if ($begun) {
                try {
                    $this->db->exec('ROLLBACK');
                } catch (\Throwable) {
                    // The engine took it back itself (the disk full, say): the first error is the one to say.
                }
            }
            error_log('wge: the plugins\' counts of scripts were not written: ' . $e->getMessage());
        }
    }

    /** The manifest of the plugin $id as it would be read now (readAll()'s order), or null. @return array<string, mixed>|null */
    private function manifestOnDisk(string $id): ?array
    {
        foreach ([[$this->dir, 'operator'], [$this->bundled, 'wge'], [$this->added, 'added']] as [$dir, $from]) {
            if ($dir !== null && is_dir($dir . '/' . $id) && ($from !== 'added' || !isset(self::BUNDLED[$id]))) {
                return $this->readManifest($dir, $id, $from)['manifest'];
            }
        }
        return null;
    }

    /**
     * Those to wait when the scripts of the plugins on are past MAX_PAGE_SCRIPTS, by id => why, until
     * the rest fit: first those with more scripts than when they last fitted (keepCounts(); one not on then
     * counts as none), in the order of their ids; then the others, the one approved last first ($newest,
     * being approved now, before all; else only approvals never counted get here: from before the count,
     * past the cap since). A plugin without scripts never waits.
     *
     * @param list<array{plugin: string, file: string}> $scripts
     * @return array<string, string>
     */
    private function pastCap(array $scripts, ?string $newest): array
    {
        $total = count($scripts);
        if ($total <= self::MAX_PAGE_SCRIPTS) {
            return [];
        }
        $of = [];
        foreach ($scripts as $s) {
            $of[$s['plugin']] = ($of[$s['plugin']] ?? 0) + 1;
        }
        $counted = $this->scriptCounts();
        $at = $this->approvedAt();
        $grown = [];
        $rest = [];
        foreach ($of as $id => $n) {
            $id = (string) $id;
            $was = $id === $newest ? null : ($counted[$id] ?? null);
            if ($was !== null && $n > $was) {
                $grown[$id] = $was;
            } else {
                $rest[] = $id;
            }
        }
        ksort($grown, SORT_STRING);
        usort($rest, static fn (string $a, string $b): int => [$b === $newest, $at[$b] ?? PHP_INT_MAX, $b] <=> [$a === $newest, $at[$a] ?? PHP_INT_MAX, $a]);
        $out = [];
        $left = $total;
        foreach ([...array_map('strval', array_keys($grown)), ...$rest] as $id) {
            if ($left <= self::MAX_PAGE_SCRIPTS) {
                break;
            }
            // Why, as the list says it: grown by a new version; counted as none (not on when another was
            // turned on); or by the second rule.
            $sums = ['total' => $total, 'max' => self::MAX_PAGE_SCRIPTS];
            $out[$id] = !isset($grown[$id]) ? Words::say('plugins.cap.later', $sums)
                : ($grown[$id] > 0 ? Words::say('plugins.cap.grown', ['was' => $grown[$id], 'now' => $of[$id]] + $sums) : Words::say('plugins.cap.added', $sums));
            $left -= $of[$id];
        }
        return $out;
    }

    /**
     * resolve() with those in $waiting (pastCap(), by id => why) left waiting.
     *
     * @param array<string, list<string>> $approved
     * @param array<string, array<string, mixed>|null>|null $instead
     * @param array<string, string> $waiting
     * @return array<string, mixed>
     */
    private function resolveWith(array $approved, ?array $instead, ?string $newest, array $waiting): array
    {
        $found = [];
        foreach ($this->found as $p) {
            $found[$p['id']] = $p;
        }
        foreach ($instead ?? [] as $id => $p) {
            if ($p === null) {
                unset($found[$id]);
            } else {
                $found[$id] = $p;
            }
        }
        $types = $this->base;
        // What each plugin that is on brings, by id: put in the order of the ids at the end, as before.
        $scriptsOf = [];
        $partsOf = [];
        $stylesOf = [];
        $screensOf = [];
        $displaysOf = [];
        // Whose each name taken is: a plugin's by its name, null the site's (types.json, its own parts).
        $displayFrom = [];
        $typeFrom = array_fill_keys(array_column($this->base, 'id'), null);
        // Which plugin took each type (a rule's draft says whose type it goes in).
        $typeOwner = [];
        $partFrom = [];
        $anyParts = array_filter($found, static fn (array $p): bool => ($p['parts'] ?? []) !== []) !== [];
        foreach ($anyParts ? $this->siteParts() : [] as $name) {
            $partFrom[$name] = null;
        }
        $list = [];
        $rules = [];
        $declared = [];
        foreach ($this->claimOrder(array_values($found), $approved, $newest) as $p) {
            $m = $p['manifest'];
            // Where it was read from and whether it is WGE's own (plugins.md §9), or added from the
            // screen (nocode-plugins.md §4.4); nothing for the operator's other plugins, as before.
            $marks = ($p['wge'] ? ['from' => 'wge'] : ($p['from'] === 'added' ? ['from' => 'added'] : [])) + ($p['bundled'] === null ? [] : ['bundled' => $p['bundled']]);
            if ($m === null) {
                $list[$p['id']] = ['id' => $p['id'], 'name' => $p['id'], 'state' => 'broken', 'problem' => $p['problem']] + $marks;
                continue;
            }
            // WGE's own in the reader's language; any other's, and one with a byte changed, as its plugin.json says.
            [$name, $about] = $p['bundled'] === true ? array_map(Words::say(...), self::BUNDLED_WORDS[$p['id']]) : [$m['name'], $m['description'] ?? ''];
            $row = [
                'id' => $p['id'],
                'name' => $name,
                'description' => $about,
                'version' => $m['pluginVersion'] ?? '',
                'permissions' => self::rights($m['permissions']),
                'types' => array_map(static fn (array $t): array => ['id' => $t['id'], 'label' => $t['label']], $m['types'] ?? []),
                'scripts' => array_map(static fn (array $s): array => ['file' => $s['file'], 'on' => $s['on']], $m['scripts'] ?? []),
            ] + (isset($m['parts']) ? ['parts' => array_map(static fn (array $q): array => ['name' => $q['name'], 'label' => $q['label']], array_values($p['parts']))] : [])
              + (isset($m['rules']) ? ['rules' => $m['rules']] : [])
              // Its stylesheets' names (plugins.md §12.3): what the screen says it adds.
              + (isset($m['styles']) ? ['styles' => array_column($m['styles'], 'file')] : [])
              // Its displays (display-templates.md §2.1), only on the row of one that has them.
              + (isset($m['displays']) ? ['displays' => array_map(static fn (array $q): array => ['name' => $q['name'], 'label' => $q['label'], 'type' => $q['type']], array_values($p['displays'] ?? []))] : [])
              // Its screen in the admin (plugin-admin-ui.md §6): its name and who may open it, for the row's words.
              + (isset($m['adminUi']) ? ['adminUi' => ['label' => $m['adminUi']['label'], 'who' => $m['adminUi']['who'] ?? 'admin', 'drafts' => ($m['adminUi']['drafts'] ?? false) === true]] : []) + $marks;
            if (isset($m['rules'])) {
                $declared[$p['id']] = $m['types'] ?? [];
            }
            // On a site that shares the editor's origin, only WGE's own scripts run (standalone.md §8.3).
            $sameOrigin = $this->onlyBundled && isset($m['scripts']) && $p['bundled'] !== true;
            if ($sameOrigin) {
                $row['sameOrigin'] = true;
            }
            $was = $approved[$p['id']] ?? null;
            if ($was === null) {
                $list[$p['id']] = $row + ['state' => 'off'];
                continue;
            }
            if (self::sameRights($was, $m['permissions']) === false) {
                $list[$p['id']] = $row + ['state' => 'changed', 'approved' => $was];
                continue;
            }
            // Turned on as WGE's own, its bytes are not those now (a copy changed, an old copy after
            // WGE was updated): nothing of it is written until it is WGE's again (plugins.md §9.3).
            // Another plugin turned on before stays on, as standalone.md §8.3 decided.
            if ($sameOrigin && $p['bundled'] === false) {
                $list[$p['id']] = $row + ['state' => 'held'];
                continue;
            }
            // Its scripts would be past what a page loads (pastCap()): it waits to be approved again.
            if (isset($waiting[$p['id']])) {
                $list[$p['id']] = $row + ['state' => 'changed', 'approved' => $was, 'reason' => 'scripts-many', 'problem' => ['key' => 'scripts', 'message' => $waiting[$p['id']]]];
                continue;
            }
            $clash = null;
            foreach ($m['types'] ?? [] as $t) {
                if (array_key_exists($t['id'], $typeFrom)) {
                    $clash = ['key' => 'types', 'message' => $typeFrom[$t['id']] === null ? Words::say('plugins.clash.type-site', ['type' => $t['id']])
                        : Words::say('plugins.clash.type-plugin', ['type' => $t['id'], 'plugin' => $typeFrom[$t['id']]])];
                    break;
                }
            }
            if ($clash === null && isset($m['types'])) {
                try {
                    // With whose each plugin's type is: types.json's refs to a plugin's type, there or not,
                    // never stop another plugin (data.md §9.15).
                    $owners = array_map(static fn (array $o): string => $o['id'], $typeOwner) + array_fill_keys(array_column($m['types'], 'id'), $p['id']);
                    Data::fromDeclaration(['version' => 1, 'types' => array_merge($types, $m['types'])], $owners);
                } catch (DataError $e) {
                    $clash = ['key' => 'types', 'message' => Words::say('plugins.clash.types', ['problem' => $e->getMessage()])];
                }
            }
            foreach ($clash === null ? $p['parts'] : [] as $name => $part) {
                if (array_key_exists($name, $partFrom)) {
                    $clash = ['key' => 'parts', 'message' => $partFrom[$name] === null ? Words::say('plugins.clash.part-site', ['part' => $name])
                        : Words::say('plugins.clash.part-plugin', ['part' => $name, 'plugin' => $partFrom[$name]])];
                    break;
                }
            }
            // A display's name is taken by the plugin on first, as a part's (display-templates.md §2.1).
            foreach ($clash === null ? ($p['displays'] ?? []) : [] as $name => $display) {
                if (isset($displayFrom[$name])) {
                    $clash = ['key' => 'displays', 'message' => Words::say('plugins.clash.display', ['display' => $name, 'plugin' => $displayFrom[$name]])];
                    break;
                }
            }
            if ($clash !== null) {
                $list[$p['id']] = $row + ['state' => 'clash', 'problem' => $clash];
                continue;
            }
            foreach ($m['types'] ?? [] as $t) {
                $typeFrom[$t['id']] = $m['name'];
                $typeOwner[$t['id']] = ['id' => $p['id'], 'name' => $m['name']];
            }
            $types = array_merge($types, $m['types'] ?? []);
            foreach ($m['scripts'] ?? [] as $s) {
                // WGE's own with the bytes checked when it was read, so those are what is written.
                $scriptsOf[$p['id']][] = ['plugin' => $p['id'], 'file' => $s['file'], 'on' => $s['on'], 'path' => $p['dir'] . '/' . $s['file']] + (isset($p['bytes'][$s['file']]) ? ['bytes' => $p['bytes'][$s['file']]] : []);
            }
            // Its styles as checked and written again when it was read (plugins.md §12.2).
            if (($p['css'] ?? '') !== '') {
                $stylesOf[$p['id']] = ['id' => $p['id'], 'css' => $p['css']];
            }
            foreach ($p['parts'] as $name => $part) {
                $partFrom[$name] = $m['name'];
                $partsOf[$p['id']][$name] = ['plugin' => $p['id'], 'pluginName' => $m['name']] + array_diff_key($part, ['file' => true, 'source' => true]) + ['dir' => $p['dir']];
            }
            foreach ($p['displays'] ?? [] as $name => $display) {
                $displayFrom[$name] = $m['name'];
                $displaysOf[$p['id']][$name] = ['plugin' => $p['id'], 'pluginName' => $m['name']] + array_diff_key($display, ['file' => true, 'source' => true]) + ['dir' => $p['dir']];
            }
            // Its rules, in the order the plugins take names; each action only with its right approved.
            foreach ($m['rules'] ?? [] as $rule) {
                $do = array_values(array_filter($rule['do'], static fn (array $a): bool => in_array(self::RULE_RIGHTS[$a['action']] ?? null, $was, true)));
                if ($do !== []) {
                    $rules[] = ['plugin' => $p['id'], 'pluginName' => $m['name'], 'rule' => array_replace($rule, ['do' => $do])];
                }
            }
            // Its screen in the admin (plugin-admin-ui.md §1.3, §2.6): only while it is on. Its version is
            // its plugin.json's hash (a mark made for another version is not taken); its types as declared.
            if (isset($m['adminUi'], $p['sha256'])) {
                $ui = $m['adminUi'];
                $screensOf[$p['id']] = [
                    'id' => $p['id'],
                    'name' => $m['name'],
                    'pluginVersion' => $m['pluginVersion'] ?? '',
                    'label' => $ui['label'],
                    'who' => $ui['who'] ?? 'admin',
                    'drafts' => ($ui['drafts'] ?? false) === true && in_array('admin-ui-drafts', $was, true),
                    'scripts' => $ui['scripts'],
                    'styles' => $ui['styles'] ?? [],
                    'dir' => $p['dir'],
                    'version' => (string) ($p['sha256'] ?? ''),
                    'types' => $m['types'] ?? [],
                ];
            }
            $list[$p['id']] = $row + ['state' => 'on'];
        }
        // A rule's draft is said with its data type's name and whose it is (the review of ⑤b, 低-2): the
        // site's (types.json) or a plugin's as resolved, this plugin's own ("self"), or another plugin's.
        $labels = array_column($types, 'label', 'id');
        foreach ($declared as $id => $own) {
            $labelOf = $labels + array_column($own, 'label', 'id');
            foreach ($list[$id]['rules'] as $i => $rule) {
                foreach ($rule['do'] as $k => $a) {
                    if ($a['action'] !== 'entry' || !isset($labelOf[$a['type']])) {
                        continue;
                    }
                    $owner = $typeOwner[$a['type']] ?? null;
                    $list[$id]['rules'][$i]['do'][$k]['typeLabel'] = $labelOf[$a['type']];
                    $list[$id]['rules'][$i]['do'][$k]['typeFrom'] = array_key_exists($a['type'], $typeFrom) && $typeFrom[$a['type']] === null ? 'site'
                        : ($owner === null || $owner['id'] === $id ? 'self' : ['plugin' => $owner['name']]);
                }
            }
        }
        // The list, the scripts and the parts in the order of the ids, as they always were. The types in
        // the order they were taken (checked together so): the operator's first, as before. The rules too.
        ksort($list, SORT_STRING);
        ksort($scriptsOf, SORT_STRING);
        ksort($partsOf, SORT_STRING);
        ksort($stylesOf, SORT_STRING);
        ksort($screensOf, SORT_STRING);
        ksort($displaysOf, SORT_STRING);
        return [
            // With whose each plugin's type is: a ref of types.json naming a plugin points to its type only (data.md §9.15).
            'data' => $types === [] ? null : Data::fromDeclaration(['version' => 1, 'types' => $types], array_map(static fn (array $o): string => $o['id'], $typeOwner)),
            'list' => array_values($list),
            'scripts' => array_merge([], ...array_values($scriptsOf)),
            'parts' => array_merge([], ...array_values($partsOf)),
            'rules' => $rules,
            // The styles of those on, in the order of the ids (plugins.md §12.1): the end of style.css.
            'styles' => array_values($stylesOf),
            // The screens in the admin of those on, in the order of the ids (plugin-admin-ui.md §3.2).
            'screens' => array_values($screensOf),
            // The displays of the plugins that are on, by name (display-templates.md §3), as the parts.
            'displays' => array_merge([], ...array_values($displaysOf)),
        ];
    }

    /**
     * A plugin added from the screen as it would be read once written in $folder (PluginFiles), to try
     * it first in resolve() (its $instead): its manifest and parts as readParts() gave them.
     *
     * @param array<string, mixed> $manifest
     * @param array<string, array<string, mixed>> $parts
     * @param array<string, array<string, mixed>> $displays readParts()'s third
     * @return array<string, mixed>
     */
    public static function candidate(string $id, array $manifest, array $parts, string $folder, array $displays = []): array
    {
        return ['id' => $id, 'manifest' => $manifest, 'problem' => null, 'dir' => $folder, 'from' => 'added', 'wge' => false, 'bundled' => null, 'bytes' => [], 'parts' => self::withoutSources($parts, $folder),
            'displays' => self::withoutSources($displays, $folder)];
    }

    /**
     * The plugins that are on now and would not be with $tried (a resolve() of a change), other than
     * $id, as [id, name, why]: a change that would leave one of them off is refused.
     *
     * @param array<string, mixed> $now resolve() as it is
     * @param array<string, mixed> $tried
     * @return list<array{id: string, name: string, problem: array{key: string, message: string}}>
     */
    public static function stopped(array $now, array $tried, ?string $id = null): array
    {
        $after = array_column($tried['list'], null, 'id');
        $out = [];
        foreach ($now['list'] as $row) {
            if ($row['state'] === 'on' && $row['id'] !== $id && ($after[$row['id']]['state'] ?? null) !== 'on') {
                $out[] = ['id' => (string) $row['id'], 'name' => (string) $row['name'], 'problem' => $after[$row['id']]['problem'] ?? ['key' => 'parts', 'message' => '']];
            }
        }
        return $out;
    }

    /**
     * The smallest plugin a developer starts from (nocode-plugins.md §4.2; tools/new-plugin.php writes
     * it): plugin.json and one part's definition with one slot, two files of about 15 lines that this
     * reads as written. The part takes the plugin's id as its name where a part may (else "hello").
     *
     * @return array<string, string> file name => bytes
     */
    public static function starter(string $id): array
    {
        if (preg_match('/^' . self::ID . '$/D', $id) !== 1 || isset(self::BUNDLED[$id])) {
            throw new \InvalidArgumentException('not an id for a new plugin: ' . $id);
        }
        // A name a part of the site's people could take (Site::isUserPart): never the header's, the
        // footer's nor a layout's (post, posts, page, front, page-en…), which a plugin's part never takes.
        $part = Site::isUserPart(Site::PART_PREFIX . $id) ? $id : 'hello';
        $manifest = "{\n  \"version\": 1,\n  \"id\": \"{$id}\",\n  \"name\": \"あいさつ\",\n  \"permissions\": [\"parts\"],\n  \"parts\": [\n"
            . "    { \"name\": \"{$part}\", \"label\": \"あいさつ\", \"file\": \"{$part}.wge\",\n      \"slots\": [{ \"name\": \"message\", \"label\": \"あいさつの文\" }] }\n  ]\n}\n";
        $source = "<Section padding=\"lg\">\n  <Heading level=\"2\">こんにちは</Heading>\n  <Text slot=\"message\">ようこそ、私たちのサイトへ。</Text>\n</Section>\n";
        return ['plugin.json' => $manifest, "{$part}.wge" => $source];
    }

    /**
     * What turning on the plugin $id as $candidate (candidate()) would come to, said before it is added
     * from the screen: tried with resolve() as the newest approval (the one place the order is decided),
     * the reason it would be left off (clash), and the plugins on now it would leave off; none when it
     * would be on with all the others.
     *
     * @param array<string, mixed> $candidate
     * @return list<string>
     */
    public function clashesFor(string $id, array $candidate): array
    {
        $tried = $this->resolve([$id => $candidate['manifest']['permissions']] + $this->approved(), [$id => $candidate], $id);
        $out = [];
        foreach ($tried['list'] as $row) {
            if ($row['id'] === $id && $row['state'] === 'clash') {
                $out[] = Words::say('plugins.clash.first', ['problem' => $row['problem']['message']]);
            }
        }
        foreach (self::stopped($this->resolve(), $tried, $id) as $stop) {
            $out[] = Words::say('plugins.clash.stops', ['plugin' => $stop['name'], 'problem' => $stop['problem']['message']]);
        }
        return $out;
    }

    /**
     * Turns a plugin on with the rights the admin was shown: null when done, else the refusal as
     * [status, body]. $rights must be exactly those it declares now (they may have changed since
     * the admin's list was made). It is the newest approval: one whose type or part has a name taken
     * is left off (clash, refused here), and it never takes a name from a plugin that is on (refused
     * too, saying which; the review of 2026-12-11).
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    public function enable(string $id, mixed $rights, int $now): ?array
    {
        $p = $this->find($id);
        if ($p === null) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        if ($p['manifest'] === null) {
            return [422, ['ok' => false, 'reason' => 'invalid', 'problem' => $p['problem']]];
        }
        if (!is_array($rights) || !array_is_list($rights) || array_filter($rights, 'is_string') !== $rights) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $declared = $p['manifest']['permissions'];
        // Where only WGE's own scripts run (standalone.md §8.3): the entry says why before this.
        if ($this->onlyBundled && isset($p['manifest']['scripts']) && $p['bundled'] !== true) {
            return [409, ['ok' => false, 'reason' => 'same-origin']];
        }
        if (!self::sameRights($rights, $declared)) {
            return [409, ['ok' => false, 'reason' => 'permissions', 'permissions' => self::rights($declared)]];
        }
        $tried = $this->resolve([$id => $declared] + $this->approved(), null, $id);
        foreach ($tried['list'] as $row) {
            if ($row['id'] === $id && $row['state'] === 'clash') {
                return [409, ['ok' => false, 'reason' => 'clash', 'problem' => $row['problem']]];
            }
        }
        $before = $this->resolve();
        // A page loads MAX_PAGE_SCRIPTS at most, whichever pages they are for (plugins.md §8.6.1 の 5): one that
        // would wait (being the newest, it is the first to, pastCap()) or leave another on now waiting is
        // refused, saying how many there would be. One that waits already is not asked of: a plugin without
        // scripts is turned on as before, and so is one with scripts that fit with those on.
        $waitingBefore = array_column(array_filter($before['list'], static fn (array $r): bool => ($r['reason'] ?? null) === 'scripts-many'), 'id');
        foreach ($tried['list'] as $row) {
            if (($row['reason'] ?? null) === 'scripts-many' && ($row['id'] === $id || !in_array($row['id'], $waitingBefore, true))) {
                $wanted = array_sum(array_map(static fn (array $r): int => $r['state'] === 'on' || ($r['reason'] ?? null) === 'scripts-many' ? count($r['scripts'] ?? []) : 0, $tried['list']));
                return [409, ['ok' => false, 'reason' => 'scripts-many', 'problem' => ['key' => 'scripts', 'message' => Words::say('plugins.cap.enable', ['total' => $wanted, 'max' => self::MAX_PAGE_SCRIPTS])]]];
            }
        }
        foreach (self::stopped($before, $tried, $id) as $stop) {
            return [409, ['ok' => false, 'reason' => 'clash', 'problem' => ['key' => $stop['problem']['key'], 'message' => Words::say('plugins.clash.stops-on', ['plugin' => $stop['name'], 'problem' => $stop['problem']['message']])]]];
        }
        $sorted = $declared;
        sort($sorted, SORT_STRING);
        $q = $this->db->prepare('INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at, scripts) VALUES (?, ?, ?, ?)');
        $q->execute([$id, json_encode($sorted, JSON_THROW_ON_ERROR), $now, count($p['manifest']['scripts'] ?? [])]);
        // Every approval counted with it (pastCap()): each on, its scripts; each approved and not on (waiting,
        // new rights, held, not read, its folder away), none. From here, a version with more, or one coming
        // back, is one that grew. So the counts add up to MAX_PAGE_SCRIPTS at most, and those that grew are
        // always enough to wait (the second rule is for approvals never counted).
        $rows = array_column($tried['list'], null, 'id');
        $count = $this->db->prepare('UPDATE plugin_state SET scripts = ? WHERE id = ?');
        foreach (array_keys($this->approved()) as $one) {
            $one = (string) $one;
            if ($one !== $id) {
                $count->execute([($rows[$one]['state'] ?? null) === 'on' ? count($rows[$one]['scripts'] ?? []) : 0, $one]);
            }
        }
        return null;
    }

    /**
     * Turns a plugin off: what it added is no longer used, and nothing kept is removed. One left off by a
     * name it had (approved, clash) is not turned on by this: its approval is forgotten too (comingOn),
     * in the same write, and its id put in $forgotten (said, "offToo"; the review of #150).
     *
     * @param list<string> $forgotten
     */
    public function disable(string $id, array &$forgotten = []): ?array
    {
        if ($this->find($id) === null) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        $approvals = $this->approved();
        unset($approvals[$id]);
        [, $forget] = $this->comingOn($this->resolve(), $approvals);
        $forgotten = $forget;
        $ids = [$id, ...$forget];
        $this->db->prepare('DELETE FROM plugin_state WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')')->execute($ids);
        return null;
    }

    /** @return array<string, int> when each plugin was approved, by id */
    private function approvedAt(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT id, approved_at FROM plugin_state')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['id']] = (int) $r['approved_at'];
        }
        return $out;
    }

    /** How many plugins are read (MAX_PLUGINS at most): one more added would not be. */
    public function count(): int
    {
        return count($this->found);
    }

    /** How many scripts each approved one had when last counted (enable()), by id; null: not counted yet. @return array<string, int|null> */
    private function scriptCounts(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT id, scripts FROM plugin_state')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['id']] = $r['scripts'] === null ? null : (int) $r['scripts'];
        }
        return $out;
    }

    /** @return array<string, list<string>> the rights approved, by plugin id */
    public function approved(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT id, permissions FROM plugin_state')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rights = json_decode((string) $r['permissions'], true);
            $out[(string) $r['id']] = is_array($rights) ? array_values(array_filter($rights, 'is_string')) : [];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function find(string $id): ?array
    {
        foreach ($this->found as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }

    public static function sameRights(array $a, array $b): bool
    {
        sort($a, SORT_STRING);
        sort($b, SORT_STRING);
        return $a === $b;
    }

    // One line of words a plugin shows (its name, description, its parts' and slots' labels): nor any
    // character of SPOOF, nor nothing that can be seen (the review of ⑤b, 低-1).
    private static function oneLine(mixed $s, int $max): bool
    {
        return is_string($s) && trim($s) !== '' && mb_check_encoding($s, 'UTF-8') && mb_strlen($s) <= $max && preg_match('/[\x00-\x1f\x7f]/', $s) !== 1 && self::wordsProblem($s) === null;
    }

    // ------------------------------------------------------------ styles (plugins.md §12)

    /**
     * A plugin's stylesheet checked (plugins.md §12.2): the CSS as WGE writes it again, or why not. It is
     * split into tokens once, in the browser's order (comments, strings, the rest), and only what is
     * known passes: @media alone, the functions of STYLE_FUNCTIONS, no backslash, no "<", strings of
     * plain characters. What goes on the pages is the tokens written again here, never the file as it
     * was. [css, null] or [null, [code, message, line]]; the codes are fixtures/plugin-styles.json's.
     *
     * @return array{0: ?string, 1: ?array{0: string, 1: string, 2: int}}
     */
    public static function checkStyles(string $css): array
    {
        [$out, $why] = self::checkStylesKept($css);
        return [$out, $why === null ? null : self::styleSaid($why)];
    }

    /**
     * checkStyles(), its message as Words::keep() makes it: what checkedStyles() keeps.
     *
     * @return array{0: ?string, 1: ?array{0: string, 1: array{word: string, with: array<string, mixed>}, 2: int}}
     */
    private static function checkStylesKept(string $css): array
    {
        if (strlen($css) > self::MAX_STYLE_BYTES) {
            return [null, ['size', Words::keep(self::STYLE_WORDS['size']), 1]];
        }
        // A byte order mark at the start (an editor of Windows' may write one) is no character of the CSS.
        if (str_starts_with($css, "\xEF\xBB\xBF")) {
            $css = substr($css, 3);
        }
        if (!mb_check_encoding($css, 'UTF-8')) {
            return [null, ['character', Words::keep('plugins.file.utf-8'), 1]];
        }
        try {
            $tokens = self::styleTokens($css);
            $out = self::styleRules($tokens);
        } catch (\UnexpectedValueException $e) {
            [$code, $line] = explode(':', $e->getMessage(), 2) + [1 => '1'];
            return [null, [$code, Words::keep(self::STYLE_WORDS[$code] ?? self::STYLE_WORDS['character']), (int) $line]];
        }
        // Written again, no comment may open or close (a "/" by a "*"): checked, never assumed.
        if (str_contains($out, '/*') || str_contains($out, '*/')) {
            return [null, ['comment', Words::keep(self::STYLE_WORDS['comment']), 1]];
        }
        return [$out, null];
    }

    /** @return list<array{0: string, 1: string, 2: int}> [type, text, line]: ws, string, ident, function, at, hash, number, delim */
    private static function styleTokens(string $css): array
    {
        $bad = static fn (string $code, int $at): never => throw new \UnexpectedValueException($code . ':' . (substr_count($css, "\n", 0, $at) + 1));
        $slash = strpos($css, '\\');
        if ($slash !== false) {
            $bad('escape', $slash);
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $css, $m, PREG_OFFSET_CAPTURE) !== 0) {
            $bad('character', (int) ($m[0][1] ?? 0));
        }
        $tokens = [];
        $n = strlen($css);
        $i = 0;
        $line = 1;
        while ($i < $n) {
            $c = $css[$i];
            if ($c === '/' && ($css[$i + 1] ?? '') === '*') {
                $end = strpos($css, '*/', $i + 2);
                if ($end === false) {
                    $bad('comment', $i);
                }
                // A comment is a space: the tokens on either side are never joined.
                $tokens[] = ['ws', ' ', $line];
                $line += substr_count($css, "\n", $i, $end + 2 - $i);
                $i = $end + 2;
                continue;
            }
            if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
                // A run of spaces is one token (fewer tokens to look at).
                $run = strspn($css, " \t\n\r", $i);
                $tokens[] = ['ws', ' ', $line];
                $line += substr_count($css, "\n", $i, $run);
                $i += $run;
                continue;
            }
            if ($c === '"' || $c === "'") {
                $end = strpos($css, $c, $i + 1);
                $body = $end === false ? null : substr($css, $i + 1, $end - $i - 1);
                // Nothing that would start a comment ("*" never: a "/" alone opens none), a block or a
                // function once written again, nor a line break, a quote or a backslash.
                if ($body === null || preg_match('/[\n\r"\'{};()*<>@\\\\]/', $body) !== 0) {
                    $bad('string', $i);
                }
                $tokens[] = ['string', $c . $body . $c, $line];
                $i = $end + 1;
                continue;
            }
            if (ord($c) > 0x7F) {
                $bad('character', $i);
            }
            if (preg_match('/\G[+-]?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:e[+-]?[0-9]+)?(?:%|[a-zA-Z]+)?/', $css, $m, 0, $i) === 1) {
                $tokens[] = ['number', $m[0], $line];
                $i += strlen($m[0]);
                continue;
            }
            if (preg_match('/\G(?:--[a-zA-Z0-9_-]+|-?[a-zA-Z_][a-zA-Z0-9_-]*)/', $css, $m, 0, $i) === 1) {
                $i += strlen($m[0]);
                if (($css[$i] ?? '') === '(') {
                    $tokens[] = ['function', $m[0], $line];
                    $i++;
                } else {
                    $tokens[] = ['ident', $m[0], $line];
                }
                continue;
            }
            if ($c === '@') {
                if (preg_match('/\G@[a-zA-Z-]+/', $css, $m, 0, $i) !== 1) {
                    $bad('at-rule', $i);
                }
                $tokens[] = ['at', $m[0], $line];
                $i += strlen($m[0]);
                continue;
            }
            if ($c === '#') {
                if (preg_match('/\G#[a-zA-Z0-9_-]+/', $css, $m, 0, $i) !== 1) {
                    $bad('character', $i);
                }
                $tokens[] = ['hash', $m[0], $line];
                $i += strlen($m[0]);
                continue;
            }
            if (str_contains('{};:,.>+~*/!=[]()^$|&-', $c)) {
                $tokens[] = ['delim', $c, $line];
                $i++;
                continue;
            }
            $bad('character', $i);
        }
        return $tokens;
    }

    /** The rules of $tokens written again: one a line, @media's within its own. */
    private static function styleRules(array $tokens): string
    {
        $bad = static fn (string $code, array $t): never => throw new \UnexpectedValueException($code . ':' . $t[2]);
        $end = ['end', '', $tokens === [] ? 1 : $tokens[count($tokens) - 1][2]];
        $at = 0;
        $peek = static function () use (&$at, $tokens, $end): array {
            while (($tokens[$at][0] ?? null) === 'ws') {
                $at++;
            }
            return $tokens[$at] ?? $end;
        };
        $rules = [];
        $count = 0;
        // One rule: its selectors, then its declarations up to the "}" that closes it.
        $rule = static function () use (&$at, $tokens, $end, $bad, $peek, &$count): string {
            $selector = [];
            // The brackets open, innermost last: each closed by its own kind, as the browser nests them (the
            // review of #263, low 1: counted apart, ":not([)]" passed, and its "(" took all after it).
            $open = [];
            // What each item of the list has (none: an empty item, "a,,b" or a comma at either end).
            $item = 0;
            while (true) {
                $t = $tokens[$at] ?? $end;
                if ($t[0] === 'end') {
                    $bad('block', $t);
                }
                if ($t[0] === 'delim' && $t[1] === '{' && $open === []) {
                    if ($item === 0) {
                        $bad('selector', $t);
                    }
                    break;
                }
                if ($t[0] === 'delim' && $t[1] === ',' && $open === []) {
                    if ($item === 0) {
                        $bad('selector', $t);
                    }
                    $item = -1;
                }
                $item += $t[0] === 'ws' ? 0 : 1;
                $prev = $selector === [] ? null : $selector[count($selector) - 1];
                $ok = match ($t[0]) {
                    'ws', 'ident', 'hash', 'string', 'number' => true,
                    'function' => $prev !== null && $prev[0] === 'delim' && $prev[1] === ':' && in_array(strtolower($t[1]), self::STYLE_PSEUDO, true),
                    'delim' => str_contains('.:*>+~,[]=^$|()', $t[1]),
                    default => false,
                };
                if (!$ok) {
                    $bad('selector', $t);
                }
                if ($t[0] === 'function') {
                    $open[] = '(';
                } elseif ($t[0] === 'delim' && ($t[1] === '[' || $t[1] === '(')) {
                    // A bracket alone is no function's: only "[" for an attribute.
                    if ($t[1] === '(') {
                        $bad('selector', $t);
                    }
                    $open[] = '[';
                } elseif ($t[0] === 'delim' && ($t[1] === ']' || $t[1] === ')')) {
                    if (array_pop($open) !== ($t[1] === ']' ? '[' : '(')) {
                        $bad('selector', $t);
                    }
                }
                $selector[] = $t;
                $at++;
            }
            $at++;
            $declarations = [];
            while (true) {
                $t = $peek();
                if ($t[0] === 'end') {
                    $bad('block', $t);
                }
                if ($t[0] === 'delim' && $t[1] === '}') {
                    $at++;
                    break;
                }
                if ($t[0] === 'delim' && $t[1] === ';') {
                    $at++;
                    continue;
                }
                if ($t[0] !== 'ident' || preg_match('/^(?:--[a-zA-Z0-9_-]+|-?[a-z][a-z-]*)$/D', $t[1]) !== 1) {
                    $bad('declaration', $t);
                }
                $name = $t[1];
                $at++;
                $colon = $peek();
                if ($colon[0] !== 'delim' || $colon[1] !== ':') {
                    $bad('declaration', $colon);
                }
                $at++;
                $value = [];
                $depth = 0;
                $important = false;
                while (true) {
                    $t = $tokens[$at] ?? $end;
                    if ($t[0] === 'end') {
                        $bad('block', $t);
                    }
                    if ($t[0] === 'delim' && ($t[1] === ';' || $t[1] === '}')) {
                        if ($depth !== 0) {
                            $bad('parenthesis', $t);
                        }
                        break;
                    }
                    if ($important && $t[0] !== 'ws') {
                        $bad('declaration', $t);
                    }
                    if ($t[0] === 'function') {
                        if (!in_array(strtolower($t[1]), self::STYLE_FUNCTIONS, true)) {
                            $bad('function', $t);
                        }
                        $depth++;
                    } elseif ($t[0] === 'delim') {
                        if ($t[1] === '(') {
                            if ($depth === 0) {
                                $bad('parenthesis', $t);
                            }
                            $depth++;
                        } elseif ($t[1] === ')') {
                            if ($depth === 0) {
                                $bad('parenthesis', $t);
                            }
                            $depth--;
                        } elseif ($t[1] === '!') {
                            $next = $tokens[$at + 1] ?? $end;
                            if ($next[0] !== 'ident' || $next[1] !== 'important' || $depth !== 0) {
                                $bad('declaration', $t);
                            }
                            $value[] = $t;
                            $value[] = $next;
                            $at += 2;
                            $important = true;
                            continue;
                        } elseif (!str_contains(',/+-*', $t[1])) {
                            $bad('declaration', $t);
                        }
                    } elseif ($t[0] === 'at') {
                        $bad('declaration', $t);
                    }
                    $value[] = $t;
                    $at++;
                }
                $text = self::styleText($value, false);
                if ($text === '' || $text === '!important') {
                    $bad('declaration', $t);
                }
                $declarations[] = $name . ':' . $text;
            }
            if (++$count > self::MAX_STYLE_RULES) {
                $bad('rules', $tokens[$at - 1]);
            }
            return self::styleText($selector, true) . '{' . implode(';', $declarations) . '}';
        };
        while (true) {
            $t = $peek();
            if ($t[0] === 'end') {
                break;
            }
            if ($t[0] === 'delim' && $t[1] === '}') {
                $bad('block', $t);
            }
            if ($t[0] !== 'at') {
                $rules[] = $rule();
                continue;
            }
            if ($t[1] !== '@media') {
                $bad('at-rule', $t);
            }
            $at++;
            $prelude = [];
            $depth = 0;
            while (true) {
                $p = $tokens[$at] ?? $end;
                if ($p[0] === 'end' || ($p[0] === 'delim' && $p[1] === ';')) {
                    $bad('at-rule', $p);
                }
                if ($p[0] === 'delim' && $p[1] === '{' && $depth === 0) {
                    break;
                }
                $ok = match ($p[0]) {
                    'ws', 'ident', 'number' => true,
                    'delim' => str_contains('():,/', $p[1]),
                    default => false,
                };
                if (!$ok) {
                    $bad('at-rule', $p);
                }
                if ($p[0] === 'delim' && $p[1] === '(') {
                    $depth++;
                } elseif ($p[0] === 'delim' && $p[1] === ')' && --$depth < 0) {
                    $bad('at-rule', $p);
                }
                $prelude[] = $p;
                $at++;
            }
            $condition = self::styleText($prelude, false);
            if ($condition === '' || $depth !== 0) {
                $bad('at-rule', $tokens[$at]);
            }
            $at++;
            $inside = [];
            while (true) {
                $q = $peek();
                if ($q[0] === 'end') {
                    $bad('block', $q);
                }
                if ($q[0] === 'delim' && $q[1] === '}') {
                    $at++;
                    break;
                }
                if ($q[0] === 'at') {
                    $bad('at-rule', $q);
                }
                $inside[] = $rule();
            }
            $rules[] = '@media ' . $condition . '{' . implode('', $inside) . '}';
        }
        return implode("\n", $rules);
    }

    /**
     * Tokens written again: a run of spaces is one space, none at either end; "/" and "*" never side by
     * side (a comment would open); in a selector, none around a comma.
     */
    private static function styleText(array $tokens, bool $selector): string
    {
        $out = '';
        $prev = null;
        $space = false;
        foreach ($tokens as $t) {
            if ($t[0] === 'ws') {
                $space = $out !== '';
                continue;
            }
            $comma = $selector && $t[0] === 'delim' && $t[1] === ',';
            $afterComma = $selector && $prev !== null && $prev[0] === 'delim' && $prev[1] === ',';
            $slashStar = $prev !== null && $prev[0] === 'delim' && $t[0] === 'delim' && (($prev[1] === '/' && $t[1] === '*') || ($prev[1] === '*' && $t[1] === '/'));
            if (($space && !$comma && !$afterComma) || $slashStar) {
                $out .= ' ';
            }
            $out .= $t[0] === 'function' ? $t[1] . '(' : $t[1];
            $prev = $t;
            $space = false;
        }
        return $out;
    }
}
