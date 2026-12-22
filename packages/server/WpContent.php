<?php
// A WordPress post's content made a WebGenEngine page's source (docs/design/wp-import.md §4): the
// block editor's markup (blocks between <!-- wp:… --> comments) or the classic editor's text (blank
// lines between paragraphs), read as HTML and walked into the components' JSON tree
// (source-format.md §10). Each block is put in with SourceFormat::insert, which checks every rule of
// the schema; what it refuses becomes plain text. Pictures are never fetched: each becomes the
// editor's placeholder photo, its old address kept in a comment and in the report. What cannot be
// made a component is kept as an Html box (sanitized here, and again when published) or left out,
// and every such place is said in the notes, with the heading it is under. A block theme's header
// and footer (parts/*.html) are made the same way by part() (theme-import.md §11), with the theme's
// own blocks as WGE has them: the site's name, a menu of the site's pages, a group's row. Where the
// import is sent the forms of Contact Form 7 (ImportForms), its block and its shortcodes standing
// alone become those forms (wp-plugin-data.md §2.5).

declare(strict_types=1);

namespace WebGenEngine\Server;

use WebGenEngine\Source\Document;
use WebGenEngine\Source\EditError;
use WebGenEngine\Source\HtmlSanitizer;
use WebGenEngine\Source\SourceFormat;

require_once __DIR__ . '/Words.php';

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
     * [gallery] and [playlist] in one page at most, each counted whether it is written or not (the review
     * of #203, L-1: one with none of the page's attachments writes nothing, so grow() never saw them): the
     * rest stay as words (said as shortcodes), never looked up.
     */
    private const MAX_LISTS = 200;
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

    /** A note's detail at most, in characters. */
    private const MAX_DETAIL = 200;

    /**
     * What each kind of note tells the person who fixes the page, by its key. A note is kept with the
     * report of its import and shown long after, to whoever opens it: it holds its sentence as
     * Words::keep makes it, and said() reads it.
     */
    public const MESSAGES = [
        'shortcode' => 'import-content.note.shortcode',
        'html' => 'import-content.note.custom-html',
        'code' => 'import-content.note.code',
        'list-complex' => 'import-content.note.list-complex',
        'table-complex' => 'import-content.note.table-complex',
        'dl' => 'import-content.note.dl',
        'dynamic' => 'import-content.note.dynamic',
        'plugin-block' => 'import-content.note.plugin-block',
        'reusable' => 'import-content.note.reusable',
        'reusable-missing' => 'import-content.note.reusable-missing',
        'nextpage' => 'import-content.note.nextpage',
        'embed' => 'import-content.note.embed',
        'iframe' => 'import-content.note.iframe',
        'media' => 'import-content.note.media',
        'file' => 'import-content.note.file',
        'old-link' => 'import-content.note.old-link',
        'old-file' => 'import-content.note.old-file',
        'unsafe-link' => 'import-content.note.unsafe-link',
        'script' => 'import-content.note.script',
        'form' => 'import-content.note.form',
        'deep' => 'import-content.note.deep',
        'heading1' => 'import-content.note.heading1',
        'cover' => 'import-content.note.cover',
        'invalid' => 'import-content.note.invalid',
        'more' => 'import-content.note.more',
        'unread-block' => 'import-content.note.unread-block',
        // A theme's header and footer (theme-import.md §11): what part() says.
        'theme-logo' => 'import-content.note.theme-logo',
        'theme-tagline' => 'import-content.note.theme-tagline',
        'theme-no-name' => 'import-content.note.theme-no-name',
        'theme-nav' => 'import-content.note.theme-nav',
        'theme-nav-many' => 'import-content.note.theme-nav-many',
        'theme-nav-link' => 'import-content.note.theme-nav-link',
        'theme-nav-empty' => 'import-content.note.theme-nav-empty',
        'theme-nav-none' => 'import-content.note.theme-nav-none',
        'theme-submenu' => 'import-content.note.theme-submenu',
        // The export's navigations (theme-import.md §14).
        'theme-nav-post' => 'import-content.note.theme-nav-post',
        'theme-nav-ref' => 'import-content.note.theme-nav-ref',
        'theme-nav-unmatched' => 'import-content.note.theme-nav-unmatched',
        'theme-link' => 'import-content.note.theme-link',
        'theme-social' => 'import-content.note.theme-social',
        'theme-color' => 'import-content.note.theme-color',
        'theme-part-missing' => 'import-content.note.theme-part-missing',
        'theme-pattern-missing' => 'import-content.note.theme-pattern-missing',
        'theme-php' => 'import-content.note.theme-php',
        // A theme's templates made layouts (theme-import.md §12): what template() and sidebar() say.
        'theme-template-twice' => 'import-content.note.theme-template-twice',
        'theme-template-kind' => 'import-content.note.theme-template-kind',
        'theme-page-title' => 'import-content.note.theme-page-title',
        'theme-post-template' => 'import-content.note.theme-post-template',
        'theme-title-added' => 'import-content.note.theme-title-added',
        'theme-sidebar' => 'import-content.note.theme-sidebar',
        'theme-header-footer' => 'import-content.note.theme-header-footer',
        // Media takes no audio or video (Media::FILE): not to be asked of anyone.
        'theme-media' => 'import-content.note.theme-media',
    ];
    /** A template's sidebars (parts people make) at most (theme-import.md §12.4): past them, put in where they stand. */
    public const MAX_SIDEBARS = 3;
    /**
     * What is said of Contact Form 7's forms (wp-plugin-data.md §2.5, §2.10): where an import is sent
     * them, and in block markup (T5, a part's). Kept apart from MESSAGES until the import's screen has a
     * label for each (D2c; import-core.mjs KIND_LABELS, which test-wp-import.php's part 3 asks of MESSAGES).
     */
    public const FORM_MESSAGES = [
        'cf7-inline' => 'import-content.note.cf7-inline',
        'cf7-missing' => 'import-content.note.cf7-missing',
        'cf7-limit' => 'import-content.note.cf7-limit',
        'cf7-twice' => 'import-content.note.cf7-twice',
        'cf7-old' => 'import-content.note.cf7-old',
        'cf7-in-part' => 'import-content.note.cf7-in-part',
        'cf7-moved' => 'import-content.note.cf7-moved',
        'cf7-total' => 'import-content.note.cf7-total',
    ];
    /** Forms on one page at most (as publishing takes them, Forms::MAX_FORMS). */
    private const MAX_FORMS = 5;
    /** Words that are a shortcode of Contact Form 7 and spaces only (a line, a paragraph of its own). */
    private const CF7_ALONE = '/^[\s\x{00A0}\x{3000}\x{200B}]*+(\[contact-form-7(?:\s[^\[\]]*+)?\])[\s\x{00A0}\x{3000}\x{200B}]*+$/uD';
    /** The shortcode Contact Form 7's block keeps in its HTML (in a <div>), as WordPress shows it. */
    private const CF7_SHORTCODE = '/\[contact-form-7(?=[\s\]])[^\[\]]*+\]/';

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
    /**
     * Where a theme's links and pictures are read from (part()): a name that is no one's (RFC 2606), so
     * that a link written from the root ("/about/") is told from one to another site, and never fetched.
     */
    public const THEME_BASE = 'https://theme.invalid';
    /** A theme's colours by the name of their slug, as WGE's section backgrounds (as wp-theme-core.mjs names the roles). */
    private const THEME_BACKGROUNDS = [
        'base' => 'none', 'background' => 'none', 'white' => 'none',
        'contrast' => 'inverse', 'foreground' => 'inverse', 'black' => 'inverse', 'dark' => 'inverse',
        'primary' => 'primary', 'accent' => 'primary', 'accent-1' => 'primary', 'secondary' => 'primary',
        'base-2' => 'subtle', 'tertiary' => 'subtle', 'subtle' => 'subtle', 'light' => 'subtle', 'surface' => 'subtle',
    ];
    /** WordPress's spacing presets by slug, as WGE's spaces (theme-import.md §3.3's steps). */
    private const THEME_GAPS = ['0' => 'none', '10' => 'xs', '20' => 'xs', '30' => 'sm', '40' => 'md', '50' => 'lg', '60' => 'xl', '70' => '2xl', '80' => '2xl'];
    /** Items of one menu at most. */
    private const MAX_NAV = 20;
    /** The social services' names, as their links say them (the rest as WordPress names them). */
    private const SOCIAL = ['x' => 'X', 'twitter' => 'X', 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'youtube' => 'YouTube', 'line' => 'LINE', 'tiktok' => 'TikTok', 'threads' => 'Threads', 'bluesky' => 'Bluesky', 'mastodon' => 'Mastodon', 'github' => 'GitHub', 'linkedin' => 'LinkedIn', 'pinterest' => 'Pinterest', 'mail' => 'メール', 'feed' => 'RSS'];

    /** The block-level tags of WordPress's wpautop. */
    private const AUTOP_BLOCKS ='(?:table|thead|tfoot|caption|col|colgroup|tbody|tr|td|th|div|dl|dd|dt|ul|ol|li|pre|form|map|area|blockquote|address|math|style|p|h[1-6]|hr|fieldset|legend|section|article|aside|hgroup|header|footer|nav|figure|figcaption|details|menu|summary)';

    /** @var array<string, list<string>> each component's excludes (schema.json) */
    private array $excludes = [];
    /** @var array<string, list<string>> the components a container takes, where it says (schema.json) */
    private array $children = [];
    /** @var array<string, string> each component's kind */
    private array $kinds = [];
    /** @var array<string, list<string>> the layouts' own components (schema.json "layout"): the kinds of layout each may stand in */
    private array $layoutKinds = [];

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
    /** The page's [gallery] and [playlist], written or not (MAX_LISTS). */
    private int $lists = 0;
    /** @var array<string, list<int>> the page's own attachments ("all", or of a kind: "audio", "video"), each found once a page */
    private array $own = [];
    /** @var array<int, list<int>>|null the attachments by the post they are attached to, in the export's order: made once */
    private ?array $byParent = null;
    /** Over all the pages made with this converter (one file's): never set back. */
    private int $fileExpanded = 0;
    private int $fileExpansions = 0;
    /**
     * A theme's part being made (part()), null for a post or a page: the site's name and pages, the
     * theme's parts and patterns the file may use, and which part this is.
     *
     * @var array{area: string, siteName: string, home: ?string, pages: list<array{href: string, title: string, key: string}>, menu: list<array{href: string, words: string}>, more: int, parts: array<string, array{markup: string, php: list<string>}>, patterns: array<string, array{markup: string, php: list<string>}>, self: string}|null
     */
    private ?array $theme = null;
    /** Where the blocks go in the page made: its Section's Stack for a post or a page, its Section for a theme's part. */
    private array $placeAt = [0, 0];
    /** @var array<string, true> the theme's parts and patterns being expanded now */
    private array $expandingTheme = [];
    /** The section's background a theme's part takes from its outermost group, or null. */
    private ?string $sectionBackground = null;
    /** The pattern or part ("pattern:slug") a theme's part is only, whose outermost group gives the section's background. */
    private ?string $outerKey = null;
    /** Menus made in this part, and whether one was made from the site's pages already. */
    private int $navs = 0;
    private bool $pagesNav = false;
    /** Whether a menu of this part was made of the export's newest navigation already (theme-import.md §14.2). */
    private bool $newestNav = false;
    /** @var array<string, true> notes said once in a part */
    private array $saidOnce = [];
    /** @var array<string, true> the components a layout holds once (Content, PostTitle, PostList) made in this template */
    private array $placedOnce = [];
    /** @var array<string, string> the sidebars a template puts in its Aside: the part's name here → the theme's part's slug */
    private array $sidebarNames = [];
    /** Block markup made components (markup(), T5): a part's, where no form is put (§2.5 of wp-plugin-data.md). */
    private bool $inPart = false;
    /** @var array<string, string> the forms put in the page being made, by name: the shortcode each was */
    private array $formsHere = [];
    /** @var list<array{id: ?int, name: ?string, placed: bool, kind: ?string}> every form of Contact Form 7 the page shows, put or not */
    private array $formRefs = [];
    /** The components of the forms put with this converter (one import's): never set back (ImportForms::MAX_PLACED). */
    private int $placedParts = 0;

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
        /** The forms of Contact Form 7 an import is sent with (wp-plugin-data.md §2.5), put where the content shows them; null: their shortcodes are words, as before */
        private readonly ?ImportForms $forms = null,
    ) {
        foreach ($format->schema()['components'] as $c) {
            $this->kinds[$c['name']] = $c['kind'];
            $this->excludes[$c['name']] = $c['excludes'] ?? [];
            if (isset($c['layout']['kinds'])) {
                $this->layoutKinds[$c['name']] = $c['layout']['kinds'];
            }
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
     * What carries over the pages made with this converter (one file's): the bytes and the reusable
     * blocks expanded over all of them, and the forms' components put. An import in steps
     * (ImportSteps, wp-import.md §13) keeps it after each request and gives it to the next one's
     * converter (resumeFile), so that a page converted there is made as it would be at once.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    public function fileState(): array
    {
        return [$this->fileExpanded, $this->fileExpansions, $this->placedParts];
    }

    /** @param array{0: int, 1: int, 2: int} $state as fileState gave it */
    public function resumeFile(array $state): void
    {
        [$this->fileExpanded, $this->fileExpansions, $this->placedParts] = array_map('intval', array_values($state) + [0, 0, 0]);
    }

    /**
     * The page: its title as its first heading (as the editor's new post), the featured picture,
     * then the content, then $tail as it is (ACF's table, wp-plugin-data.md §9.11). Throws when the
     * source made does not read back as it was written. $heading false: no heading of the title (a
     * post while the posts' layout is published: its PostTitle writes the title, classic-theme-import.md
     * §8.3 の 2); a post of no featured picture and no content is then its section and group alone.
     *
     * @param array{url: string, alt: string}|null $featured
     * @param list<array<string, mixed>> $tail
     * @return array{source: string, notes: list<array{kind: string, message: string, detail: string, near: string}>, images: list<array{url: string, alt: string, where: string, near: string}>}
     */
    public function page(string $title, string $content, string $width, ?array $featured, string $pageUrl, int $itemId, array $tail = [], bool $heading = true): array
    {
        $this->begin($pageUrl, $itemId);

        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $blocks = [];
        if ($featured !== null) {
            $blocks = $this->picture($featured['url'], $featured['alt'], null, 'featured');
        }
        $html = $this->toHtml($content);
        if (trim($html) !== '') {
            array_push($blocks, ...$this->convert($html));
        }
        array_push($blocks, ...$tail);

        $first = $heading ? [['type' => 'Heading', 'props' => ['level' => '1'], 'children' => [['type' => 'text', 'value' => $title]]]] : [];
        $page = static fn (array $children): array => ['type' => 'Section', 'props' => ['padding' => 'lg', 'width' => $width], 'children' => [['type' => 'Stack', 'props' => ['gap' => 'md'], 'children' => $children]]];
        [$doc, $oneByOne] = $this->made($page, $first, $blocks);
        return $this->finished($doc, $oneByOne);
    }

    /**
     * Block markup as the components a page of an export makes of it, without the page around them
     * (classic-theme-import.md §7 T5: a block widget's content, the front page's content within its
     * section mark): converted as page() converts a post's content, checked in a page of the same
     * shape (its Section and Stack), then written at the top level, each component as the page has it,
     * for the screen to place where it goes (a sidebar's part, the front page). Notes and pictures as
     * page() says them. Throws as page() does.
     *
     * @return array{source: string, notes: list<array{kind: string, message: string, detail: string, near: string}>, images: list<array{url: string, alt: string, where: string, near: string}>, oneByOne: bool}
     */
    public function markup(string $content): array
    {
        $this->begin('', 0);
        // A part's (a widget's, the header's, the footer's): Contact Form 7's forms stay words, said.
        $this->inPart = true;
        $html = $this->toHtml(str_replace(["\r\n", "\r"], "\n", $content));
        $blocks = trim($html) !== '' ? $this->convert($html) : [];
        $page = static fn (array $children): array => ['type' => 'Section', 'props' => ['padding' => 'lg', 'width' => 'normal'], 'children' => [['type' => 'Stack', 'props' => ['gap' => 'md'], 'children' => $children]]];
        [$doc, $oneByOne] = $this->made($page, [], $blocks);
        $made = $this->finished($doc, $oneByOne);
        $fragment = $this->format->parse('');
        $fragment->children = $doc->children[0]->children[0]->children ?? [];
        $source = $this->format->serializeCanonical($fragment);
        if ($this->format->serializeCanonical($this->format->parse($source)) !== $source) {
            throw new \RuntimeException('the blocks made do not read back as they were written');
        }
        return ['source' => $source] + $made;
    }

    /**
     * A theme's header or footer ($area "header" or "footer"; theme-import.md §11), from a part's block
     * markup: its blocks in a Section (the header's after a skip link), the theme's blocks as WGE has
     * them (the site's name, a menu of its pages, a group's row), what the part uses of the theme's
     * other parts and patterns put in. Notes and pictures as page() says them. With "navigations" (the
     * export's wp_navigation, WpThemeParts::readNavigations), the menus are made of them (navOf).
     *
     * @param array{siteName: string, home: ?string, pages: list<array{href: string, title: string, key: string}>, menu: list<array{href: string, words: string}>, more: int, parts: array<string, array{markup: string, php: list<string>}>, patterns: array<string, array{markup: string, php: list<string>}>, self: string} $theme
     * @return array{source: string, notes: list<array{kind: string, message: string, detail: string, near: string}>, images: list<array{url: string, alt: string, where: string, near: string}>, oneByOne: bool, empty: bool}
     */
    public function part(string $content, string $area, array $theme): array
    {
        $this->begin('', 0);
        $this->theme = ['area' => $area === 'footer' ? 'footer' : 'header'] + $theme;
        $this->placeAt = [0];
        $this->expandingTheme = [$theme['self'] => true];
        try {
            $html = $this->toHtml(str_replace(["\r\n", "\r"], "\n", $content));
            $blocks = trim($html) !== '' ? $this->convert($html) : [];
            $props = ['padding' => $this->theme['area'] === 'header' ? 'sm' : 'md'];
            if ($this->sectionBackground !== null && $this->sectionBackground !== 'none') {
                $props['background'] = $this->sectionBackground;
            }
            $section = static fn (array $children): array => ['type' => 'Section', 'props' => $props, 'children' => $children];
            [$doc, $oneByOne] = $this->made($section, [], $blocks);
            // The header's first: a link past it to the page's own content, as the starting sets' (patterns.md §3).
            if ($this->theme['area'] === 'header') {
                $this->format->insert($doc, [], 0, ['type' => 'SkipLink', 'children' => [['type' => 'text', 'value' => '本文へ移動']]]);
            }
            return $this->finished($doc, $oneByOne) + ['empty' => array_filter($blocks, static fn (array $b): bool => $b['type'] !== 'comment') === []];
        } finally {
            $this->theme = null;
            $this->placeAt = [0, 0];
            $this->expandingTheme = [];
        }
    }

    /**
     * A theme's template as a layout of $kind (post, posts, page, front; theme-import.md §12): its blocks
     * as part() makes a part's, the template's own (the post's text, title, date, terms and pager, the
     * list of posts and its title, the newest posts, the categories) as the layouts' parts where the kind
     * takes them; the header and footer left to the site's parts; a sidebar's part in an Aside, as a part
     * people make (its name in "sidebars": made with sidebar()). The Content at the top level, what stands
     * before and after it each in a Section. Not made (source null) where the kind's own part is missing
     * ("missing": its name) or where the layout would be the page's text alone ("plain").
     *
     * @param array{siteName: string, home: ?string, pages: list<array{href: string, title: string, key: string}>, menu: list<array{href: string, words: string}>, more: int, parts: array<string, array{markup: string, php: list<string>}>, patterns: array<string, array{markup: string, php: list<string>}>, self: string, skip: list<string>} $theme
     * @return array{source: ?string, notes: list<array>, images: list<array>, oneByOne: bool, missing: ?string, plain: bool, sidebars: array<string, string>}
     */
    public function template(string $content, string $kind, array $theme): array
    {
        $this->begin('', 0);
        $this->theme = ['area' => 'template', 'kind' => $kind] + $theme;
        $this->placeAt = [0];
        $this->expandingTheme = [$theme['self'] => true];
        try {
            $html = $this->toHtml(str_replace(["\r\n", "\r"], "\n", $content));
            $blocks = trim($html) !== '' ? $this->convert($html) : [];
            $own = ['posts' => 'PostList'][$kind] ?? 'Content';
            $none = ['source' => null, 'notes' => $this->notes, 'images' => $this->images, 'oneByOne' => false, 'plain' => false, 'sidebars' => []];
            if (!self::holds($blocks, $own)) {
                // (Too deep to be read where it stood, it is said so: the review of #200, information 4.)
                return ['missing' => $own, 'deep' => in_array('deep', array_column($this->notes, 'kind'), true)] + $none;
            }
            // A post's title: before its text where the template has none (classic-theme-import.md §3.7.8).
            if ($kind === 'post' && !self::holds($blocks, 'PostTitle')) {
                self::putBefore($blocks, 'Content', ['type' => 'PostTitle']);
                $this->note('theme-title-added');
            }
            $shown = array_values(array_filter($blocks, static fn (array $b): bool => $b['type'] !== 'comment'));
            if (in_array($kind, ['page', 'front'], true) && count($shown) === 1 && $shown[0]['type'] === 'Content') {
                return ['missing' => null, 'plain' => true] + $none;
            }
            // The page's text where the Content stands, at the top level; what is around it in Sections.
            $section = $kind === 'posts' ? [] : ['width' => 'narrow'];
            $nodes = [];
            $oneByOne = false;
            $run = [];
            $flush = function () use (&$run, &$nodes, &$oneByOne, $section): void {
                if (array_filter($run, static fn (array $b): bool => $b['type'] !== 'comment') !== []) {
                    [$doc, $one] = $this->made(static fn (array $c): array => ['type' => 'Section', 'props' => $section, 'children' => $c], [], $run);
                    array_push($nodes, ...$doc->children);
                    $oneByOne = $oneByOne || $one;
                }
                $run = [];
            };
            foreach ($blocks as $b) {
                if (!self::holds([$b], 'Content')) {
                    $run[] = $b;
                    continue;
                }
                $flush();
                $kids = $b['children'] ?? null;
                [$doc, $one] = $kids === null
                    ? $this->made(static fn (array $c): array => $b, [], [])
                    : $this->made(static fn (array $c): array => ['type' => $b['type'], 'props' => $b['props'] ?? []] + ['children' => $c], [], $kids);
                array_push($nodes, ...$doc->children);
                $oneByOne = $oneByOne || $one;
            }
            $flush();
            $doc = $this->format->parse('');
            $doc->children = $nodes;
            return $this->finished($doc, $oneByOne) + ['missing' => null, 'plain' => false, 'sidebars' => $this->sidebarNames];
        } finally {
            $this->theme = null;
            $this->placeAt = [0, 0];
            $this->expandingTheme = [];
        }
    }

    /**
     * A sidebar's part of a theme's template (a part whose slug says "sidebar") as the definition of a
     * part people make (theme-import.md §12.4): its blocks in a Stack, the theme's blocks as part() and
     * template() make them where a part may hold them (the newest posts, the categories); none of the
     * layouts' own.
     *
     * @return array{source: string, notes: list<array>, images: list<array>, oneByOne: bool, empty: bool}
     */
    public function sidebar(string $content, array $theme): array
    {
        $this->begin('', 0);
        $this->theme = ['area' => 'sidebar', 'kind' => null] + $theme;
        $this->placeAt = [0];
        $this->expandingTheme = [$theme['self'] => true];
        try {
            $html = $this->toHtml(str_replace(["\r\n", "\r"], "\n", $content));
            $blocks = trim($html) !== '' ? $this->convert($html) : [];
            [$doc, $oneByOne] = $this->made(static fn (array $c): array => ['type' => 'Stack', 'props' => ['gap' => 'lg'], 'children' => $c], [], $blocks);
            return $this->finished($doc, $oneByOne) + ['empty' => array_filter($blocks, static fn (array $b): bool => $b['type'] !== 'comment') === []];
        } finally {
            $this->theme = null;
            $this->placeAt = [0, 0];
            $this->expandingTheme = [];
        }
    }

    /** Whether one of $blocks, or one inside them, is a $type. */
    private static function holds(array $blocks, string $type): bool
    {
        foreach ($blocks as $b) {
            if (($b['type'] ?? null) === $type || (is_array($b['children'] ?? null) && self::holds($b['children'], $type))) {
                return true;
            }
        }
        return false;
    }

    /** $node put before the first $type in $blocks (where it is, in the box that holds it). */
    private static function putBefore(array &$blocks, string $type, array $node): bool
    {
        foreach ($blocks as $i => &$b) {
            if (($b['type'] ?? null) === $type) {
                array_splice($blocks, $i, 0, [$node]);
                return true;
            }
            if (is_array($b['children'] ?? null) && self::putBefore($b['children'], $type, $node)) {
                return true;
            }
        }
        unset($b);
        return false;
    }

    /** The state of one page made set back. */
    private function begin(string $pageUrl, int $itemId): void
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
        $this->lists = 0;
        $this->own = [];
        $this->nonce = bin2hex(random_bytes(6));
        $this->pageUrl = $pageUrl;
        $this->itemId = $itemId;
        $this->theme = null;
        $this->placeAt = [0, 0];
        $this->expandingTheme = [];
        $this->sectionBackground = null;
        $this->outerKey = null;
        $this->navs = 0;
        $this->pagesNav = false;
        $this->newestNav = false;
        $this->saidOnce = [];
        $this->placedOnce = [];
        $this->sidebarNames = [];
        $this->inPart = false;
        $this->formsHere = [];
        $this->formRefs = [];
    }

    /**
     * The document of $blocks in the page's container ($wrap of the blocks, after $first), all in one
     * insert checked once (inserting one by one takes time with the square of their number). Refused,
     * each block is checked alone and made to fit, then all go in again; refused together, one by one.
     *
     * @return array{0: Document, 1: bool} the document, and whether its blocks went in one by one
     */
    private function made(\Closure $wrap, array $first, array $blocks): array
    {
        $doc = $this->format->parse('');
        try {
            $this->format->insert($doc, [], 0, $wrap([...$first, ...$blocks]));
            return [$doc, false];
        } catch (EditError $refused) {
            if ($refused->errorCode === 'E_TOO_MANY') {
                throw new ContentTooBig('too-many');
            }
        }
        // Something refused: each block checked alone in a page of the same shape, what is refused
        // made to fit (a container's blocks, or its words), then all in one insert again.
        $alone = static fn (array $block): array => $wrap([...$first, $block]);
        $fitted = [];
        foreach ($blocks as $block) {
            array_push($fitted, ...$this->fitted($block, $alone));
        }
        $doc = $this->format->parse('');
        try {
            $this->format->insert($doc, [], 0, $wrap([...$first, ...$fitted]));
            return [$doc, false];
        } catch (EditError $again) {
            if ($again->errorCode === 'E_TOO_MANY') {
                throw new ContentTooBig('too-many');
            }
        }
        // Refused together, not alone (a rule over the whole page): one by one, for few blocks only.
        if (count($blocks) > self::MAX_ONE_BY_ONE) {
            throw new \RuntimeException('a page refused as a whole, of too many blocks to put in one by one');
        }
        $doc = $this->format->parse('');
        $this->format->insert($doc, [], 0, $wrap($first));
        $at = count($first);
        foreach ($blocks as $block) {
            $this->place($doc, $block, $at);
        }
        return [$doc, true];
    }

    /**
     * The page's source, checked: within what the parser reads, and read back as it was written.
     *
     * @return array{source: string, notes: list<array>, images: list<array>, oneByOne: bool}
     */
    /**
     * Whether $source is as a page this makes is checked (finished): within the bytes the parser
     * reads, UTF-8, read back as it was written. For a page kept by an import in steps, read back
     * from the data folder before it is written (wp-import.md §13.1).
     */
    public function readsBack(string $source): bool
    {
        if (strlen($source) > $this->format->schema()['limits']['bytes'] || !mb_check_encoding($source, 'UTF-8')) {
            return false;
        }
        try {
            return $this->format->serializeCanonical($this->format->parse($source)) === $source;
        } catch (\Throwable) {
            return false;
        }
    }

    private function finished(Document $doc, bool $oneByOne): array
    {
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
            $this->notes[] = ['kind' => 'more', 'message' => Words::keep(self::MESSAGES['more']), 'detail' => Words::keep('import-content.detail.places', ['count' => $this->dropped]), 'near' => ''];
        }
        if ($this->forms === null) {
            return ['source' => $source, 'notes' => $this->notes, 'images' => $this->images, 'oneByOne' => $oneByOne];
        }
        // The forms put are those the page has (one refused where it stood was made words: fitted, place).
        $here = [];
        ImportForms::namesIn($doc, $here);
        foreach ($this->formRefs as $n => $ref) {
            if ($ref['placed'] && !isset($here[$ref['name']])) {
                $this->formRefs[$n] = ['placed' => false, 'kind' => 'invalid'] + $ref;
            }
        }
        return ['source' => $source, 'notes' => $this->notes, 'images' => $this->images, 'oneByOne' => $oneByOne, 'forms' => $this->formRefs];
    }

    /**
     * $block as it may go in a page, checked alone in one of the same shape: itself; refused, a
     * container's blocks each made to fit (deeper than the format reads, its outer level goes and
     * it is said), or its words (said). Past the parts a page may have, the page is not made.
     *
     * @param \Closure(array): array $alone the page of the same shape with only this block
     * @return list<array>
     */
    private function fitted(array $block, \Closure $alone): array
    {
        try {
            $this->format->insert($this->format->parse(''), [], 0, $alone($block));
            return [$block];
        } catch (EditError $e) {
            if ($e->errorCode === 'E_TOO_MANY') {
                throw new ContentTooBig('too-many');
            }
            $error = $e;
        }
        // A form of Contact Form 7 refused is never taken apart: its shortcode's words (formWords).
        if (($this->kinds[$block['type']] ?? '') === 'container' && $block['type'] !== 'Form') {
            if ($error->errorCode === 'E_TOO_DEEP' && !$this->deepSaid) {
                $this->note('deep');
                $this->deepSaid = true;
            }
            $out = [];
            foreach ($block['children'] ?? [] as $child) {
                if (in_array($this->kinds[$child['type']] ?? '', ['text'], true) && isset($this->children[$block['type']])) {
                    $child = ['type' => 'Text', 'children' => $child['children'] ?? []];
                }
                array_push($out, ...$this->fitted($child, $alone));
            }
            return $out;
        }
        $this->note('invalid', Words::keep('import-content.detail.component', ['part' => $block['type'], 'code' => $error->errorCode]));
        $words = $this->formWords($block);
        return $words !== '' ? [['type' => 'Text', 'children' => [['type' => 'text', 'value' => $words]]]] : [];
    }

    /** The words a block refused becomes: a form of Contact Form 7, the shortcode it was; else what it says. */
    private function formWords(array $block): string
    {
        if ($block['type'] === 'Form') {
            return $this->formsHere[$block['props']['name'] ?? ''] ?? '';
        }
        return isset($block['children']) ? self::plain($block['children']) : '';
    }

    // ------------------------------------------------------------ blocks and the classic editor's text

    /** The content as one piece of HTML: blocks put together (a few as placeholders), or the classic text with its paragraphs. */
    private function toHtml(string $content): string
    {
        $tree = $this->parseBlocks($content);
        // A header's or footer's outermost ground is its section's (a template's and a sidebar's are said).
        if ($this->theme !== null && in_array($this->theme['area'], ['header', 'footer'], true)) {
            $this->takeBackground($tree);
        }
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
        // A theme's part: its own blocks (the site's name, a menu, a row) as WGE has them.
        if ($this->theme !== null && ($html = $this->themeBlock($block, $expand)) !== null) {
            return $html;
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
        // Contact Form 7's block (wp-plugin-data.md §2.5): its form where the import was sent the forms,
        // its words in a part's markup (T5). Without either, a plugin's block as before.
        if ($name === 'contact-form-7/contact-form-selector' && ($this->forms !== null || $this->inPart)) {
            return $this->placeholder('cf7', self::cf7Words($block['attrs'], $inner()));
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

    // ------------------------------------------------------------ a theme's parts (theme-import.md §11)

    /**
     * A theme's own block as HTML for later (placeholders the walk reads), or null for any other: the
     * site's name, its logo and tagline (said), a menu and the site's pages, social links, another part
     * or a pattern put in, and a group (its row or column kept; its background said where the section
     * did not take it).
     */
    private function themeBlock(array $block, int $expand): ?string
    {
        // A template's own blocks, and a sidebar's (theme-import.md §12.4): never a header's or footer's.
        if (in_array($this->theme['area'], ['template', 'sidebar'], true) && ($html = $this->templateBlock($block, $expand)) !== null) {
            return $html;
        }
        $a = $block['attrs'];
        switch ($block['name']) {
            case 'core/site-title':
                return $this->placeholder('theme', 'site-title', ($a['isLink'] ?? true) === false ? 'text' : 'link');
            case 'core/site-logo':
                return $this->placeholder('note', 'theme-logo');
            case 'core/site-tagline':
                return $this->placeholder('note', 'theme-tagline');
            case 'core/navigation':
                return $this->placeholder('theme', 'navigation', (string) json_encode($this->navOf($block), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            case 'core/page-list':
                return $this->placeholder('theme', 'navigation', (string) json_encode(['items' => [], 'pages' => true, 'label' => '', 'notes' => []]));
            case 'core/social-links':
                return $this->placeholder('theme', 'social', (string) json_encode($this->socialOf($block), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            case 'core/template-part':
                return $this->expandTheme('part', is_string($a['slug'] ?? null) ? $a['slug'] : '', $expand);
            case 'core/pattern':
                return $this->expandTheme('pattern', is_string($a['slug'] ?? null) ? $a['slug'] : '', $expand);
            case 'core/group':
                $html = '';
                foreach ($block['inner'] as $x) {
                    $html .= is_string($x) ? $x : $this->blockHtml($x, $expand);
                }
                $background = self::backgroundOf($a);
                $said = $background === null ? '' : $this->placeholder('note', 'theme-color', $background[1]);
                $layout = self::layoutOf($a);
                return $said . ($layout === null ? $html : $this->placeholder('group', (string) json_encode($layout), '', $html));
        }
        return null;
    }

    /**
     * A template's block as HTML for later, or null where it is not a template's own (theme-import.md
     * §12.4): the layouts' parts (placeholders "layout", each with the block it came from), the header's
     * and footer's parts left out, a sidebar's part as the part people make it becomes.
     */
    private function templateBlock(array $block, int $expand): ?string
    {
        $a = $block['attrs'];
        $name = $block['name'];
        $part = fn (string $type, array $props = []): string => $this->placeholder('layout', $type, (string) json_encode(['props' => $props, 'block' => $name], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        // A site without a blog has no posts to list (as WordPress's own lists, said where they stood).
        if (($this->theme['blog'] ?? true) !== true && in_array($name, ['core/query', 'core/latest-posts', 'core/categories', 'core/tag-cloud'], true)) {
            return $this->placeholder('note', 'dynamic', $name);
        }
        switch ($name) {
            case 'core/post-content':
                return $part('Content');
            case 'core/post-title':
                return $part('PostTitle');
            case 'core/post-date':
                return $part('PostDate');
            case 'core/post-terms':
                $kind = ['category' => 'categories', 'post_tag' => 'tags'][is_string($a['term'] ?? null) ? $a['term'] : ''] ?? null;
                return $kind === null ? $this->placeholder('note', 'dynamic', $name) : $part('PostTerms', ['kind' => $kind]);
            case 'core/post-navigation-link':
            case 'core/post-navigation':
                return $part('PostPager');
            case 'core/query-title':
                return $part('ListTitle');
            case 'core/query':
                return $this->query($block, $expand);
            case 'core/latest-posts':
                $grid = ($a['postLayout'] ?? null) === 'grid';
                $picture = ($a['displayFeaturedImage'] ?? null) === true;
                return $part('RecentPosts', self::listLook($grid, self::whole($a['columns'] ?? null, 2, 3, 3), $picture, false) + ['count' => (string) self::whole($a['postsToShow'] ?? null, 1, 20, 5)]);
            case 'core/categories':
                return $part('TermList', ['kind' => 'categories']);
            case 'core/tag-cloud':
                return $part('TermList', ['kind' => ($a['taxonomy'] ?? null) === 'category' ? 'categories' : 'tags']);
            case 'core/template-part':
                $slug = is_string($a['slug'] ?? null) ? $a['slug'] : '';
                $tag = is_string($a['tagName'] ?? null) ? strtolower($a['tagName']) : '';
                // The site's header and footer are its own parts (§11): not in a layout. Another of the
                // theme's (named so, "header-large-title", or put as one) said once; a part whose name
                // only holds the word ("post-footer", "entry-header") is put in as any other.
                if (in_array($slug, $this->theme['skip'] ?? [], true)) {
                    return '';
                }
                if (preg_match('/^(header|footer)/', $slug) === 1 || in_array($tag, ['header', 'footer'], true)) {
                    return $this->theme['area'] === 'template' ? $this->placeholder('note', 'theme-header-footer', $slug) : '';
                }
                if ($this->theme['area'] === 'template' && str_contains($slug, 'sidebar')) {
                    return $this->sidebarPlace($slug, $expand);
                }
                return null;
        }
        return null;
    }

    /**
     * A query loop (core/query) as a list of posts: the page's own (inherit, a list's layout: PostList) or
     * a set number of the newest (RecentPosts), its look from its post template; what else it holds put
     * in, its post template's blocks, pages and "nothing found" not (said once for the list).
     */
    private function query(array $block, int $expand): string
    {
        $a = $block['attrs'];
        $query = is_array($a['query'] ?? null) ? $a['query'] : [];
        $own = ($query['inherit'] ?? false) === true && ($this->theme['kind'] ?? null) === 'posts';
        $template = self::firstBlock($block['inner'], 'core/post-template');
        $look = is_array($template['attrs']['layout'] ?? null) ? $template['attrs']['layout'] : [];
        $grid = ($look['type'] ?? null) === 'grid';
        $picture = $template !== null && self::firstBlock($template['inner'], 'core/post-featured-image') !== null;
        $props = self::listLook($grid, self::whole($look['columnCount'] ?? null, 2, 3, 3), $picture, $own);
        if (!$own) {
            $props['count'] = (string) self::whole($query['perPage'] ?? null, 1, 20, 5);
        }
        $list = $this->placeholder('layout', $own ? 'PostList' : 'RecentPosts', (string) json_encode(['props' => $props, 'block' => 'core/query']));
        $html = $this->placeholder('note', 'theme-post-template');
        $put = false;
        foreach ($block['inner'] as $x) {
            if (is_string($x)) {
                $html .= $x;
            } elseif ($x['name'] === 'core/post-template') {
                $html .= $put ? '' : $list;
                $put = true;
            } elseif (!in_array($x['name'], ['core/query-pagination', 'core/query-no-results'], true)) {
                $html .= $this->blockHtml($x, $expand);
            }
        }
        return $html . ($put ? '' : $list);
    }

    /** A list's look: cards in columns, or rows (titles alone where neither a grid nor pictures, for the newest). */
    private static function listLook(bool $grid, int $columns, bool $picture, bool $own): array
    {
        if ($grid) {
            return ['view' => 'cards', 'columns' => (string) $columns, 'thumb' => $picture ? 'top' : 'none'];
        }
        if (!$picture && !$own) {
            return ['view' => 'titles'];
        }
        return ['view' => 'rows', 'thumb' => $picture ? 'start' : 'none'];
    }

    /** A whole number of a block's attributes within [min, max] (else $default). */
    private static function whole(mixed $v, int $min, int $max, int $default): int
    {
        // (Within the range before it is made whole: a float past PHP's integers has no whole value.)
        return is_int($v) || (is_float($v) && is_finite($v)) ? (int) max($min, min($max, round((float) $v))) : $default;
    }

    /** The first block named $name in $items (blocks and HTML), looked for inside the blocks too. */
    private static function firstBlock(array $items, string $name): ?array
    {
        foreach ($items as $x) {
            if (!is_array($x)) {
                continue;
            }
            if ($x['name'] === $name) {
                return $x;
            }
            $found = self::firstBlock($x['inner'], $name);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /**
     * A template's sidebar part: an Aside holding the part people make of it (its name from the slug,
     * kept in sidebarNames to be made with sidebar()); a part not chosen, said; a name the site's parts
     * cannot have, the part put in where it stands (said).
     */
    private function sidebarPlace(string $slug, int $expand): string
    {
        if (!isset($this->theme['parts'][$slug])) {
            return $this->placeholder('note', 'theme-part-missing', $slug);
        }
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($slug)), '-');
        // One Aside a sidebar in a layout; a name the site's parts cannot have, or one past MAX_SIDEBARS, put in.
        if (isset($this->sidebarNames[$name])) {
            // (Said once however many times it is put again.)
            if (isset($this->saidOnce['sidebar-again'])) {
                return '';
            }
            $this->saidOnce['sidebar-again'] = true;
            return $this->placeholder('note', 'theme-sidebar', $slug);
        }
        if (preg_match('/^[a-z][a-z0-9-]{0,39}$/D', $name) !== 1 || count($this->sidebarNames) >= self::MAX_SIDEBARS) {
            return $this->placeholder('note', 'theme-sidebar', $slug) . $this->expandTheme('part', $slug, $expand);
        }
        $this->sidebarNames[$name] = $slug;
        return $this->placeholder('layout', 'Aside', (string) json_encode(['props' => ['name' => $name], 'block' => 'core/template-part']));
    }

    /**
     * What a theme's part or pattern ($kind) holds, put in its place as HTML (MAX_EXPAND deep at most,
     * never inside itself, counted as reusable blocks are), or a note that it was not chosen. What PHP a
     * pattern had is said where it is put.
     */
    private function expandTheme(string $kind, string $slug, int $expand): string
    {
        $found = $this->theme[$kind === 'part' ? 'parts' : 'patterns'][$slug] ?? null;
        $key = $kind . ':' . $slug;
        $missing = $kind === 'part' ? 'theme-part-missing' : 'theme-pattern-missing';
        if ($found === null) {
            return $this->placeholder('note', $missing, $slug);
        }
        if (isset($this->expandingTheme[$key]) || $expand >= self::MAX_EXPAND) {
            return $this->placeholder('note', $missing, Words::keep('import-content.detail.too-deep', ['slug' => $slug]));
        }
        if (++$this->expansions > self::MAX_EXPANSIONS) {
            throw new ContentTooBig('too-big');
        }
        if (++$this->fileExpansions > self::MAX_EXPANSIONS_FILE) {
            throw new ContentTooBig('too-big-file');
        }
        $this->grow(strlen($found['markup']));
        $this->expandingTheme[$key] = true;
        $html = '';
        foreach (array_values(array_unique($found['php'])) as $snippet) {
            $html .= $this->placeholder('note', 'theme-php', $slug . ': ' . $snippet);
        }
        $tree = $this->parseBlocks(str_replace(["\r\n", "\r"], "\n", $found['markup']));
        // The part was only this pattern (a theme of WordPress 6.5 on): the section's background is in it.
        if ($this->outerKey === $key) {
            $this->outerKey = null;
            $this->takeBackground($tree);
        }
        foreach ($tree as $b) {
            $html .= $b['name'] === null && trim(strip_tags($b['inner'][0] ?? '')) !== '' ? self::autop($b['inner'][0]) : $this->blockHtml($b, $expand + 1);
        }
        unset($this->expandingTheme[$key]);
        return $html;
    }

    /**
     * The section's background from the outermost groups that hold everything of the part (the first of
     * them that has one, as WGE's section colours name it), taken off that group so that it is not said
     * again; a part that is a pattern or another part only, from its first blocks when it is put in.
     *
     * @param list<array|string> $items blocks (and the HTML between them)
     */
    private function takeBackground(array &$items): void
    {
        $only = null;
        foreach ($items as $k => $x) {
            $shown = is_array($x) ? ($x['name'] !== null || trim(strip_tags(implode('', array_filter($x['inner'], 'is_string')))) !== '') : trim(strip_tags($x)) !== '';
            if (!$shown) {
                continue;
            }
            if ($only !== null) {
                return;
            }
            $only = $k;
        }
        if ($only === null || !is_array($items[$only])) {
            return;
        }
        $block = $items[$only];
        if (in_array($block['name'], ['core/pattern', 'core/template-part'], true)) {
            $slug = $block['attrs']['slug'] ?? null;
            $this->outerKey = is_string($slug) ? ($block['name'] === 'core/pattern' ? 'pattern:' : 'part:') . $slug : null;
            return;
        }
        if ($block['name'] !== 'core/group') {
            return;
        }
        $background = self::backgroundOf($block['attrs']);
        if ($background === null) {
            $this->takeBackground($items[$only]['inner']);
            return;
        }
        $section = $background[0] === 'slug' ? (self::THEME_BACKGROUNDS[$background[1]] ?? null) : null;
        if ($section !== null) {
            $this->sectionBackground = $section;
            unset($items[$only]['attrs']['backgroundColor'], $items[$only]['attrs']['gradient']);
            if (is_array($items[$only]['attrs']['style']['color'] ?? null)) {
                unset($items[$only]['attrs']['style']['color']['background'], $items[$only]['attrs']['style']['color']['gradient']);
            }
        }
    }

    /**
     * A block's background as WordPress keeps it: ["slug", a colour of the theme's palette] or
     * ["value", what was written (a colour), or a gradient (the word, kept)]; null for none.
     *
     * @return array{0: string, 1: string|array{word: string, with: array<string, mixed>}}|null
     */
    private static function backgroundOf(array $a): ?array
    {
        $slug = $a['backgroundColor'] ?? null;
        if (is_string($slug) && trim($slug) !== '') {
            return preg_match('/^[A-Za-z0-9_-]{1,60}$/D', $slug) === 1 ? ['slug', strtolower($slug)] : ['value', mb_substr(trim(self::utf8($slug)), 0, 60)];
        }
        $style = $a['style']['color']['background'] ?? null;
        if (is_string($style) && trim($style) !== '') {
            if (preg_match('/^\s*(?:var:preset\|color\|([A-Za-z0-9_-]{1,60})|var\(--wp--preset--color--([A-Za-z0-9_-]{1,60})\))\s*$/D', $style, $m) === 1) {
                return ['slug', strtolower($m[1] !== '' ? $m[1] : $m[2])];
            }
            return ['value', mb_substr(trim(self::utf8($style)), 0, 60)];
        }
        if (isset($a['gradient']) || isset($a['style']['color']['gradient'])) {
            return ['value', Words::keep('import-content.detail.gradient')];
        }
        return null;
    }

    /**
     * A group's layout as a Stack's attributes when it is a row or a column (WordPress's "flex"), else
     * null (its blocks are put in as they are, as a post's group). A row wraps whatever it said (WGE's
     * rows do; one that does not would run off a phone's screen).
     *
     * @return array<string, string>|null
     */
    private static function layoutOf(array $a): ?array
    {
        $layout = $a['layout'] ?? null;
        if (!is_array($layout) || ($layout['type'] ?? null) !== 'flex') {
            return null;
        }
        $justify = is_string($layout['justifyContent'] ?? null) ? $layout['justifyContent'] : '';
        if (($layout['orientation'] ?? null) === 'vertical') {
            $props = ['direction' => 'vertical'];
            $align = ['left' => 'start', 'center' => 'center', 'right' => 'end', 'stretch' => 'stretch'][$justify] ?? null;
            if ($align !== null) {
                $props['align'] = $align;
            }
        } else {
            $props = ['direction' => 'horizontal'];
            $to = ['center' => 'center', 'right' => 'end', 'space-between' => 'between'][$justify] ?? null;
            if ($to !== null) {
                $props['justify'] = $to;
            }
            $vertical = is_string($layout['verticalAlignment'] ?? null) ? $layout['verticalAlignment'] : 'center';
            $props['align'] = ['top' => 'start', 'bottom' => 'end', 'stretch' => 'stretch'][$vertical] ?? 'center';
        }
        $gap = $a['style']['spacing']['blockGap'] ?? null;
        if (is_string($gap) && preg_match('/^\s*(?:var:preset\|spacing\|([0-9]{1,2})|var\(--wp--preset--spacing--([0-9]{1,2})\)|(0)(?:px|rem|em)?)\s*$/D', $gap, $m) === 1) {
            $space = self::THEME_GAPS[($m[1] ?? '') . ($m[2] ?? '') . ($m[3] ?? '')] ?? null;
            if ($space !== null) {
                $props['gap'] = $space;
            }
        }
        return $props;
    }

    /**
     * A navigation block's links as the theme wrote them (their words and addresses; a submenu's own
     * link and then its items), whether it lists the site's pages, its name, and what in it is not a
     * link (said). MAX_NAV × 5 links read at most.
     *
     * With the export's navigations (wp_navigation; theme-import.md §14), in WordPress's order: the one
     * the block names ("ref", or the old "navigationMenuId"; one not there said), else the links written
     * in it, else the newest navigation (once in a part), else the site's pages. A navigation's own blocks
     * are read as the theme's are, never a navigation in it; the old site's addresses in it as the theme's
     * address of them (oldToTheme). Its name: the block's, else the navigation's title it names.
     *
     * @return array{items: list<array{label: string, url: string, shown?: string, home?: bool}>, pages: bool, label: string, notes: list<array{kind: string, detail: string|array<string, mixed>}>, post?: true, newest?: true}
     */
    private function navOf(array $block): array
    {
        $out = ['items' => [], 'pages' => false, 'label' => self::label($block['attrs']['ariaLabel'] ?? ''), 'notes' => []];
        $said = [];
        $inner = $block['inner'];
        $navs = $this->theme['navigations'] ?? null;
        $old = null;
        if (is_array($navs)) {
            $a = $block['attrs'];
            $ref = self::navRef($a['ref'] ?? $a['navigationMenuId'] ?? null);
            $post = null;
            if ($ref !== null) {
                // The navigation named, not the links written (WordPress reads them only without one).
                $inner = [];
                $post = $navs['posts'][$ref] ?? null;
                if ($post === null) {
                    $said['theme-nav-ref'] = ['kind' => 'theme-nav-ref', 'detail' => Words::keep('import-content.detail.number', ['id' => $ref])];
                } else {
                    $inner = $this->parseBlocks($post['markup']);
                    if ($out['label'] === '') {
                        $out['label'] = self::label($post['title']);
                    }
                }
            }
            if (!self::named($inner) && $navs['newest'] !== null && !$this->newestNav) {
                $this->newestNav = true;
                $post = $navs['posts'][$navs['newest']];
                $inner = $this->parseBlocks($post['markup']);
                $out['newest'] = true;
            }
            if ($post !== null && self::named($inner)) {
                // (Its title said on one line without what turns the words' direction, as theme-nav-link's detail.)
                $said['theme-nav-post:' . $post['id']] = ['kind' => 'theme-nav-post', 'detail' => Words::keep('import-content.detail.navigation', ['title' => self::unturned(self::label($post['title'])), 'id' => $post['id']])];
                $out['post'] = true;
                $old = $navs;
            }
        }
        $walk = function (array $inner) use (&$walk, &$out, &$said, $old): void {
            foreach ($inner as $b) {
                if (!is_array($b) || $b['name'] === null) {
                    continue;
                }
                $a = $b['attrs'];
                $name = $b['name'];
                if (in_array($name, ['core/navigation-link', 'core/navigation-submenu', 'core/home-link'], true) && count($out['items']) >= self::MAX_NAV * 5) {
                    $said['theme-nav-many'] ??= ['kind' => 'theme-nav-many', 'detail' => ''];
                    continue;
                }
                if ($name === 'core/navigation-link' || $name === 'core/navigation-submenu') {
                    $url = is_string($a['url'] ?? null) ? trim($a['url']) : '';
                    $theirs = $old === null ? $url : self::oldToTheme($url, $old);
                    $out['items'][] = ['label' => self::label($a['label'] ?? ''), 'url' => $theirs] + ($theirs !== $url ? ['shown' => mb_substr(self::utf8($url), 0, 200)] : []);
                    if ($name === 'core/navigation-submenu') {
                        $said['theme-submenu'] ??= ['kind' => 'theme-submenu', 'detail' => ''];
                        $walk($b['inner']);
                    }
                } elseif ($name === 'core/home-link') {
                    $out['items'][] = ['label' => self::label($a['label'] ?? ''), 'url' => '/', 'home' => true];
                } elseif ($name === 'core/page-list') {
                    $out['pages'] = true;
                } elseif ($name !== 'core/spacer') {
                    $said['dynamic:' . $name] ??= ['kind' => 'dynamic', 'detail' => $name];
                }
            }
        };
        $walk($inner);
        $out['notes'] = array_values($said);
        return $out;
    }

    /** A navigation's number as a block names it (an integer, or its digits written as words), or null. */
    private static function navRef(mixed $ref): ?int
    {
        if (is_int($ref)) {
            return $ref > 0 ? $ref : null;
        }
        return is_string($ref) && preg_match('/^[1-9][0-9]{0,17}$/D', $ref) === 1 ? (int) $ref : null;
    }

    /** Whether blocks read have a block in them (WordPress's "empty" navigation has none: only spaces or HTML). */
    private static function named(array $blocks): bool
    {
        foreach ($blocks as $b) {
            if (is_array($b) && $b['name'] !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * An address of a navigation's link (theme-import.md §14.4) that menuHref would find a page of by its
     * path, as the theme's address of that path: one on the old site (the export's hosts, www. or not, http
     * or https) under its folder ("https://old.example.com/wp/about/#team" → "/about/#team"), and one written
     * relative, from the root or on the theme's own host, each with its dots made plain ("..", ".", their
     * %2e). One of these with a query ("?page_id=12", however written: menuHref reads the path alone, which
     * made the top page of it) or out of the folder (through ".." too) as "#": found by its words only (the
     * review of #251, L-1). Another site's, a mail's, a telephone's, a script's and "#…" as they are.
     *
     * @param array{hosts: list<string>, basePath: string} $old
     */
    private static function oldToTheme(string $url, array $old): string
    {
        if ($url === '' || str_starts_with($url, '#')) {
            return $url;
        }
        $absolute = preg_match('#^(?:https?:)?//#i', $url) === 1;
        if (!$absolute && preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $url) === 1) {
            return $url;
        }
        $theme = (string) parse_url(self::THEME_BASE, PHP_URL_HOST);
        $base = '';
        if ($absolute) {
            $parts = parse_url(str_starts_with($url, '//') ? 'https:' . $url : $url);
            $host = is_array($parts) ? (string) preg_replace('/^www\./', '', strtolower((string) ($parts['host'] ?? ''))) : '';
            if ($host === '' || ($host !== $theme && !in_array($host, $old['hosts'], true))) {
                return $url;
            }
            $base = $host === $theme ? '' : $old['basePath'];
        } else {
            // As menuHref reads it: from the theme's root.
            $parts = parse_url(self::THEME_BASE . '/' . ltrim($url, '/'));
        }
        if (!is_array($parts) || str_contains(explode('#', $url, 2)[0], '?')) {
            return '#';
        }
        $path = self::plainPath((string) ($parts['path'] ?? '/'));
        if ($base !== '' && $path !== $base && !str_starts_with($path, $base . '/')) {
            return '#';
        }
        $path = substr($path, strlen($base));
        $fragment = (string) ($parts['fragment'] ?? '');
        return ($path === '' ? '/' : $path) . ($fragment !== '' ? '#' . $fragment : '');
    }

    /** A path from the root with its "." and ".." (and their %2e) taken as a browser takes them ("/wp/../a/" → "/a/"). */
    private static function plainPath(string $path): string
    {
        $segments = explode('/', str_ireplace('%2e', '.', $path));
        $out = [];
        foreach ($segments as $segment) {
            if ($segment === '..') {
                if (count($out) > 1) {
                    array_pop($out);
                }
            } elseif ($segment !== '.') {
                $out[] = $segment;
            }
        }
        $last = end($segments);
        return implode('/', $out) . ($last === '.' || $last === '..' ? '/' : '');
    }

    /**
     * A social links block's links: each one's words (its label, or the service's name) and address.
     *
     * @return list<array{label: string, url: string}>
     */
    private function socialOf(array $block): array
    {
        $links = [];
        foreach ($block['inner'] as $b) {
            if (!is_array($b) || $b['name'] !== 'core/social-link' || count($links) >= self::MAX_NAV) {
                continue;
            }
            $a = $b['attrs'];
            $service = is_string($a['service'] ?? null) ? strtolower(mb_substr($a['service'], 0, 40)) : '';
            $label = self::label($a['label'] ?? '');
            $links[] = ['label' => $label !== '' ? $label : (self::SOCIAL[$service] ?? ($service !== '' ? ucfirst($service) : 'リンク')), 'url' => is_string($a['url'] ?? null) ? trim($a['url']) : ''];
        }
        return $links;
    }

    /** A placeholder of a theme's block as components ("site-title", "navigation", "social"). */
    private function fromTheme(string $what, string $data): array
    {
        if ($this->theme === null) {
            return [];
        }
        switch ($what) {
            case 'site-title':
                $name = $this->theme['siteName'];
                if ($name === '') {
                    $this->noteOnce('theme-no-name');
                    $name = 'サイト名';
                }
                $words = [['type' => 'text', 'value' => $name]];
                $home = $this->theme['home'];
                return [['type' => 'Text', 'props' => ['size' => 'lg'], 'children' => $data === 'link' && $home !== null ? [['type' => 'Link', 'props' => ['href' => $home], 'children' => $words]] : $words]];
            case 'navigation':
                $nav = json_decode($data, true);
                return is_array($nav) ? $this->menu($nav) : [];
            case 'social':
                $links = json_decode($data, true);
                return is_array($links) ? $this->social($links) : [];
        }
        return [];
    }

    /**
     * A menu of the theme's links that go somewhere here (a page of the site, another site, mail);
     * without one, of the site's pages (WordPress keeps a menu's items in its database, not in the
     * theme): once in a part, the next such menu said and left out. The header's first menu folds on
     * a phone, the others are lists; each is named (WordPress's name, or one of WGE's).
     */
    private function menu(array $nav): array
    {
        foreach ($nav['notes'] ?? [] as $n) {
            $this->note((string) $n['kind'], is_array($n['detail']) ? $n['detail'] : (string) $n['detail']);
        }
        $links = [];
        foreach ($nav['items'] ?? [] as $item) {
            $label = (string) ($item['label'] ?? '');
            $url = (string) ($item['url'] ?? '');
            $to = ($item['home'] ?? false) === true ? ($this->theme['home'] === null ? null : [$this->theme['home'], 'トップ']) : $this->menuHref($url, $label);
            if ($to === null) {
                // (As the navigation has it: the old site's address, not the theme's made of it; on the admin's
                // one line without what turns the words' direction, as WpImport::unturned keeps a note's detail.)
                $shown = (string) ($item['shown'] ?? $url);
                $this->note('theme-nav-link', self::linkDetail(self::unturned(ltrim($label)), self::unturned($shown)));
                continue;
            }
            $links[] = ['href' => $to[0], 'words' => $label !== '' ? $label : $to[1]];
        }
        if (($nav['pages'] ?? false) === true || ($links === [] && !$this->pagesNav)) {
            $this->pagesNav = true;
            if ($this->theme['menu'] === []) {
                $this->noteOnce('theme-nav-none');
            } else {
                if (($nav['post'] ?? false) !== true) {
                    // Without an export's navigations, where to find them (theme-import.md §14).
                    $this->noteOnce('theme-nav', ($this->theme['navigations'] ?? null) === null ? Words::keep('import-content.detail.take-export') : '');
                } elseif (($nav['pages'] ?? false) !== true) {
                    // A navigation was read, but none of its links went anywhere here (its list of pages is the site's pages).
                    $this->noteOnce('theme-nav-unmatched');
                }
                if ($this->theme['more'] > 0) {
                    $this->noteOnce('theme-nav-many', Words::keep('import-content.detail.more-pages', ['count' => (int) $this->theme['more']]));
                }
                array_push($links, ...$this->theme['menu']);
            }
        }
        // The part's menu of its own (the newest navigation, as the site's pages are) made once: a next
        // menu without links of its own is left out, as after the site's pages.
        if (($nav['newest'] ?? false) === true) {
            $this->pagesNav = true;
        }
        $items = [];
        foreach ($links as $link) {
            if (isset($items[$link['href']])) {
                continue;
            }
            if (count($items) >= self::MAX_NAV) {
                $this->noteOnce('theme-nav-many');
                break;
            }
            $items[$link['href']] = ['type' => 'NavLink', 'props' => ['href' => $link['href']], 'children' => [['type' => 'text', 'value' => $link['words'] !== '' ? $link['words'] : $link['href']]]];
        }
        if ($items === []) {
            if (!isset($this->saidOnce['theme-nav-none'])) {
                $this->note('theme-nav-empty');
            }
            return [];
        }
        $first = $this->navs === 0;
        $this->navs++;
        $label = (string) ($nav['label'] ?? '');
        if ($label === '') {
            $label = (['header' => 'メインメニュー', 'footer' => 'フッターのメニュー'][$this->theme['area']] ?? 'メニュー') . ($first ? '' : ' ' . $this->navs);
        }
        return [['type' => 'Nav', 'props' => ['aria-label' => $label, 'narrow' => $this->theme['area'] === 'header' && $first ? 'menu' : 'list', 'current' => 'auto'], 'children' => array_values($items)]];
    }

    /**
     * Where a menu's link goes here, and the words of the page it is (null: nowhere): a page of the
     * site at the theme's address ("/about/"), or by the link's words where the theme has none ("#")
     * or one of its own; mail and another site's address as they are. Never a scheme of script.
     *
     * @return array{0: string, 1: string}|null
     */
    private function menuHref(string $url, string $label): ?array
    {
        $byWords = function () use ($label): ?array {
            $key = mb_strtolower(self::words($label));
            foreach ($key === '' ? [] : $this->theme['pages'] as $page) {
                if (mb_strtolower(self::words($page['title'])) === $key) {
                    return [$page['href'], $page['title']];
                }
            }
            return null;
        };
        if ($url === '' || str_starts_with($url, '#')) {
            return $byWords();
        }
        if (preg_match('/^(?:mailto|tel):/i', $url) === 1) {
            $clean = self::cleanUrl($url);
            return $clean === null ? null : [$clean, ''];
        }
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):/', $url, $m) === 1 && !in_array(strtolower($m[1]), ['http', 'https'], true)) {
            return null;
        }
        $abs = $this->resolve($url);
        if ($abs === null) {
            return null;
        }
        $to = ($this->linkTo)($abs);
        if ($to !== null) {
            return [$to, ''];
        }
        if ($this->onOldSite($abs)) {
            return $byWords();
        }
        $clean = self::cleanUrl($abs);
        return $clean === null ? null : [$clean, ''];
    }

    /** Social links as words that link (WGE has no icons), in a row; those that go nowhere said. */
    private function social(array $links): array
    {
        $out = [];
        foreach ($links as $link) {
            $label = (string) ($link['label'] ?? '');
            $url = (string) ($link['url'] ?? '');
            $href = null;
            if (preg_match('#^https?://#i', $url) === 1 || preg_match('/^mailto:/i', $url) === 1) {
                $abs = str_starts_with(strtolower($url), 'mailto:') ? $url : $this->resolve($url);
                $href = $abs === null || $this->onOldSite($abs) ? null : self::cleanUrl($abs);
            }
            if ($href === null) {
                $this->note('theme-link', self::linkDetail(ltrim($label), $url));
                continue;
            }
            $out[] = ['type' => 'Text', 'props' => ['size' => 'sm'], 'children' => [['type' => 'Link', 'props' => ['href' => $href], 'children' => [['type' => 'text', 'value' => $label]]]]];
        }
        if ($out === []) {
            return [];
        }
        $this->noteOnce('theme-social');
        return count($out) === 1 ? $out : [['type' => 'Stack', 'props' => ['direction' => 'horizontal', 'gap' => 'sm'], 'children' => $out]];
    }

    /** A row or a column of blocks: a Stack, or the block alone when there is one (no box around it). */
    private function row(array $props, array $children): array
    {
        $shown = array_filter($children, static fn (array $c): bool => $c['type'] !== 'comment');
        return count($shown) <= 1 ? $children : [['type' => 'Stack', 'props' => $props, 'children' => $children]];
    }

    /** A note said once in a part. */
    private function noteOnce(string $kind, string|array $detail = ''): void
    {
        if (!isset($this->saidOnce[$kind])) {
            $this->saidOnce[$kind] = true;
            $this->note($kind, $detail);
        }
    }

    /**
     * A label written in a block's attributes (it may hold HTML) as one line of words, 80 characters at most,
     * without control characters (C1's too: the review of #251, I-3).
     */
    private static function label(mixed $raw): string
    {
        if (!is_string($raw)) {
            return '';
        }
        $words = self::words(html_entity_decode(strip_tags(self::utf8($raw)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $words = trim((string) preg_replace('/[\x00-\x1f\x7f\x{0080}-\x{009F}]/u', '', $words));
        return mb_strlen($words) > 80 ? mb_substr($words, 0, 79) . '…' : $words;
    }

    /** An address read from the theme as it was written there ("/assets/logo.png", not under THEME_BASE). */
    private function shown(string $url): string
    {
        return $this->theme !== null && str_starts_with($url, self::THEME_BASE . '/') ? substr($url, strlen(self::THEME_BASE)) : $url;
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
    private function placeholder(string $kind, string $value, string|array $detail = '', ?string $wrapped = null): string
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
        $text = preg_replace_callback('/\[embed[^\]]*\](.*?)\[\/embed\]/s', fn (array $m): string => $this->placeholder('embed', trim(strip_tags($m[1]))), $text) ?? $text;
        // WordPress's own players (wp-import.md §4.2): [audio] and [video] (its address in an attribute, or
        // between it and its closer, 2,048 characters at most: one never closed is not read on to the end),
        // as the block editor's audio and video, a link to the old site's file (said); [playlist] each of
        // its attachments so. Left as words where there is no file (said as a shortcode).
        $text = preg_replace_callback('/(?<!\[)\[(audio|video)((?:\s[^\[\]]*)?)\](?:([^\[]{0,2048})\[\/\1\])?(?!\])/', fn (array $m): string => $this->mediaHtml($m[0], $m[1], self::attrs($m[2]), $m[3] ?? ''), $text) ?? $text;
        return preg_replace_callback('/(?<!\[)\[playlist((?:\s[^\[\]]*)?)\](?!\])/', fn (array $m): string => $this->playlistHtml($m[0], self::attrs($m[1])), $text) ?? $text;
    }

    /** The files WordPress's [audio] and [video] (and [playlist]) take, by the attributes they are named in. */
    private const MEDIA_KEYS = ['audio' => ['src', 'mp3', 'm4a', 'ogg', 'wav', 'wma', 'flac'], 'video' => ['src', 'mp4', 'm4v', 'webm', 'ogv', 'wmv', 'flv']];
    /** An attachment's file of each kind, by its extension. */
    private const MEDIA_FILES = ['audio' => '/\.(mp3|m4a|ogg|oga|wav|wma|flac|aac)$/i', 'video' => '/\.(mp4|m4v|webm|ogv|wmv|flv|mov)$/i'];

    /** [audio] or [video] as the block editor's (a figure of an <audio> or <video>), a video of YouTube embedded; $whole where it names no file. */
    private function mediaHtml(string $whole, string $kind, array $attrs, string $inner): string
    {
        $src = '';
        foreach (self::MEDIA_KEYS[$kind] as $key) {
            if (trim($attrs[$key] ?? '') !== '') {
                $src = trim($attrs[$key]);
                break;
            }
        }
        if ($src === '') {
            $src = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if ($src === '') {
            return $whole;
        }
        if ($kind === 'video' && self::youtube($src) !== null) {
            return $this->placeholder('embed', $src);
        }
        return "\n\n<figure class=\"wp-block-{$kind}\"><{$kind} controls src=\"" . htmlspecialchars($src) . "\"></{$kind}></figure>\n\n";
    }

    /** [playlist] (audio, or type="video"): each of its attachments of that kind (ids, else the page's own) as mediaHtml makes one. */
    private function playlistHtml(string $whole, array $attrs): string
    {
        if (!$this->oneMoreList()) {
            return $whole;
        }
        $kind = ($attrs['type'] ?? '') === 'video' ? 'video' : 'audio';
        $ids = isset($attrs['ids'])
            ? array_map('intval', preg_split('/\s*,\s*/', trim($attrs['ids'])) ?: [])
            : $this->ownAttachments($kind);
        // Each once, MAX_GALLERY at most; what they add counts against the page's expansion (as [gallery]).
        $html = '';
        foreach (array_slice(array_values(array_unique($ids)), 0, self::MAX_GALLERY) as $id) {
            // Of its kind only (as WordPress lists them: a picture is in no playlist).
            if (isset($this->attachments[$id]) && preg_match(self::MEDIA_FILES[$kind], (string) parse_url($this->attachments[$id]['url'], PHP_URL_PATH)) === 1) {
                $html .= "<figure class=\"wp-block-{$kind}\"><{$kind} controls src=\"" . htmlspecialchars($this->attachments[$id]['url']) . "\"></{$kind}></figure>";
            }
        }
        if ($html === '') {
            return $whole;
        }
        $this->grow(strlen($html));
        return "\n\n{$html}\n\n";
    }

    private function captionHtml(string $attrs, string $inner): string
    {
        $caption = self::attrs($attrs)['caption'] ?? '';
        if (preg_match('#^\s*((?:<a\s[^>]*>)?\s*<img\s[^>]*>\s*(?:</a>)?)(.*)$#is', $inner, $m) === 1) {
            return "\n\n<figure class=\"wp-caption\">" . $m[1] . '<figcaption>' . (trim($m[2]) !== '' ? $m[2] : htmlspecialchars($caption)) . "</figcaption></figure>\n\n";
        }
        return $inner;
    }

    /** One more [gallery] or [playlist] in the page: false past MAX_LISTS (it stays as words, never looked up). */
    private function oneMoreList(): bool
    {
        return ++$this->lists <= self::MAX_LISTS;
    }

    /**
     * The page's own attachments, in the export's order: all ($kind null), or the files of a kind ("audio",
     * "video": by MEDIA_FILES). Found once a page, from an index of the attachments by their post made once
     * (before, each [gallery] and [playlist] looked through them all: the review of #203, L-1).
     *
     * @return list<int>
     */
    private function ownAttachments(?string $kind): array
    {
        if ($this->itemId === 0) {
            return [];
        }
        $key = $kind ?? 'all';
        if (!isset($this->own[$key])) {
            if ($this->byParent === null) {
                $this->byParent = [];
                foreach ($this->attachments as $id => $x) {
                    $this->byParent[$x['parent']][] = $id;
                }
            }
            $ids = $this->byParent[$this->itemId] ?? [];
            $this->own[$key] = $kind === null ? $ids : array_values(array_filter($ids, fn (int $id): bool => preg_match(self::MEDIA_FILES[$kind], (string) parse_url($this->attachments[$id]['url'], PHP_URL_PATH)) === 1));
        }
        return $this->own[$key];
    }

    private function galleryHtml(string $whole, string $attrs): string
    {
        if (!$this->oneMoreList()) {
            return $whole;
        }
        $a = self::attrs($attrs);
        $ids = isset($a['ids']) ? array_map('intval', preg_split('/\s*,\s*/', trim($a['ids'])) ?: []) : $this->ownAttachments(null);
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
        // After a form of Contact Form 7 put here, the words start without the line break between.
        $afterForm = false;
        foreach (iterator_to_array($parent->childNodes) as $n) {
            if ($n instanceof \DOMText) {
                // A shortcode of Contact Form 7 on a line of its own, where the forms were sent (§2.5).
                if ($this->forms !== null && ($words = $this->cf7Alone($n)) !== null) {
                    array_push($out, ...$this->paragraph(self::trimBreaks($inline)), ...$this->cf7($words));
                    $inline = [];
                    $afterForm = true;
                    continue;
                }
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
            array_push($out, ...$this->paragraph($afterForm ? self::trimBreaks($inline) : $inline));
            $inline = [];
            $afterForm = false;
            array_push($out, ...($this->isPlaceholder($n) ? $this->fromPlaceholder($n, $depth) : $this->block($n, $depth + 1)));
        }
        array_push($out, ...$this->paragraph($afterForm ? self::trimBreaks($inline) : $inline));
        return $out;
    }

    // ------------------------------------------------------------ Contact Form 7's forms (wp-plugin-data.md §2.5)

    /**
     * A paragraph where a shortcode of Contact Form 7 stands on a line of its own (between line breaks,
     * or at an end): its words cut there, the form put between. Null where none does: then it is read as
     * any paragraph (nothing of it read twice: its words are read only once it is known to be cut).
     *
     * @return list<array>|null
     */
    private function formLines(\DOMElement $p, int $depth): ?array
    {
        $alone = [];
        foreach ($p->childNodes as $i => $c) {
            if ($c instanceof \DOMText && ($words = $this->cf7Alone($c)) !== null) {
                $alone[$i] = $words;
            }
        }
        if ($alone === []) {
            return null;
        }
        $out = [];
        $inline = [];
        foreach (iterator_to_array($p->childNodes) as $i => $c) {
            if (isset($alone[$i])) {
                array_push($out, ...$this->paragraph(self::trimBreaks($inline)), ...$this->cf7($alone[$i]));
                $inline = [];
                continue;
            }
            array_push($inline, ...$this->inline($c, [], $depth + 1, null));
        }
        array_push($out, ...$this->paragraph(self::trimBreaks($inline)));
        return $out;
    }

    /**
     * The shortcode of Contact Form 7 a text is, when it is that and spaces only, and stands on a line
     * of its own: before and after it, nothing, a line break or a block (spaces and comments passed).
     */
    private function cf7Alone(\DOMText $text): ?string
    {
        if (!str_contains($text->data, '[contact-form-7') || preg_match(self::CF7_ALONE, $text->data, $m) !== 1) {
            return null;
        }
        foreach (['previousSibling', 'nextSibling'] as $way) {
            $n = $text->{$way};
            while ($n instanceof \DOMComment || ($n instanceof \DOMText && preg_match('/^[\s\x{00A0}\x{3000}\x{200B}]*$/u', $n->data) === 1)) {
                $n = $n->{$way};
            }
            if ($n !== null && !($n instanceof \DOMElement && (strtolower($n->tagName) === 'br' || $this->isPlaceholder($n) || !in_array(strtolower($n->tagName), self::INLINE, true)))) {
                return null;
            }
        }
        return $m[1];
    }

    /** Inline words without the line breaks and spaces at either end (where a form was cut out). */
    private static function trimBreaks(array $inline): array
    {
        $blank = static fn (array $item): bool => $item['type'] === 'Br' || ($item['type'] === 'text' && preg_match('/^[\s\x{00A0}\x{3000}\x{200B}]*$/u', $item['value']) === 1);
        while ($inline !== [] && $blank($inline[0])) {
            array_shift($inline);
        }
        while ($inline !== [] && $blank($inline[count($inline) - 1])) {
            array_pop($inline);
        }
        return $inline;
    }

    /**
     * The words a shortcode of Contact Form 7 is in its block: the shortcode its HTML keeps (as WordPress
     * shows the block), else one made of the block's attributes (its hash, else its id; its title).
     */
    private static function cf7Words(array $attrs, string $html): string
    {
        if (preg_match(self::CF7_SHORTCODE, $html, $m) === 1) {
            return self::words(html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $id = is_string($attrs['hash'] ?? null) && $attrs['hash'] !== '' ? $attrs['hash'] : (is_int($attrs['id'] ?? null) ? (string) $attrs['id'] : '');
        $title = is_string($attrs['title'] ?? null) ? self::words($attrs['title']) : '';
        return '[contact-form-7 id="' . str_replace(['"', '[', ']'], '', $id) . '"' . ($title !== '' ? ' title="' . str_replace(['"', '[', ']'], '', $title) . '"' : '') . ']';
    }

    /**
     * Where a shortcode of Contact Form 7 stood alone (§2.5): its form, found as Contact Form 7 finds it
     * and named here (the same form a second time on the page anew: cf7-twice); or its words where the
     * form is not found (cf7-missing), the page has five already (cf7-limit), or the markup is a part's
     * (cf7-in-part). Each is kept for the report (formRefs).
     *
     * @return list<array>
     */
    private function cf7(string $words): array
    {
        $text = [['type' => 'Text', 'children' => [['type' => 'text', 'value' => $words]]]];
        $shown = mb_substr($words, 0, 120);
        if ($this->forms === null) {
            $this->note('cf7-in-part', $shown);
            return $text;
        }
        $found = $this->forms->find(preg_match('/^\[contact-form-7(.*)\]$/sD', $words, $m) === 1 ? self::attrs($m[1]) : []);
        if ($found === null) {
            $this->formLeft(static fn (): ?int => null, 'cf7-missing');
            $this->note('cf7-missing', $shown);
            return $text;
        }
        if (count($this->formsHere) >= self::MAX_FORMS) {
            $this->formLeft(static fn (): ?int => $found['id'], 'cf7-limit');
            $this->note('cf7-limit', $shown);
            return $text;
        }
        // The components one import puts, together (§2.12): past them, the words stay.
        $parts = $this->forms->partsOf($found['id']);
        if ($this->placedParts + $parts > ImportForms::MAX_PLACED) {
            $this->formLeft(static fn (): ?int => $found['id'], 'cf7-total');
            $this->note('cf7-total', $shown);
            return $text;
        }
        $this->placedParts += $parts;
        $name = $found['name'];
        if (isset($this->formsHere[$name])) {
            $name = $this->forms->another($name, $this->formsHere);
            $this->note('cf7-twice', $found['name'] . ' → ' . $name);
        }
        $this->formsHere[$name] = $words;
        $this->formRefs[] = ['id' => $found['id'], 'name' => $name, 'placed' => true, 'kind' => null];
        // Its tree made now, for this page only (each form is kept as its words until it is put: §2.11).
        $form = $this->forms->form($found['id']);
        $form['props']['name'] = $name;
        // Its links go where the page's own go (an old page taken in at its new address, the rest said).
        $form['children'] = $this->formLinks($form['children'] ?? []);
        return [$form];
    }

    /**
     * A form of Contact Form 7 the page shows but does not have ($kind: why), kept for the report: the
     * first MAX_NOTES of a page (as its notes), the form found ($id) only for those.
     *
     * @param \Closure(): ?int $id
     */
    private function formLeft(\Closure $id, string $kind): void
    {
        if (count($this->formRefs) < self::MAX_NOTES + self::MAX_FORMS) {
            $this->formRefs[] = ['id' => $id(), 'name' => null, 'placed' => false, 'kind' => $kind];
        }
    }

    /** A form's components with each link's address as href() makes a page's (one that cannot be: its words). */
    private function formLinks(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (isset($item['children'])) {
                $item['children'] = $this->formLinks($item['children']);
            }
            if ($item['type'] === 'Link') {
                $href = $this->href((string) ($item['props']['href'] ?? ''));
                if ($href === null) {
                    array_push($out, ...($item['children'] ?? []));
                    continue;
                }
                $item['props']['href'] = $href;
            }
            $out[] = $item;
        }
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
            if ($tag === 'p' && $this->forms !== null && ($cut = $this->formLines($el, $depth)) !== null) {
                return $cut;
            }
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
        $this->formsMoved($spill);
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

    /** The forms of Contact Form 7 a quote or details could not take, put after it: said, one by one (§2.11). */
    private function formsMoved(array $spill): void
    {
        foreach ($spill as $b) {
            if ($b['type'] === 'Form') {
                $this->note('cf7-moved', (string) ($b['props']['name'] ?? ''));
            }
        }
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
        $this->formsMoved($spill);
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
        // A template's two columns (theme-import.md §12.4): their widths as the sizes nearest, a column of
        // a sidebar alone the Aside itself (as a classic theme's layouts are, classic-theme-import.md §3.7).
        if (($this->theme['area'] ?? null) === 'template' && count($cells) === 2) {
            $widths = [];
            foreach ($el->childNodes as $c) {
                if ($c instanceof \DOMElement) {
                    $widths[] = preg_match('/flex-basis:\s*(\d{1,3}(?:\.\d+)?)%/', $c->getAttribute('style'), $m) === 1 ? (float) $m[1] : null;
                }
            }
            foreach ($cells as $i => $cell) {
                $shown = array_values(array_filter($cell['children'], static fn (array $b): bool => $b['type'] !== 'comment'));
                if (count($shown) === 1 && $shown[0]['type'] === 'Aside') {
                    $cells[$i] = $shown[0];
                }
            }
            $props = ['columns' => '2', 'gap' => 'lg'];
            if ($widths[0] !== null && $widths[1] !== null && $widths[0] + $widths[1] > 0) {
                $share = $widths[0] / ($widths[0] + $widths[1]);
                $best = ['sizes' => null, 'd' => abs($share - 0.5)];
                foreach (['3-1' => 0.75, '2-1' => 2 / 3, '1-2' => 1 / 3, '1-3' => 0.25] as $sizes => $v) {
                    if (abs($share - $v) < $best['d'] - 1e-9) {
                        $best = ['sizes' => $sizes, 'd' => abs($share - $v)];
                    }
                }
                if ($best['sizes'] !== null) {
                    $props['sizes'] = $best['sizes'];
                }
            }
            return [['type' => 'Grid', 'props' => $props, 'children' => $cells]];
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
        $url = $this->shown(self::utf8($url));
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
        // A theme's file (its own address, THEME_BASE: part(), template()) is no one's to link to: its words
        // alone, said with the address as the theme wrote it (as its pictures are, theme-import.md §11.4).
        $theirs = $abs !== null && $this->theme !== null && str_starts_with($abs, self::THEME_BASE . '/');
        $this->note($theirs ? 'theme-media' : 'media', $theirs ? substr($abs, strlen(self::THEME_BASE)) : (string) $abs);
        $href = $abs === null ? null : self::cleanUrl($abs);
        if ($href === null) {
            return [];
        }
        $label = self::decoded(basename((string) parse_url($href, PHP_URL_PATH)));
        $label = (strtolower($el->tagName) === 'audio' ? '音声' : '動画') . ($label !== '' ? '：' . $label : '');
        if ($theirs) {
            return [['type' => 'Text', 'children' => [$this->text($label)]]];
        }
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
            case 'cf7':
                return $this->cf7($side['value']);
            case 'plugin':
                $this->note('plugin-block', $side['value']);
                return $this->blocks($el, $depth);
            // A theme's part (part()): a group's row or column, and the theme's own blocks.
            case 'group':
                $layout = json_decode($side['value'], true);
                return $this->row(is_array($layout) ? $layout : [], $this->blocks($el, $depth));
            case 'theme':
                return $this->fromTheme($side['value'], $side['detail']);
            case 'layout':
                return $this->layoutPart($side['value'], $side['detail']);
        }
        return [];
    }

    /**
     * A layout's own part from a template's block (theme-import.md §12.4): made where this kind of layout
     * takes it (none in a sidebar), once where a layout holds it once; else nothing, said (a page's title
     * as the page's own heading).
     */
    private function layoutPart(string $type, string $data): array
    {
        $said = json_decode($data, true);
        $props = is_array($said['props'] ?? null) ? $said['props'] : [];
        $block = is_string($said['block'] ?? null) ? $said['block'] : $type;
        if ($type === 'Aside') {
            return [['type' => 'Aside', 'props' => ['aria-label' => 'サイドバー'], 'children' => [['type' => 'Part', 'props' => ['name' => (string) ($props['name'] ?? '')]]]]];
        }
        $kinds = $this->layoutKinds[$type] ?? null;
        $kind = $this->theme['kind'] ?? null;
        if ($kinds !== null && ($kind === null || !in_array($kind, $kinds, true))) {
            if ($type === 'PostTitle' && in_array($kind, ['page', 'front'], true)) {
                $this->noteOnce('theme-page-title');
            } else {
                $this->note('theme-template-kind', $block);
            }
            return [];
        }
        if (in_array($type, ['Content', 'PostTitle', 'PostList', 'PostPager'], true)) {
            if (isset($this->placedOnce[$type])) {
                // The previous and the next post's links are one pager (said of nothing).
                if ($type !== 'PostPager') {
                    $this->noteOnce('theme-template-twice', $block);
                }
                return [];
            }
            $this->placedOnce[$type] = true;
        }
        return [['type' => $type, 'props' => array_map('strval', $props)]];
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
            // Contact Form 7's block amid words (in a list's item, a table's cell, where what is not
            // words is left out): its shortcode's words, said as amid words (text()), never lost.
            $side = $this->side[(int) $n->getAttribute('data-wge-' . $this->nonce)] ?? null;
            if (($side['kind'] ?? null) === 'cf7') {
                return [$this->text($side['value'])];
            }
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

    /**
     * A text node, the shortcodes in it said (and [[x]] read as WordPress shows it: [x]). Contact Form
     * 7's, where the import was sent its forms, are said as amid words (one alone on its line was its
     * form already: formLines, blocks) and the old [contact-form] as old; in a part's markup, as a part's.
     */
    private function text(string $value): array
    {
        if (str_contains($value, '[')) {
            $read = preg_match_all('/\[(\[?)([a-z][a-z0-9_-]*)(?=[\s\]\/])((?:[^\[\]]|\[[^\[\]]*\])*)\](\]?)/', $value, $m, PREG_SET_ORDER);
            // The reading gave up (PCRE's stack, on a shortcode of very long attributes: some 10,000
            // characters): one of Contact Form 7's is said all the same, its form not looked for (§2.11).
            if ($read === false && ($this->forms !== null || $this->inPart) && ($at = strpos($value, '[contact-form-7')) !== false) {
                $shown = mb_substr(substr($value, $at), 0, 120);
                if (!$this->inPart) {
                    $this->formLeft(static fn (): ?int => null, 'cf7-inline');
                }
                $this->note($this->inPart ? 'cf7-in-part' : 'cf7-inline', $shown);
            }
            foreach ($m as $x) {
                if ($x[1] === '[' && $x[4] === ']') {
                    continue;
                }
                $shown = mb_substr('[' . $x[2] . $x[3] . ']', 0, 120);
                if ($x[2] === 'contact-form-7' && $this->inPart) {
                    $this->note('cf7-in-part', $shown);
                } elseif ($x[2] === 'contact-form-7' && $this->forms !== null) {
                    $this->formLeft(fn (): ?int => $this->forms->find(self::attrs($x[3]))['id'] ?? null, 'cf7-inline');
                    $this->note('cf7-inline', $shown);
                } elseif ($x[2] === 'contact-form' && $this->forms !== null) {
                    $this->note('cf7-old', $shown);
                } else {
                    $this->note('shortcode', $shown);
                }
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
            // A theme's "#" is a link to be set (its patterns' buttons): it goes nowhere here.
            if ($this->theme !== null && $raw === '#') {
                $this->note('theme-link', '#');
                return null;
            }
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
            // A theme's own address that is no page here: its words only.
            if ($this->theme !== null) {
                $this->note('theme-link', $this->shown($abs));
                return null;
            }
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
        // What turns the direction of what follows, and the marks of it, percent-encoded (as a browser sends
        // them): an address shown or copied reads as it goes ("…/\u{202E}gpj.exe"; the review of #251, I-2).
        $url = preg_replace_callback('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', static fn (array $m): string => rawurlencode($m[0]), $url) ?? $url;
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
            $this->format->insert($doc, $this->placeAt, $at, $block);
            $at++;
            return;
        } catch (EditError $e) {
            if ($e->errorCode === 'E_TOO_MANY') {
                throw new ContentTooBig('too-many');
            }
            $error = $e;
        }
        $kind = $this->kinds[$block['type']] ?? '';
        if ($kind === 'container' && $block['type'] !== 'Form') {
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
        $this->note('invalid', Words::keep('import-content.detail.component', ['part' => $block['type'], 'code' => $error->errorCode]));
        $words = $this->formWords($block);
        if ($words !== '') {
            try {
                $this->format->insert($doc, $this->placeAt, $at, ['type' => 'Text', 'children' => [['type' => 'text', 'value' => $words]]]);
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

    /** A note of a kind: its sentence kept (Words::keep), its detail words of the old site's, or kept with them (cut()). */
    private function note(string $kind, string|array $detail = ''): void
    {
        if (count($this->notes) >= self::MAX_NOTES) {
            $this->dropped++;
            return;
        }
        $key = self::MESSAGES[$kind] ?? self::FORM_MESSAGES[$kind] ?? null;
        $this->notes[] = ['kind' => $kind, 'message' => $key === null ? $kind : (self::$sentences[$key] ??= Words::keep($key)), 'detail' => self::cut($detail, self::utf8(...)), 'near' => $this->near];
    }

    /** @var array<string, array{word: string, with: array<string, mixed>}> the notes' sentences as kept, each one array for all its notes (a site has thousands) */
    private static array $sentences = [];

    /**
     * A note's detail as it is kept: MAX_DETAIL characters at most of what the old site says, passed
     * through $clean. One with WGE's own words around that (Words::keep), or a list of names (listed()),
     * has each piece cut so, and is cut again as a whole when it is said (said()): the text is the one
     * the whole, put together and then cut, would be.
     */
    public static function cut(string|array $detail, ?\Closure $clean = null): string|array
    {
        if (is_string($detail)) {
            return mb_substr($clean === null ? $detail : $clean($detail), 0, self::MAX_DETAIL);
        }
        if (isset($detail['list'])) {
            $list = [];
            $room = self::MAX_DETAIL;
            foreach ($detail['list'] as $name) {
                if ($room <= 0) {
                    break;
                }
                $list[] = $name = self::cut($name, $clean);
                $room -= 1 + (is_string($name) ? mb_strlen($name) : 0);
            }
            return ['list' => $list, 'between' => $detail['between']];
        }
        return Words::keep($detail['word'], array_map(static fn (mixed $v): mixed => is_int($v) ? $v : self::cut($v, $clean), $detail['with']));
    }

    /**
     * Names one after another, as a note's detail is kept: each as it is or a word kept, and the key of
     * what goes between two of them in the language of whoever reads it.
     *
     * @param non-empty-list<string|array<string, mixed>> $names
     */
    public static function listed(array $names, string $between): string|array
    {
        return count($names) === 1 ? $names[0] : ['list' => $names, 'between' => $between];
    }

    /** What a note keeps (its sentence, its detail), in a language; text kept before there were keys, as it is. */
    public static function read(mixed $kept, Words $words): string
    {
        if (is_array($kept) && is_array($kept['list'] ?? null)) {
            return implode($words->read(Words::keep((string) ($kept['between'] ?? ''))), array_map($words->read(...), $kept['list']));
        }
        return $words->read($kept);
    }

    /**
     * Notes in the language of now, for an answer: their sentences and details said. Those of a report
     * kept before 2026-12-22 are text already, and stay as they are.
     *
     * @param list<array<string, mixed>> $notes
     * @return list<array<string, mixed>>
     */
    public static function said(array $notes): array
    {
        $words = Words::now();
        foreach ($notes as $n => $note) {
            if (is_array($note['message'] ?? null)) {
                $notes[$n]['message'] = self::read($note['message'], $words);
            }
            if (is_array($note['detail'] ?? null)) {
                $notes[$n]['detail'] = mb_substr(self::read($note['detail'], $words), 0, self::MAX_DETAIL);
            }
        }
        return $notes;
    }

    /** A link left out, as a note's detail says it: its words, and where it went where it went anywhere. */
    private static function linkDetail(string $text, string $url): string|array
    {
        return match (true) {
            $url === '' => rtrim($text),
            $text === '' => Words::keep('import-content.detail.link-address', ['url' => $url]),
            default => Words::keep('import-content.detail.link', ['text' => $text, 'url' => $url]),
        };
    }

    /** Words without what turns the writing's direction (as WpImport::unturned keeps a note's detail). */
    private static function unturned(string $text): string
    {
        return (string) preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
    }

    /**
     * A part of an address with its %xx read, when that is UTF-8 (an old site may have EUC-JP or Shift_JIS
     * there); else as it was. Read as words (a file's name as a link's words or a theme's, a note's detail):
     * without a control character, nor one Plugins::wordsProblem refuses (that turns the writing's
     * direction, or is not seen; the review of #203, information 1: "x%00y.mp3" put a NUL in a source).
     */
    public static function decoded(string $part): string
    {
        $text = rawurldecode($part);
        return mb_check_encoding($text, 'UTF-8') ? (preg_replace(self::UNSEEN, '', $text) ?? $text) : $part;
    }

    /** Control characters, and what Plugins::wordsProblem refuses in words (its SPOOF and HIDDEN, kept the same). */
    private const UNSEEN = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{2028}\x{2029}\x{FFF9}-\x{FFFB}\p{Cf}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}\x{180B}-\x{180D}\x{180F}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{17B4}\x{17B5}]/u';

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
