<?php
// Publishing: page tree -> HTML, theme -> CSS.
// Spec: docs/design/rendering.md. Behaviour must match js/render.mjs; both are
// checked against ../fixtures/render by their run-fixtures scripts.

declare(strict_types=1);

namespace WebGenEngine\Source;

require_once __DIR__ . '/SourceFormat.php';
require_once __DIR__ . '/HtmlSanitizer.php';
require_once __DIR__ . '/Parts.php';
require_once __DIR__ . '/Templates.php';
// The plugins' displays (display-templates.md): filled here, each thing then written as any source.
require_once __DIR__ . '/Displays.php';

final class RenderError extends \RuntimeException
{
    /**
     * $key is where the value refused is (theme.color, head.url…); $words is why, as a key and what fills
     * it (Messages::said()); the message is that said.
     *
     * @param array{word: string, with: array<string, mixed>} $words
     */
    public function __construct(public readonly string $errorCode, public readonly string $key, public readonly array $words)
    {
        parent::__construct("{$errorCode} {$key}: " . Messages::text($words));
    }
}

final class Renderer
{
    // D: without it PHP's $ also matches before a trailing "\n", unlike JS.
    private const LENGTH = '/^(0|[0-9]+(\.[0-9]+)?(rem|em|px|%))$/D';
    private const BREAKPOINT = '/^[0-9]+(\.[0-9]+)?(rem|em|px)$/D';
    private const COLOR = '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/D';
    private const FONT = '/^[A-Za-z0-9 ,"-]{1,200}$/D';
    /** The theme's optional looks (rendering.md §4.1): a unitless line height, a weight, a size. */
    private const LINE_HEIGHT = '/^[1-3](\.[0-9]{1,2})?$/D';
    private const WEIGHT = '/^[1-9]00$/D';
    private const SIZE = '/^[0-9]+(\.[0-9]+)?(rem|em|px)$/D';
    /** A heading's size (fontSize.h1-h3, rendering.md §4.1): as SIZE, and more than 0. */
    private const HEADING_SIZE = '/^(?=[0-9.]*[1-9])[0-9]+(\.[0-9]+)?(rem|em|px)$/D';
    private const LANG = '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D';
    private const ABSOLUTE_URL = '#^https?://[^\s"<>]+$#D';
    /** A font's stylesheet (theme.font.stylesheet): https only, and no quote, space or angle bracket. */
    private const FONT_STYLESHEET = '{^https://[a-z0-9.-]+(:[0-9]+)?/[A-Za-z0-9._~:/?#@!$&()*+,;=%-]*$}D';
    /** One stylesheet, or a list of up to four: the operator's and a design's (design.md §3). */
    private const MAX_FONT_STYLESHEETS = 4;
    private const HEAD_KEYS = ['description', 'url', 'image', 'type', 'siteName', 'alternates', 'icon', 'robots', 'verification', 'analytics', 'tagManager', 'structuredData', 'documentTitle', 'feed'];
    /** Structured data (rendering.md §5.1): a date of schema.org, a day or a time with its offset. */
    private const ISO_DATE = '/^[0-9]{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])(?:T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9]))?$/D';
    private const MAX_CRUMBS = 8;
    /** Search Console's token (rendering.md §5): the content of its google-site-verification tag, a
     *  SHA-256 in base64url, 43 letters, digits, "-" and "_". */
    private const VERIFICATION = '/^[A-Za-z0-9_-]{43}$/D';
    /** Google Analytics (GA4): its measurement ID, and the site's file that sets it up (rendering.md §5). */
    private const MEASUREMENT_ID = '/^G-[A-Z0-9]{4,20}$/D';
    /** (Six folders up at most: a category's page after its first is five down, blog/category/<name>/page/<n>/; rendering.md §7.9, plugins.md §8.6.) */
    private const ANALYTICS_SRC = '#^(?:(?:\.\./){0,6}|/(?:(?!\.{1,2}/)[A-Za-z0-9._~-]+/){0,8})_wge/analytics\.js\?v=[0-9a-f]{16}$#D';
    /** Google Tag Manager (a web container): its ID, and the site's file that sets its queue up first
     *  (rendering.md §5, tag-manager.md). */
    private const CONTAINER_ID = '/^GTM-[A-Z0-9]{4,20}$/D';
    private const TAG_MANAGER_SRC = '#^(?:(?:\.\./){0,6}|/(?:(?!\.{1,2}/)[A-Za-z0-9._~-]+/){0,8})_wge/tag-manager\.js\?v=[0-9a-f]{16}$#D';
    /** Where Google's tag comes from: fixed here, never given (Google's own guide for a CSP). */
    private const GOOGLE_TAG = 'https://www.googletagmanager.com';
    /** The site's icon (site.md §10): an http(s) address, a path relative to the page, or (the page
     *  shown at any address, site.md §11) one from the host's root, never from another host's (//). */
    private const ICON = '#^(?:https?://[^\s"<>]+|(?:/|(?:\.\./)*)(?:[A-Za-z0-9._~-]+/)*[A-Za-z0-9._~-]+(?:\?[A-Za-z0-9._~=&%-]*)?)$#D';
    /** Where the plugins' scripts may come from (rendering.md §7.9): this origin, or the site's folder of them. */
    private const SCRIPT_SOURCE = '#^(?:\'self\'|https?://[A-Za-z0-9.-]+(?::[0-9]{1,5})?/(?:[A-Za-z0-9._~-]+/)*)$#D';
    /** A plugin's script: relative to the page (six folders up at most, as ANALYTICS_SRC), or from the host's root through the site's folders (site.md §11). */
    private const SCRIPT_SRC = '#^(?:(?:\.\./){0,6}|/(?:(?!\.{1,2}/)[A-Za-z0-9._~-]+/){0,8})_wge/plugins/[a-z][a-z0-9-]{0,31}/[a-z0-9][a-z0-9_-]{0,63}\.js\?v=[0-9a-f]{16}$#D';
    private const INTEGRITY = '#^sha384-[A-Za-z0-9+/]{64}$#D';
    private const MAX_SCRIPTS = 10;
    // Where a link to the blog (BlogLink) goes, as the server gives it for the page (rendering.md
    // §7.21): an http(s) address, or a path with no scheme and not from another host (//); no space,
    // control character, quote, angle bracket or backslash (a browser reads "\" as "/").
    private const BLOG_HREF = '#^(?:https?://[^\x00-\x20\x7f"<>\\\\]+|(?![A-Za-z][A-Za-z0-9+.\-]*:)(?!//)[^\x00-\x20\x7f"<>\\\\]+)$#D';

    /** @var array<string, array> */
    private array $components = [];

    /** @var array<string, HtmlSanitizer> by raw component name */
    private array $sanitizers = [];

    /** @var array<string, array<string, string>> by component, its attributes of an address and their kind (safeUrl) */
    private array $urlKinds = [];

    /**
     * Writes the inside of a Collection (data.md §4): given its attributes and the indent of its
     * start tag, the lines to put in it, or null to leave it empty. Only the server publishing a
     * page gives one (withCollection); without it a Collection is always empty.
     *
     * @var (\Closure(array<string, string>, string): ?string)|null
     */
    private ?\Closure $collection = null;

    /**
     * Writes the inside of a language switch (i18n.md §4): given the indent of its start tag and its
     * attributes, the lines to put in it, or null to leave it empty. Only the server publishing a
     * site's page gives one (withLangSwitch); without it a language switch is always empty.
     *
     * @var (\Closure(string, array<string, string>): ?string)|null
     */
    private ?\Closure $langSwitch = null;

    /**
     * Where a form sends (rendering.md §7.15): given its attributes, the address, or null when it
     * cannot be sent. Only the server publishing a page gives one (withFormAction); without it a
     * form says it cannot be sent and its button is disabled.
     *
     * @var (\Closure(array<string, string>): ?string)|null
     */
    private ?\Closure $formAction = null;

    /**
     * Whether style.css has the rules of base.css's "@forms" block: the server asks whether a
     * published page has a form (withFormStyles). Without it, never: the stylesheet is as before.
     *
     * @var (\Closure(): bool)|null
     */
    private ?\Closure $formStyles = null;

    /**
     * The theme a page or the stylesheet is written with, asked each time (design.md §4): the
     * operator's theme with the site's published design on it, so that publishing a design writes
     * every page with it in the same request. Without it, the theme given to the constructor.
     *
     * @var (\Closure(): array)|null
     */
    private ?\Closure $themeFrom = null;

    /** The last theme $themeFrom gave that was checked, so the same one is not checked again. */
    private ?array $checkedTheme = null;

    /**
     * The site's parts (rendering.md §7.20): each part's name, its definition as read. Only the server
     * publishing a page gives them (withParts); a page is then expanded before it is written. Without
     * them a Part writes nothing.
     *
     * @var array<string, Document>|null
     */
    private ?array $parts = null;

    /** With parts: a page written again after its part changed keeps a slot's own content where a Fill does not fit it. */
    private bool $partsLenient = false;

    /** What expands the Parts, made the first time it is needed. */
    private ?Parts $expander = null;

    /**
     * The page's layout (rendering.md §7.21): the server publishing a post, a list or a page gives the
     * published one of its kind (withTemplate); the page is put in it, before the parts are expanded.
     * Never the header's or the footer's. Without it the page is written as it is.
     */
    private ?Document $template = null;

    /** What puts a page in its layout, made the first time it is needed. */
    private ?Templates $templater = null;

    /** Where links to the blog's contents and to its feed go from the page (BlogLink, withBlogLinks); null: no link. */
    private ?string $blogHref = null;
    private ?string $feedHref = null;

    /**
     * Writes the inside of a box of the blog's (a layout's PostTitle, PostDate, PostTerms, PostPager,
     * ListTitle, PostList, and RecentPosts, TermList anywhere; rendering.md §7.21): given its type, its
     * attributes and the indent of its start tag, the lines to put in it, or null to leave it empty.
     * Only the server publishing a page gives one (withBlog); without it a box is always empty.
     *
     * @var (\Closure(string, array<string, string>, string): ?string)|null
     */
    private ?\Closure $blog = null;

    /**
     * Whether style.css has the rules of base.css's "@layout" block: the server asks whether the site
     * uses layouts or their parts (withLayoutStyles). Without it, never: the stylesheet is as before.
     *
     * @var (\Closure(): bool)|null
     */
    private ?\Closure $layoutStyles = null;

    /**
     * The plugins' styles at the end of the stylesheet (plugins.md §12): asked when the stylesheet is
     * written, [{id, css}] each as the server checked and wrote it again (Plugins::checkStyles). Without
     * it, none: the stylesheet is as before.
     *
     * @var (\Closure(): list<array{id: string, css: string}>)|null
     */
    private ?\Closure $pluginStyles = null;

    public function __construct(private readonly array $schema, private readonly array $theme, private readonly string $baseCss)
    {
        self::validateTheme($schema, $theme);
        foreach ($schema['components'] as $c) {
            $this->components[$c['name']] = $c;
            if ($c['kind'] === 'raw') {
                $this->sanitizers[$c['name']] = new HtmlSanitizer($c['sanitize'], $schema['urlSchemes']);
            }
            foreach ($c['attributes'] ?? [] as $a) {
                if (($a['type'] ?? null) === 'embed' || ($a['type'] ?? null) === 'url') {
                    $this->urlKinds[$c['name']][$a['name']] = $a['type'] === 'embed' ? 'embed' : ($a['name'] === 'src' ? 'src' : 'href');
                }
            }
        }
    }

    /**
     * Whether an address may be written where a browser follows or loads it: the last check, just before
     * it is written, after the server rewrote the page's addresses for its depth (site.md §3.1; the review
     * of the plugins' parts, 2026-12-11). Read as a browser reads it (the C0 controls and spaces at either
     * end and every tab and line break dropped): one with a scheme only http or https, and a link's
     * ("href": a link's address, a quotation's source) mailto or tel too. An embed's ("embed") is a path of
     * this site (not "//" nor "\\", another host from the root) or one of the places it may load
     * ($embedSources with a scheme). The source's checks let nothing else through; one that is not so
     * is not written (Renderer::renderNode). Shared with render.mjs's safeUrl.
     *
     * @param list<string> $embedSources
     */
    public static function safeUrl(string $value, string $kind, array $embedSources = []): bool
    {
        $read = str_replace(["\t", "\n", "\r"], '', trim($value, "\x00..\x20"));
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.\-]*):/', $read, $m) === 1) {
            $scheme = strtolower($m[1]);
            if ($kind === 'embed') {
                foreach ($embedSources as $source) {
                    if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $source) === 1 && str_starts_with($read, $source)) {
                        return true;
                    }
                }
                return false;
            }
            return $scheme === 'http' || $scheme === 'https' || ($kind === 'href' && ($scheme === 'mailto' || $scheme === 'tel'));
        }
        return $kind !== 'embed' || preg_match('#^[/\\\\]{2}#', $read) !== 1;
    }

    /** $node without the addresses safeUrl would not write (the same node when there is none). */
    private function withSafeUrls(Node $node): Node
    {
        $drop = [];
        foreach ($this->urlKinds[$node->type] ?? [] as $attr => $kind) {
            $value = $node->props[$attr] ?? null;
            if (is_string($value) && !self::safeUrl($value, $kind, $this->schema['embedSources'] ?? [])) {
                $drop[$attr] = true;
            }
        }
        if ($drop === []) {
            return $node;
        }
        $safe = clone $node;
        $safe->props = array_diff_key($node->props, $drop);
        return $safe;
    }

    /** The same renderer, filling each Collection with what $collection writes (data.md §4). */
    public function withCollection(\Closure $collection): self
    {
        $copy = clone $this;
        $copy->collection = $collection;
        return $copy;
    }

    /** The same renderer, filling each language switch with what $langSwitch writes (i18n.md §4). */
    public function withLangSwitch(\Closure $langSwitch): self
    {
        $copy = clone $this;
        $copy->langSwitch = $langSwitch;
        return $copy;
    }

    /** The same renderer, writing each form with the address $formAction gives (rendering.md §7.15). */
    public function withFormAction(?\Closure $formAction): self
    {
        $copy = clone $this;
        $copy->formAction = $formAction;
        return $copy;
    }

    /** The same renderer, whose stylesheet has the forms' rules when $formStyles says so (rendering.md §7.15). */
    public function withFormStyles(\Closure $formStyles): self
    {
        $copy = clone $this;
        $copy->formStyles = $formStyles;
        return $copy;
    }

    /**
     * The same renderer, expanding each Part with the definitions $parts names (rendering.md §7.20);
     * a part that cannot be expanded throws PartError. Null: a Part writes nothing. $lenient as Parts::expand's.
     *
     * @param array<string, Document>|null $parts
     */
    public function withParts(?array $parts, bool $lenient = false): self
    {
        $copy = clone $this;
        $copy->parts = $parts;
        $copy->partsLenient = $lenient;
        return $copy;
    }

    /**
     * The page to write: as it is without parts, otherwise expanded, with the Html blocks that came
     * from parts (by spl_object_id), which are written sanitized whatever $trustRaw says.
     *
     * @return array{0:Document,1:array<int,true>}
     */
    private function expanded(Document $doc): array
    {
        if ($this->parts === null) {
            return [$doc, []];
        }
        $this->expander ??= new Parts(new SourceFormat($this->schema));
        return $this->expander->expand($doc, $this->parts, $this->partsLenient);
    }

    /**
     * The same renderer, putting the page in $template, its layout (rendering.md §7.21), before the parts
     * are expanded; a layout that cannot take it throws TemplateError. Null: the page as it is.
     */
    public function withTemplate(?Document $template): self
    {
        $copy = clone $this;
        $copy->template = $template;
        return $copy;
    }

    /**
     * The same renderer, whose links to the blog's contents and its feed (BlogLink) go to $blogHref and
     * $feedHref, as seen from the page written (rendering.md §7.21). Null: such a link is its words only.
     * A value that is not an http(s) address or a path of this host throws RenderError (E_BLOG_HREF).
     */
    public function withBlogLinks(?string $blogHref, ?string $feedHref): self
    {
        foreach (['blogHref' => $blogHref, 'feedHref' => $feedHref] as $key => $v) {
            if ($v !== null && preg_match(self::BLOG_HREF, $v) !== 1) {
                throw new RenderError('E_BLOG_HREF', $key, Messages::said('source-errors.page.blog-link'));
            }
        }
        $copy = clone $this;
        $copy->blogHref = $blogHref;
        $copy->feedHref = $feedHref;
        return $copy;
    }

    /** The same renderer, filling each box of the blog's with what $blog writes (rendering.md §7.21). */
    public function withBlog(\Closure $blog): self
    {
        $copy = clone $this;
        $copy->blog = $blog;
        return $copy;
    }

    /** The same renderer, whose stylesheet has the layouts' rules when $layoutStyles says so (rendering.md §7.21). */
    public function withLayoutStyles(\Closure $layoutStyles): self
    {
        $copy = clone $this;
        $copy->layoutStyles = $layoutStyles;
        return $copy;
    }

    /** The same renderer, whose stylesheet ends with the plugins' styles $pluginStyles gives when it is written (plugins.md §12). */
    public function withPluginStyles(\Closure $pluginStyles): self
    {
        $copy = clone $this;
        $copy->pluginStyles = $pluginStyles;
        return $copy;
    }

    /**
     * The plugins' styles as lines of the stylesheet, after a line naming each plugin. Checked again here,
     * after the server's checker (E_STYLES): a list of {id, css}, an id of a plugin's form, a css with
     * no "<" (it is put in a <style> in the editor's preview), no backslash and no comment.
     *
     * @return list<string>
     */
    private static function pluginStyleLines(mixed $styles): array
    {
        if (!is_array($styles) || !array_is_list($styles)) {
            throw new RenderError('E_STYLES', 'pluginStyles', Messages::said('source-errors.styles.list'));
        }
        $lines = [];
        foreach ($styles as $i => $s) {
            if (!is_array($s) || array_keys($s) !== ['id', 'css']) {
                throw new RenderError('E_STYLES', "pluginStyles[{$i}]", Messages::said('source-errors.styles.only'));
            }
            if (!is_string($s['id']) || preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $s['id']) !== 1) {
                throw new RenderError('E_STYLES', "pluginStyles[{$i}].id", Messages::said('source-errors.styles.id'));
            }
            if (!is_string($s['css']) || !self::stylesGuarded($s['css'])) {
                throw new RenderError('E_STYLES', "pluginStyles[{$i}].css", Messages::said('source-errors.styles.checked'));
            }
            array_push($lines, "/* plugin {$s['id']} */", $s['css']);
        }
        return $lines;
    }

    /**
     * The plugins' styles that passed stylesGuarded(), kept as they were (each page written asks again
     * with the same styles: the second review of #263, low 2). At most STYLES_GUARDED_KEPT.
     *
     * @var array<string, true>
     */
    private static array $stylesGuarded = [];
    private const STYLES_GUARDED_KEPT = 64;

    /**
     * The guard after the server's checker (E_STYLES): no "<" (it is put in a <style> in the preview), no
     * backslash, no comment, no @ rule but @media (a layer's !important would be stronger than the
     * preview's marks: the second review of #263), and brackets closed (bracketsClosed).
     */
    private static function stylesGuarded(string $css): bool
    {
        if (isset(self::$stylesGuarded[$css])) {
            return true;
        }
        if (preg_match('/[<\\\\]|\/\*|\*\/|@(?!media )/', $css) !== 0 || !self::bracketsClosed($css)) {
            return false;
        }
        if (count(self::$stylesGuarded) >= self::STYLES_GUARDED_KEPT) {
            self::$stylesGuarded = [];
        }
        self::$stylesGuarded[$css] = true;
        return true;
    }

    /**
     * Whether every bracket of $css ("[", "(", "{") is closed by its own kind, innermost first, outside
     * its strings (the review of #263, low 1): one left open takes all after it, the next plugin's
     * styles and the preview's marks. A string not closed, or one with a line break in it (the browser
     * ends a string there: the second review of #263), is as a bracket not closed. Only the quotes,
     * brackets and line breaks are looked at, the rest taken out first (the same review, low 2).
     */
    private static function bracketsClosed(string $css): bool
    {
        $css = (string) preg_replace('/[^"\'\[\](){}\n\r\f]+/', '', $css);
        $open = [];
        $pairs = [']' => '[', ')' => '(', '}' => '{'];
        $n = strlen($css);
        for ($i = 0; $i < $n; $i++) {
            $c = $css[$i];
            if ($c === '"' || $c === "'") {
                $end = strpos($css, $c, $i + 1);
                if ($end === false || strpbrk(substr($css, $i + 1, $end - $i - 1), "\n\r\f") !== false) {
                    return false;
                }
                $i = $end;
            } elseif ($c === '[' || $c === '(' || $c === '{') {
                $open[] = $c;
            } elseif (isset($pairs[$c]) && array_pop($open) !== $pairs[$c]) {
                return false;
            }
        }
        return $open === [];
    }

    /** The page in its layout (withTemplate), or as it is. */
    private function templated(Document $doc): Document
    {
        if ($this->template === null) {
            return $doc;
        }
        $this->templater ??= new Templates(new SourceFormat($this->schema));
        return $this->templater->expandTemplate($this->template, $doc);
    }

    /** The same renderer, whose theme is what $theme gives each time it writes (design.md §4). */
    public function withTheme(\Closure $theme): self
    {
        $copy = clone $this;
        $copy->themeFrom = $theme;
        $copy->checkedTheme = null;
        return $copy;
    }

    /** The theme to write with now, checked as the constructor checks its own. */
    private function theme(): array
    {
        if ($this->themeFrom === null) {
            return $this->theme;
        }
        $theme = ($this->themeFrom)();
        if ($theme !== $this->checkedTheme) {
            self::validateTheme($this->schema, $theme);
            $this->checkedTheme = $theme;
        }
        return $theme;
    }

    /** The shapes of a field's range written (forms.md §2.3): a day, a number, a step. */
    private const FORM_DATE = '[0-9]{4}-[0-9]{2}-[0-9]{2}';
    private const FORM_NUMBER = '-?[0-9]{1,10}(?:\.[0-9]{1,6})?';
    private const FORM_STEP = '[0-9]{1,10}(?:\.[0-9]{1,6})?';

    /** The name of a form's field for robots (rendering.md §7.15). */
    public function formTrap(): string
    {
        return $this->schema['forms']['trap'];
    }

    /** The longest value a field of $type takes, as its maxlength says (rendering.md §7.15); null for none. */
    public function formMaxLength(string $type): ?int
    {
        return $this->schema['forms']['maxLength'][$type] ?? null;
    }

    public static function fromFiles(string $root, ?array $theme = null): self
    {
        $read = static fn (string $p): array => json_decode((string) file_get_contents($root . $p), true, 512, JSON_THROW_ON_ERROR);
        return new self($read('/schema.json'), $theme ?? $read('/theme.default.json'), (string) file_get_contents($root . '/render/base.css'));
    }

    private static function escapeText(string $s): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $s);
    }

    private static function escapeAttr(string $s): string
    {
        return str_replace('"', '&quot;', self::escapeText($s));
    }

    private static function slug(string $value): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '-', strtolower($value));
    }

    // json_decode gives [] for both {} and []; a theme group must not be a list with entries.
    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    /** @param array<string, string|\Closure> $optional keys that may be left out, each with its own pattern (or a test of its own) */
    private static function checkGroup(array $theme, string $group, array $keys, string $re, array $optional = []): void
    {
        $values = $theme[$group] ?? null;
        if (!self::isObject($values)) {
            throw new RenderError('E_THEME', $group, Messages::said('source-errors.option.object'));
        }
        foreach ($keys as $k) {
            if (!array_key_exists($k, $values)) {
                throw new RenderError('E_THEME', "{$group}.{$k}", Messages::said('source-errors.option.missing'));
            }
            if (!is_string($values[$k]) || preg_match($re, $values[$k]) !== 1) {
                throw new RenderError('E_THEME', "{$group}.{$k}", Messages::said('source-errors.option.value'));
            }
        }
        foreach ($optional as $k => $okRe) {
            if (!array_key_exists($k, $values)) {
                continue;
            }
            $ok = $okRe instanceof \Closure ? $okRe($values[$k]) : is_string($values[$k]) && preg_match($okRe, $values[$k]) === 1;
            if (!$ok) {
                throw new RenderError('E_THEME', "{$group}.{$k}", Messages::said('source-errors.option.value'));
            }
        }
        foreach (array_keys($values) as $k) {
            if (!in_array((string) $k, $keys, true) && !array_key_exists((string) $k, $optional)) {
                throw new RenderError('E_THEME', "{$group}.{$k}", Messages::said('source-errors.option.key'));
            }
        }
    }

    /**
     * The theme's font stylesheets as links. A page that loads a stylesheet of Google Fonts connects to
     * its two hosts first (design.md §4): the stylesheet's, and the fonts' it names (fetched without
     * credentials, hence crossorigin). An operator's stylesheet elsewhere gets none: where its fonts
     * come from is not known.
     *
     * @return list<string>
     */
    private static function fontLinks(mixed $stylesheet): array
    {
        $hrefs = (array) ($stylesheet ?? []);
        $google = array_filter($hrefs, static fn (string $href): bool => str_starts_with($href, 'https://fonts.googleapis.com/')) !== [];
        return [
            ...($google ? ['<link rel="preconnect" href="https://fonts.googleapis.com">', '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'] : []),
            ...array_map(static fn (string $href): string => '<link rel="stylesheet" href="' . self::escapeAttr($href) . '">', $hrefs),
        ];
    }

    private static function fontStylesheetsOk(mixed $v): bool
    {
        $one = static fn (mixed $s): bool => is_string($s) && preg_match(self::FONT_STYLESHEET, $s) === 1;
        if (!is_array($v)) {
            return $one($v);
        }
        return array_is_list($v) && $v !== [] && count($v) <= self::MAX_FONT_STYLESHEETS && array_filter($v, static fn (mixed $s): bool => !$one($s)) === [];
    }

    /** The relative luminance of WCAG 2.2 of a theme's colour (#rgb, #rrggbb, #rrggbbaa; its alpha left out), as JS gives it. */
    private static function luminance(string $hex): float
    {
        $h = strlen($hex) === 4 ? $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3] : substr($hex, 1, 6);
        $lin = static function (int $i) use ($h): float {
            $s = hexdec(substr($h, $i, 2)) / 255;
            return $s <= 0.04045 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };
        return 0.2126 * $lin(0) + 0.7152 * $lin(2) + 0.0722 * $lin(4);
    }

    private static function checkScalar(array $theme, string $key, string $re): void
    {
        if (!is_string($theme[$key] ?? null) || preg_match($re, $theme[$key]) !== 1) {
            throw new RenderError('E_THEME', $key, Messages::said('source-errors.option.value'));
        }
    }

    // Throws RenderError on the first problem, in a fixed order shared with JS.
    public static function validateTheme(array $schema, mixed $theme): void
    {
        if (!self::isObject($theme)) {
            throw new RenderError('E_THEME', '', Messages::said('source-errors.theme.object'));
        }
        $groups = self::themeGroups($schema);
        self::checkGroup($theme, 'space', ...$groups['space']);
        self::checkGroup($theme, 'fontSize', ...$groups['fontSize']);
        self::checkGroup($theme, 'width', ...$groups['width']);
        self::checkScalar($theme, 'radius', self::THEME_SCALARS['radius']);
        self::checkScalar($theme, 'breakpoint', self::THEME_SCALARS['breakpoint']);
        self::checkGroup($theme, 'color', ...$groups['color']);
        self::checkGroup($theme, 'font', ...$groups['font']);
        if (array_key_exists('decor', $theme)) {
            self::checkGroup($theme, 'decor', ...$groups['decor']);
        }
        if (array_key_exists('logo', $theme)) {
            self::checkGroup($theme, 'logo', ...$groups['logo']);
        }
        $known = [...array_keys($groups), ...array_keys(self::THEME_SCALARS)];
        foreach (array_keys($theme) as $k) {
            if (!in_array((string) $k, $known, true)) {
                throw new RenderError('E_THEME', (string) $k, Messages::said('source-errors.option.key'));
            }
        }
    }

    /** A theme's values that are no group, with their check. */
    private const THEME_SCALARS = ['radius' => self::LENGTH, 'breakpoint' => self::BREAKPOINT];

    /**
     * A theme's groups, each [the keys it must have, their check, the keys it may have with theirs], as
     * render.mjs's themeGroups: what validateTheme checks and knownTheme keeps, written once (a key added
     * here is known to both).
     *
     * @return array<string, array{0: list<string>, 1: string, 2: array<string, string|\Closure>}>
     */
    private static function themeGroups(array $schema): array
    {
        return [
            'space' => [$schema['tokens']['space'], self::LENGTH, []],
            'fontSize' => [$schema['theme']['fontSize'], self::LENGTH, array_fill_keys($schema['theme']['fontSizeOptional'], self::HEADING_SIZE)],
            'width' => [$schema['theme']['width'], self::LENGTH, []],
            'color' => [$schema['theme']['color'], self::COLOR, array_fill_keys($schema['theme']['colorOptional'], self::COLOR)],
            'font' => [['body'], self::FONT, ['stylesheet' => self::fontStylesheetsOk(...), 'lineHeight' => self::LINE_HEIGHT, 'buttonWeight' => self::WEIGHT, 'heading' => self::FONT]],
            // Groups a theme may leave out: looks chosen by name, and the sizes of square logos.
            'decor' => [[], '', array_map(static fn (array $values): string => '/^(?:' . implode('|', array_map(static fn (string $v): string => preg_quote($v, '/'), $values)) . ')$/D', $schema['theme']['decor'])],
            'logo' => [[], '', array_fill_keys($schema['theme']['logo'], self::SIZE)],
        ];
    }

    /** A look chosen by a name that a later version may add (decor): a name, not any text. */
    private const DECOR_NAME = '/^[a-z][a-z0-9-]{0,31}$/D';

    /**
     * A theme as this version reads one from a file (theme.json; updates.md §11), as render.mjs's
     * knownTheme: what a later version may have written that this one does not know left out, so that
     * the site is served with the rest. Left out: a key no group of this version has (a group, or a key
     * in one), and a look (decor) chosen by a name this version does not have. Returns [the theme without
     * them, their places ("fontSize.h9", "shadow") in the order of their bytes (UTF-8: of their code
     * points)]. What it keeps is not checked here: validateTheme checks it as before; a theme that is no
     * object is returned as it is.
     *
     * @return array{0: mixed, 1: list<string>}
     */
    public static function knownTheme(array $schema, mixed $theme): array
    {
        if (!self::isObject($theme)) {
            return [$theme, []];
        }
        // The keys of each group, as validateTheme checks them (themeGroups).
        $groups = array_map(static fn (array $g): array => [...$g[0], ...array_map('strval', array_keys($g[2]))], self::themeGroups($schema));
        $unknown = [];
        $out = [];
        foreach ($theme as $k => $values) {
            $k = (string) $k;
            if (array_key_exists($k, self::THEME_SCALARS)) {
                $out[$k] = $values;
                continue;
            }
            if (!array_key_exists($k, $groups)) {
                $unknown[] = $k;
                continue;
            }
            // A group of keys from "0" up is read as an array here, and as an object by render.mjs, which
            // reads a group written as an array as one with keys from "0" up: either way its keys are
            // its places, none of them known, and the two leave out the same (an empty one stays empty).
            if (!is_array($values)) {
                $out[$k] = $values;
                continue;
            }
            $kept = [];
            foreach ($values as $key => $v) {
                $key = (string) $key;
                $laterLook = $k === 'decor' && in_array($key, $groups['decor'], true) && is_string($v) && preg_match(self::DECOR_NAME, $v) === 1
                    && !in_array($v, $schema['theme']['decor'][$key], true);
                if (!in_array($key, $groups[$k], true) || $laterLook) {
                    $unknown[] = "{$k}.{$key}";
                } else {
                    $kept[$key] = $v;
                }
            }
            $out[$k] = $kept;
        }
        usort($unknown, 'strcmp');
        return [$out, $unknown];
    }

    private function classesOf(array $comp, array $props): array
    {
        $r = $comp['render'];
        $list = isset($r['class']) ? [$r['class']] : [];
        foreach ($r['classes'] ?? [] as $entry) {
            $parts = explode(':', $entry);
            $attr = $parts[0];
            $prefix = $parts[1] ?? $attr;
            if (array_key_exists($attr, $props)) {
                $list[] = 'wge-' . $prefix . '-' . self::slug($props[$attr]);
            }
        }
        return $list;
    }

    /** @return array{0:string,1:string} [tag, start tag] */
    private function openTag(array $comp, Node $node): array
    {
        $r = $comp['render'];
        $tag = (string) preg_replace_callback('/\{([a-z]+)\}/', static fn (array $m): string => $node->props[$m[1]], $r['tag']);
        // A tag chosen by an attribute that is there (a numbered list is <ol>, rendering.md §7.16).
        foreach ($r['tagWith'] ?? [] as $attr => $other) {
            if (array_key_exists((string) $attr, $node->props)) {
                $tag = $other;
            }
        }
        $s = '<' . $tag;
        $classes = $this->classesOf($comp, $node->props);
        if ($classes !== []) {
            $s .= ' class="' . implode(' ', $classes) . '"';
        }
        return [$tag, $s . self::attrsOf($r, $node->props) . $this->sourceAttrs($r, $node->props) . '>'];
    }

    /**
     * The attributes the place an Embed loads from asks for (embedRules, rendering.md §7.17): a video
     * player's, after the fixed ones. Other places get none, so their iframes are as before.
     */
    private function sourceAttrs(array $r, array $props): string
    {
        $value = isset($r['sourceAttrs']) ? ($props[$r['sourceAttrs']] ?? null) : null;
        if (!is_string($value)) {
            return '';
        }
        foreach ($this->schema['embedRules'] ?? [] as $source => $rule) {
            if (str_starts_with($value, (string) $source)) {
                $s = '';
                foreach ($rule['attrs'] as [$k, $v]) {
                    $s .= ' ' . $k . '="' . self::escapeAttr($v) . '"';
                }
                return $s;
            }
        }
        return '';
    }

    /**
     * The attributes a part's props give ("attrs"), its fixed ones unless a prop of the same name
     * gives it ("fixed": an Image's loading), and those that come with a prop ("with": rel="noopener"
     * with a target, rendering.md §7.13).
     */
    private static function attrsOf(array $r, array $props): string
    {
        $s = '';
        foreach ($r['attrs'] ?? [] as $attr) {
            if (array_key_exists($attr, $props)) {
                $s .= ' ' . $attr . '="' . self::escapeAttr($props[$attr]) . '"';
            }
        }
        foreach ($r['fixed'] ?? [] as [$k, $v]) {
            if (!(in_array($k, $r['attrs'] ?? [], true) && array_key_exists($k, $props))) {
                $s .= ' ' . $k . '="' . self::escapeAttr($v) . '"';
            }
        }
        foreach ($r['with'] ?? [] as $attr => $pairs) {
            if (array_key_exists((string) $attr, $props)) {
                foreach ($pairs as [$k, $v]) {
                    $s .= ' ' . $k . '="' . self::escapeAttr($v) . '"';
                }
            }
        }
        return $s;
    }

    private static function hasSkipLink(Node $node): bool
    {
        if ($node->type === 'SkipLink') {
            return true;
        }
        foreach ($node->children ?? [] as $child) {
            if (self::hasSkipLink($child)) {
                return true;
            }
        }
        return false;
    }

    /** @param Node[] $children */
    private function inline(array $children): string
    {
        $out = '';
        foreach ($children as $c) {
            $out .= $c->type === 'text' ? self::escapeText($c->value) : $this->renderNode($c, '', false);
        }
        return $out;
    }

    /** The words a form writes, in the page's language (§7.15): its own, its primary subtag's, or Japanese. */
    private function wordsFor(string $lang): array
    {
        $words = $this->schema['forms']['words'];
        return $words[$lang] ?? $words[strtolower(explode('-', $lang)[0])] ?? $words['ja'];
    }

    // A field of a form (rendering.md §7.15): its label (with "required" in words when it is), its
    // hint and its control, in a box of its own. The ids come from the form's name and the field's.
    // Radio buttons and a group of check boxes are a fieldset named by its legend, each choice's id the
    // field's and its number after "_" (which no field's name has, so no other field's id is one).
    private function renderField(Node $node, string $indent, array $ctx): string
    {
        $p = $node->props;
        $words = $this->wordsFor($ctx['lang'] ?? 'ja');
        $id = 'wge-' . ($ctx['form']['name'] ?? '') . '_' . $p['name'];
        // A group of check boxes required says so in its legend; its boxes are not each required (that
        // would be all of them): the server checks "one at least" (forms.md §2.3).
        $required = ($p['required'] ?? null) === 'true';
        $check = $p['type'] === 'checkbox';
        $group = $p['type'] === 'radio' || $p['type'] === 'checkboxes';
        $hint = isset($p['hint']) && $p['hint'] !== '' ? '<p class="wge-field-hint" id="' . $id . '_hint">' . self::escapeText($p['hint']) . '</p>' : null;
        $mark = $required ? ' <span class="wge-field-required">' . self::escapeText($words['required']) . '</span>' : '';
        $label = $group ? '<legend class="wge-field-label">' . self::escapeText($p['label']) . $mark . '</legend>' : '<label class="wge-field-label" for="' . $id . '">' . self::escapeText($p['label']) . $mark . '</label>';
        $named = ' id="' . $id . '" name="' . $p['name'] . '"';
        $typed = in_array($p['type'], ['text', 'email', 'tel', 'textarea', 'select'], true);
        $tail = ($required ? ' required=""' : '') . (isset($p['autocomplete']) && $typed ? ' autocomplete="' . $p['autocomplete'] . '"' : '') . ($hint !== null ? ' aria-describedby="' . $id . '_hint"' : '');
        $max = $this->schema['forms']['maxLength'][$p['type']] ?? null;
        if ($group) {
            $box = $p['type'] === 'radio' ? 'radio' : 'checkbox';
            $lines = $hint === null ? [$label] : [$label, $hint];
            foreach (isset($p['options']) ? explode('|', $p['options']) : [] as $i => $c) {
                $n = $i + 1;
                $lines[] = '<div class="wge-field-choice"><input class="wge-field-check" type="' . $box . '" id="' . $id . '_' . $n . '" name="' . $p['name'] . '" value="' . self::escapeAttr($c) . '"' . ($required && $p['type'] === 'radio' ? ' required=""' : '') . '><label for="' . $id . '_' . $n . '">' . self::escapeText($c) . '</label></div>';
            }
            $out = '<fieldset class="wge-field" id="' . $id . '"' . ($hint !== null ? ' aria-describedby="' . $id . '_hint"' : '') . '>';
            foreach ($lines as $line) {
                $out .= "\n" . $indent . '  ' . $line;
            }
            return $out . "\n" . $indent . '</fieldset>';
        }
        // A range (forms.md §2.3), written only in the shape its kind takes (publishing refuses another).
        $range = static function (string $attr, string $pattern) use ($p): string {
            $v = $p[$attr] ?? null;
            return is_string($v) && preg_match('/^' . $pattern . '$/D', $v) === 1 ? ' ' . $attr . '="' . $v . '"' : '';
        };
        if ($p['type'] === 'date') {
            // max: a year of four digits, as the server takes (a browser lets one type six), unless an earlier last day is written.
            $last = $range('max', self::FORM_DATE);
            $control = ['<input class="wge-field-input" type="date"' . $named . $range('min', self::FORM_DATE) . ($last !== '' ? $last : ' max="9999-12-31"') . $tail . '>'];
        } elseif ($p['type'] === 'number' && ($bounds = $range('min', self::FORM_NUMBER) . $range('max', self::FORM_NUMBER) . $range('step', self::FORM_STEP)) !== '') {
            // With a least, a most or a step: a number box the browser checks (range, step), as the server does.
            $control = ['<input class="wge-field-input" type="number"' . $named . $bounds . $tail . '>'];
        } elseif ($p['type'] === 'number') {
            // Digits only, as the server takes: a text box the browser checks (pattern, maxlength) and phones type in digits.
            $control = ['<input class="wge-field-input" type="text" inputmode="numeric" pattern="[0-9]*"' . $named . ' maxlength="' . $max . '" title="' . self::escapeAttr($words['digits']) . '"' . $tail . '>'];
        } elseif ($p['type'] === 'textarea') {
            $control = ['<textarea class="wge-field-input"' . $named . ' rows="6" maxlength="' . $max . '"' . $tail . '></textarea>'];
        } elseif ($p['type'] === 'select') {
            $control = ['<select class="wge-field-input"' . $named . $tail . '>', '  <option value="">' . self::escapeText($words['choose']) . '</option>'];
            foreach (isset($p['options']) ? explode('|', $p['options']) : [] as $c) {
                $control[] = '  <option value="' . self::escapeAttr($c) . '">' . self::escapeText($c) . '</option>';
            }
            $control[] = '</select>';
        } elseif ($check) {
            $control = ['<input class="wge-field-check" type="checkbox"' . $named . ' value="on"' . $tail . '>'];
        } else {
            $control = ['<input class="wge-field-input" type="' . $p['type'] . '"' . $named . ' maxlength="' . $max . '"' . $tail . '>'];
        }
        $hints = $hint === null ? [] : [$hint];
        $lines = $check ? [...$control, $label, ...$hints] : [$label, ...$hints, ...$control];
        $out = '<div class="wge-field' . ($check ? ' wge-field-checkbox' : '') . '">';
        foreach ($lines as $line) {
            $out .= "\n" . $indent . '  ' . $line;
        }
        return $out . "\n" . $indent . '</div>';
    }

    // A contact form (rendering.md §7.15). Only where the server says where it sends (withFormAction)
    // does it send: with that address, and a field robots fill in and people do not see. Otherwise it
    // says it cannot be sent and its button is disabled, so nothing typed goes anywhere (a form with
    // no address would post to the page itself).
    private function renderForm(array $comp, Node $node, string $indent, bool|array $trustRaw, array $ctx): string
    {
        $action = $this->formAction === null ? null : ($this->formAction)($node->props);
        $live = is_string($action) && $action !== '';
        $words = $this->wordsFor($ctx['lang'] ?? 'ja');
        $inner = $indent . '  ';
        [$tag, $open] = $this->openTag($comp, $node);
        if ($live) {
            $open = substr($open, 0, -1) . ' action="' . self::escapeAttr($action) . '">';
            $trapId = 'wge-' . $node->props['name'] . '-trap';
            $kids = ['<div class="wge-form-trap" aria-hidden="true">' . "\n" . $inner . '  <label for="' . $trapId . '">' . self::escapeText($words['trap']) . '</label>' . "\n"
                . $inner . '  <input type="text" id="' . $trapId . '" name="' . $this->schema['forms']['trap'] . '" tabindex="-1" autocomplete="off">' . "\n" . $inner . '</div>'];
        } else {
            $kids = ['<p class="wge-form-closed">' . self::escapeText($words['closed']) . '</p>'];
        }
        $own = ['form' => ['name' => $node->props['name'], 'live' => $live]] + $ctx;
        foreach ($node->children as $c) {
            $s = $this->renderNode($c, $inner, $trustRaw, $own);
            if ($s !== null) {
                $kids[] = $s;
            }
        }
        $out = $open;
        foreach ($kids as $k) {
            $out .= "\n" . $inner . $k;
        }
        return $out . "\n" . $indent . '</' . $tag . '>';
    }

    // A block with lines of its own around its children (rendering.md §7.17). A disclosure writes its
    // summary first, from an attribute. A quotation with a source goes in a <figure>, the source as
    // its caption: a link when the quotation names its address.
    private function renderFramed(array $comp, Node $node, string $indent, bool|array $trustRaw, array $ctx): string
    {
        $r = $comp['render'];
        $p = $node->props;
        $cap = isset($r['caption']) && is_string($p[$r['caption']['attr']] ?? null) && $p[$r['caption']['attr']] !== '' ? $r['caption'] : null;
        $own = $cap !== null ? $indent . '  ' : $indent;
        $inner = $own . '  ';
        [$tag, $open] = $this->openTag($comp, $node);
        $lines = [];
        if (isset($r['summary'])) {
            $lines[] = '<summary class="' . $r['summary']['class'] . '">' . self::escapeText($p[$r['summary']['attr']] ?? '') . '</summary>';
        }
        foreach ($node->children as $c) {
            $s = $this->renderNode($c, $inner, $trustRaw, $ctx);
            if ($s !== null) {
                $lines[] = $s;
            }
        }
        $body = $open;
        foreach ($lines as $line) {
            $body .= "\n" . $inner . $line;
        }
        $body .= ($lines === [] ? '' : "\n" . $own) . '</' . $tag . '>';
        if ($cap === null) {
            return $body;
        }
        $words = self::escapeText($p[$cap['attr']]);
        $source = array_key_exists($cap['href'], $p) ? '<a href="' . self::escapeAttr($p[$cap['href']]) . '">' . $words . '</a>' : $words;
        return '<figure class="' . $cap['class'] . '">' . "\n" . $own . $body . "\n" . $own . '<figcaption class="' . $cap['captionClass'] . '">' . $source . '</figcaption>' . "\n" . $indent . '</figure>';
    }

    // Returns null for nodes that are not published (comments; a Part left as it is, no parts given,
    // and a Fill). Html content is sanitized unless $trustRaw says its author may publish raw HTML
    // (§7), and always when it came from a part. $ctx carries the page's language ("lang"), the form
    // being written ("form") and the Html blocks that came from parts ("partRaws", by spl_object_id).
    private function renderNode(Node $node, string $indent, bool|array $trustRaw, array $ctx = []): ?string
    {
        if ($node->type === 'comment' || $node->type === 'Part' || $node->type === 'Fill') {
            return null;
        }
        $comp = $this->components[$node->type];
        if ($comp['kind'] === 'raw') {
            // As written: every Html ($trustRaw true), or those of the contents listed (an admin trusted
            // them, rendering.md §7.23); never one from a part, nor one that does not end closed.
            $trusted = $trustRaw === true || (is_array($trustRaw) && in_array($node->raw, $trustRaw, true));
            return $trusted && !isset($ctx['partRaws'][spl_object_id($node)]) && HtmlSanitizer::rawProblem($node->raw) === null
                ? $node->raw : $this->sanitizers[$node->type]->sanitize($node->raw);
        }
        // An address safeUrl would not write is left out, as if it were not there.
        $node = $this->withSafeUrls($node);
        // A layout's Content left as it is (no page put in it) writes nothing (rendering.md §7.21).
        if ($comp['render']['content'] ?? false) {
            return null;
        }
        // A link to the blog's contents or its feed: to where the server says for the page, its
        // classes saying which; where there is none (no blog, no feed), its words only (§7.21).
        if ($comp['render']['blogLink'] ?? false) {
            $href = ($node->props['to'] ?? null) === 'feed' ? $this->feedHref : $this->blogHref;
            $words = $this->inline($node->children);
            if ($href === null) {
                return $words;
            }
            [$tag, $open] = $this->openTag($comp, $node);
            return substr($open, 0, -1) . ' href="' . self::escapeAttr($href) . '">' . $words . '</' . $tag . '>';
        }
        // A form, its fields and its button (rendering.md §7.15).
        if ($comp['render']['field'] ?? false) {
            return $this->renderField($node, $indent, $ctx);
        }
        if ($comp['render']['form'] ?? false) {
            return $this->renderForm($comp, $node, $indent, $trustRaw, $ctx);
        }
        if ($comp['render']['submit'] ?? false) {
            [$tag, $open] = $this->openTag($comp, $node);
            return (($ctx['form']['live'] ?? false) ? $open : substr($open, 0, -1) . ' disabled="">') . $this->inline($node->children) . '</' . $tag . '>';
        }
        // A disclosure and a quotation (rendering.md §7.17).
        if (isset($comp['render']['summary']) || isset($comp['render']['caption'])) {
            return $this->renderFramed($comp, $node, $indent, $trustRaw, $ctx);
        }
        [$tag, $open] = $this->openTag($comp, $node);
        if ($comp['kind'] === 'void' || $comp['kind'] === 'inline-void') {
            // An element that HTML does not leave open (iframe) still gets its end tag. A block that
            // may link (a picture with a link, rendering.md §7.7) is wrapped in <a> when it has one.
            // A list of data the server writes: its lines go inside, the end tag on a line of its own.
            if (($comp['render']['collection'] ?? false) && $this->collection !== null) {
                $inside = ($this->collection)($node->props, $indent);
                if ($inside !== null && $inside !== '') {
                    return $open . "\n" . $inside . $indent . '</' . $tag . '>';
                }
            }
            // The language switch, filled the same way (i18n.md §4).
            if (($comp['render']['langSwitch'] ?? false) && $this->langSwitch !== null) {
                $inside = ($this->langSwitch)($indent, $node->props);
                if ($inside !== null && $inside !== '') {
                    return $open . "\n" . $inside . $indent . '</' . $tag . '>';
                }
            }
            // A box of the blog's (a post's date, the list of posts…), filled the same way (§7.21).
            if (($comp['render']['blog'] ?? false) && $this->blog !== null) {
                $inside = ($this->blog)($node->type, $node->props, $indent);
                if ($inside !== null && $inside !== '') {
                    return $open . "\n" . $inside . $indent . '</' . $tag . '>';
                }
            }
            $out =($comp['render']['close'] ?? false) ? $open . '</' . $tag . '>' : $open;
            $link = $comp['render']['link'] ?? null;
            if ($link !== null && array_key_exists($link['attr'], $node->props)) {
                return '<a class="' . $link['class'] . '" href="' . self::escapeAttr($node->props[$link['attr']]) . '"' . self::attrsOf($link, $node->props) . '>' . $out . '</a>';
            }
            return $out;
        }
        if ($comp['kind'] === 'container') {
            // "inner" wraps the children in one more element (a table's rows in <tbody>, which
            // browsers add anyway), so the page's elements are the ones written.
            $wrap = $comp['render']['inner'] ?? null;
            $inner = $indent . ($wrap !== null ? '    ' : '  ');
            // A stacked table's cells say their column's heading (rendering.md §7.22): the table gives its
            // rows the headings' words, and a row gives each of its cells the one of its place.
            $cl = $comp['render']['cellLabels'] ?? null;
            $words = $cl !== null && ($node->props[$cl['attr']] ?? null) === $cl['value'] ? self::columnWords($node) : null;
            $place = 0;
            $kids = [];
            foreach ($node->children as $c) {
                if ($words !== null) {
                    $own = ['cellWords' => $words, 'cellClass' => $cl['class']] + $ctx;
                } elseif (isset($ctx['cellWords'])) {
                    $own = ['cellWords' => null, 'cellWord' => $c->type === 'comment' ? null : ($ctx['cellWords'][$place++] ?? null)] + $ctx;
                } else {
                    $own = $ctx;
                }
                $s = $this->renderNode($c, $inner, $trustRaw, $own);
                if ($s !== null) {
                    $kids[] = $s;
                }
            }
            if ($kids === []) {
                return $wrap !== null ? $open . "<{$wrap}></{$wrap}></{$tag}>" : $open . '</' . $tag . '>';
            }
            $out = $wrap !== null ? $open . "\n" . $indent . "  <{$wrap}>" : $open;
            foreach ($kids as $k) {
                $out .= "\n" . $inner . $k;
            }
            if ($wrap !== null) {
                $out .= "\n" . $indent . "  </{$wrap}>";
            }
            return $out . "\n" . $indent . '</' . $tag . '>';
        }
        $word = $ctx['cellWord'] ?? null;
        $label = ($comp['render']['label'] ?? false) && is_string($word) && preg_match('/[^ \t\n\r]/', $word) === 1
            ? '<span class="' . $ctx['cellClass'] . '" aria-hidden="true">' . self::escapeText($word) . '</span>' : '';
        return $open . $label . $this->inline($node->children) . '</' . $tag . '>';
    }

    /**
     * The words of a table's column headings (rendering.md §7.22), by the place of a cell in its row: from
     * the first row with a heading of a column (scope="col"), its text without its marks (a line break a
     * space); '' where a place has no heading of a column. Null without such a row.
     *
     * @return list<string>|null
     */
    private static function columnWords(Node $table): ?array
    {
        $cells = static fn (Node $row): array => array_values(array_filter($row->children ?? [], static fn (Node $c): bool => $c->type !== 'comment'));
        foreach ($table->children as $row) {
            if ($row->type === 'comment') {
                continue;
            }
            $found = false;
            foreach ($cells($row) as $c) {
                $found = $found || ($c->props['scope'] ?? null) === 'col';
            }
            if ($found) {
                return array_map(static fn (Node $c): string => ($c->props['scope'] ?? null) === 'col' ? self::plainText($c->children ?? []) : '', $cells($row));
            }
        }
        return null;
    }

    /** @param list<Node> $nodes */
    private static function plainText(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $n) {
            $out .= $n->type === 'text' ? (string) $n->value : ($n->type === 'comment' ? '' : ($n->type === 'Br' ? ' ' : self::plainText($n->children ?? [])));
        }
        return $out;
    }

    /**
     * $lang is the page's language, for the words a form writes (rendering.md §7.15). With parts
     * (withParts), each Part is expanded first, and a PartError says why one cannot be (§7.20). With a
     * layout (withTemplate), the page is put in it before that, and a TemplateError says why it cannot be (§7.21).
     */
    public function renderFragment(Document $doc, string $indent = '', bool|array $trustRaw = false, string $lang = 'ja'): string
    {
        [$page, $raws] = $this->expanded($this->templated($doc));
        return $this->fragment($page, $indent, $trustRaw, $lang, $raws);
    }

    /**
     * @param bool|list<string> $trustRaw every Html written as it is, none, or those of these contents (rendering.md §7.23)
     * @param array<int, true> $partRaws the Html blocks that came from parts
     */
    private function fragment(Document $doc, string $indent, bool|array $trustRaw, string $lang, array $partRaws): string
    {
        $out = '';
        foreach ($doc->children as $c) {
            $s = $this->renderNode($c, $indent, $trustRaw, ['lang' => $lang, 'partRaws' => $partRaws]);
            if ($s !== null) {
                $out .= $indent . $s . "\n";
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $head the description and the page's address for search and
     *   sharing (rendering.md §5): description, url and image (absolute), type ("website" or
     *   "article"), siteName, and the rest of §5's table (structuredData: §5.1)
     * @param Document|null $header,$footer the site's header and footer (site.md §5), around <main>;
     *   with parts (withParts), their Parts are expanded as the page's (§7.20), and their links to the
     *   blog go where the page's do (withBlogLinks); only the page is put in its layout (withTemplate, §7.21)
     * @param string|null $headerLang,$footerLang the languages the header and footer are written in, when
     *   the server knows them (i18n.md §5): one other than the page's says so on its element (§7.22)
     * @param bool|list<string> $trustRaw every Html written as it is, none, or those of the contents
     *   listed (an admin trusted them for this page, rendering.md §7.23): a list is the page's own, never
     *   the header's or the footer's (written sanitized then)
     */
    public function renderPage(Document $doc, string $title, string $lang = 'ja', string $stylesheetHref = 'style.css', bool|array $trustRaw = false, array $head = [], ?Document $header = null, ?Document $footer = null, array $scripts = [], ?string $headerLang = null, ?string $footerLang = null): string
    {
        if (preg_match(self::LANG, $lang) !== 1) {
            throw new RenderError('E_LANG', 'lang', Messages::said('source-errors.page.lang'));
        }
        foreach (['headerLang' => $headerLang, 'footerLang' => $footerLang] as $key => $value) {
            if ($value !== null && preg_match(self::LANG, $value) !== 1) {
                throw new RenderError('E_LANG', $key, Messages::said('source-errors.page.lang'));
            }
        }
        $partLang = ['header' => $headerLang ?? $lang, 'footer' => $footerLang ?? $lang];
        [$policy, $scriptTags] = self::scriptLines($scripts, isset($head['analytics']), isset($head['tagManager']));
        // A form in the header or footer never sends: where a form sends is the page's own forms' (§7.15).
        $parts = $this->withFormAction(null);
        // The page, the header and the footer are expanded and written one at a time, so that one
        // expansion is held at once (§7.20); a skip link is looked for in each as it is expanded.
        $skip = false;
        $written = [];
        foreach (['main' => [$this, $doc], 'header' => [$parts, $header], 'footer' => [$parts, $footer]] as $k => [$by, $d]) {
            if ($d !== null) {
                // The page in its layout (withTemplate, §7.21); never the header or the footer.
                [$x, $raws] = $this->expanded($k === 'main' ? $this->templated($d) : $d);
                $skip = $skip || self::hasSkipLink($x);
                $written[$k] = $by->fragment($x, '  ', $k === 'main' || !is_array($trustRaw) ? $trustRaw : false, $partLang[$k] ?? $lang, $raws);
            }
        }
        unset($x, $raws);
        $part = static fn (string $tag, string $class, ?string $html): array => $html === null ? [] : ['<' . $tag . ' class="' . $class . '"' . ($partLang[$tag] === $lang ? '' : ' lang="' . $partLang[$tag] . '"') . '>', $html . '</' . $tag . '>'];
        // The head is checked here, as before (after the page), so that what is written above it
        // (Google Tag Manager's lines) is only ever what was checked.
        $headLines = $this->headLines($title, $head, $lang);
        // The tab's and the search results' title, the site's name with it (head.documentTitle, rendering.md
        // §5.2); og:title and the structured data keep the page's own.
        $shown = is_string($head['documentTitle'] ?? null) && $head['documentTitle'] !== '' ? $head['documentTitle'] : $title;
        return implode("\n", [
            '<!doctype html>',
            '<html lang="' . $lang . '">',
            '<head>',
            '<meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            ...$policy,
            // Google Tag Manager (head.tagManager) as high as may be: after the policy, which must come first to hold.
            ...self::tagManagerLines($head),
            '<title>' . self::escapeText($shown) . '</title>',
            ...$headLines,
            // The theme's fonts, before the site's own stylesheet (rendering.md §4), Google's hosts connected first.
            ...self::fontLinks($this->theme()['font']['stylesheet'] ?? null),
            '<link rel="stylesheet" href="' . self::escapeAttr($stylesheetHref) . '">',
            ...$scriptTags,
            // Google Analytics (head.analytics, checked with the head above) last.
            ...self::analyticsLines($head),
            '</head>',
            '<body>',
            ...$part('header', 'wge-site-header', $written['header'] ?? null),
            // A skip link (rendering.md §7.13) anywhere on the page has the main part to go to.
            $skip ? '<main class="wge-page" id="wge-main">' : '<main class="wge-page">',
            $written['main'] . '</main>',
            ...$part('footer', 'wge-site-footer', $written['footer'] ?? null),
            '</body>',
            '</html>',
            '',
        ]);
    }

    public static function validScriptSource(string $source): bool
    {
        return preg_match(self::SCRIPT_SOURCE, $source) === 1;
    }

    /**
     * The plugins' scripts (rendering.md §7.9): a policy that lets scripts come only from $scripts['source'],
     * and each file with the hash of what it must be. None ([]) writes nothing, so pages without
     * them are as before. A page with Google Analytics ($analytics: head.analytics) lets in two more,
     * fixed, never given: Google's tag, and the site's file that sets it up, beside the plugins'
     * folder (…/_wge/analytics.js; 'self' has it). One with Google Tag Manager ($tagManager:
     * head.tagManager) the same, its file …/_wge/tag-manager.js.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function scriptLines(array $scripts, bool $analytics = false, bool $tagManager = false): array
    {
        if ($scripts === []) {
            return [[], []];
        }
        if (array_is_list($scripts)) {
            throw new RenderError('E_SCRIPTS', 'scripts', Messages::said('source-errors.scripts.object'));
        }
        foreach (array_keys($scripts) as $k) {
            if ($k !== 'source' && $k !== 'files') {
                throw new RenderError('E_SCRIPTS', "scripts.{$k}", Messages::said('source-errors.option.unknown'));
            }
        }
        $source = $scripts['source'] ?? null;
        if (!is_string($source) || preg_match(self::SCRIPT_SOURCE, $source) !== 1) {
            throw new RenderError('E_SCRIPTS', 'scripts.source', Messages::said('source-errors.scripts.source'));
        }
        $files = $scripts['files'] ?? null;
        if (!is_array($files) || !array_is_list($files) || $files === [] || count($files) > self::MAX_SCRIPTS) {
            throw new RenderError('E_SCRIPTS', 'scripts.files', Messages::said('source-errors.scripts.files', ['max' => self::MAX_SCRIPTS]));
        }
        $tags = [];
        foreach ($files as $i => $f) {
            $src = is_array($f) ? ($f['src'] ?? null) : null;
            if (!is_string($src) || preg_match(self::SCRIPT_SRC, $src) !== 1) {
                throw new RenderError('E_SCRIPTS', "scripts.files[{$i}].src", Messages::said('source-errors.scripts.src'));
            }
            $integrity = $f['integrity'] ?? null;
            if (!is_string($integrity) || preg_match(self::INTEGRITY, $integrity) !== 1) {
                throw new RenderError('E_SCRIPTS', "scripts.files[{$i}].integrity", Messages::said('source-errors.scripts.integrity'));
            }
            if (count($f) !== 2) {
                throw new RenderError('E_SCRIPTS', "scripts.files[{$i}]", Messages::said('source-errors.scripts.only'));
            }
            $tags[] = '<script src="' . self::escapeAttr($src) . '" integrity="' . $integrity . '" defer></script>';
        }
        $sources = $source;
        foreach ([[$analytics, 'analytics.js', 'source-errors.scripts.analytics'], [$tagManager, 'tag-manager.js', 'source-errors.scripts.tag-manager']] as [$on, $file, $words]) {
            if (!$on) {
                continue;
            }
            if ($source !== "'self'" && !str_ends_with($source, '/_wge/plugins/')) {
                throw new RenderError('E_SCRIPTS', 'scripts.source', Messages::said($words));
            }
            $sources .= ($source === "'self'" ? '' : ' ' . substr($source, 0, -strlen('plugins/')) . $file) . ' ' . self::GOOGLE_TAG;
        }
        return [['<meta http-equiv="Content-Security-Policy" content="script-src ' . self::escapeAttr($sources) . '; object-src \'none\'; base-uri \'none\'">'], $tags];
    }

    /** Google Analytics and Google Tag Manager (rendering.md §5): {id, src, integrity}, nothing more. */
    private static function googleTagOk(mixed $v, string $idPattern, string $srcPattern): bool
    {
        if (!is_array($v) || count($v) !== 3) {
            return false;
        }
        foreach (['id' => $idPattern, 'src' => $srcPattern, 'integrity' => self::INTEGRITY] as $k => $pattern) {
            if (!is_string($v[$k] ?? null) || preg_match($pattern, $v[$k]) !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * Google Tag Manager (tag-manager.md): the site's file that sets the queue up, run before anything
     * else may (no async, no defer: the parser waits for it), then the container, as Google's own code
     * runs them. Right after the policy, as high in the head as may be (Google's guide).
     *
     * @return list<string>
     */
    private static function tagManagerLines(array $head): array
    {
        $t = $head['tagManager'] ?? null;
        if ($t === null) {
            return [];
        }
        return [
            '<script src="' . self::escapeAttr($t['src']) . '" integrity="' . $t['integrity'] . '"></script>',
            '<script async src="' . self::GOOGLE_TAG . '/gtm.js?id=' . self::escapeAttr($t['id']) . '"></script>',
        ];
    }

    /**
     * Google's tag, then the site's file that sets it up (no script is written in the page itself).
     *
     * @return list<string>
     */
    private static function analyticsLines(array $head): array
    {
        $a = $head['analytics'] ?? null;
        if ($a === null) {
            return [];
        }
        return [
            '<script async src="' . self::GOOGLE_TAG . '/gtag/js?id=' . self::escapeAttr($a['id']) . '"></script>',
            '<script src="' . self::escapeAttr($a['src']) . '" integrity="' . $a['integrity'] . '" defer></script>',
        ];
    }

    /**
     * Structured data (rendering.md §5.1): {type: "WebSite"} for the site's top page, or
     * {type: "BlogPosting", datePublished, dateModified?, breadcrumb?, publisher?} for a post, the
     * breadcrumb the pages above it ({name, url}, the page itself added last), the publisher the site
     * ({name, url}: written as the post's author and publisher, §5.1.3.1). The rest comes from the
     * head and the page.
     */
    private static function structuredDataOk(mixed $v): bool
    {
        if (!is_array($v) || $v === [] || array_is_list($v)) {
            return false;
        }
        $type = $v['type'] ?? null;
        if ($type === 'WebSite') {
            return count($v) === 1;
        }
        if ($type !== 'BlogPosting' || array_diff(array_map('strval', array_keys($v)), ['type', 'datePublished', 'dateModified', 'breadcrumb', 'publisher']) !== []) {
            return false;
        }
        if (!is_string($v['datePublished'] ?? null) || preg_match(self::ISO_DATE, $v['datePublished']) !== 1) {
            return false;
        }
        if (array_key_exists('dateModified', $v) && (!is_string($v['dateModified']) || preg_match(self::ISO_DATE, $v['dateModified']) !== 1)) {
            return false;
        }
        if (array_key_exists('publisher', $v) && !self::namedLinkOk($v['publisher'])) {
            return false;
        }
        if (!array_key_exists('breadcrumb', $v)) {
            return true;
        }
        $crumbs = $v['breadcrumb'];
        if (!is_array($crumbs) || $crumbs === [] || !array_is_list($crumbs) || count($crumbs) > self::MAX_CRUMBS) {
            return false;
        }
        foreach ($crumbs as $c) {
            if (!self::namedLinkOk($c)) {
                return false;
            }
        }
        return true;
    }

    /** {name, url} and nothing more: a name not empty, an absolute http(s) address (a crumb, the publisher). */
    private static function namedLinkOk(mixed $c): bool
    {
        return is_array($c) && count($c) === 2 && is_string($c['name'] ?? null) && $c['name'] !== '' && is_string($c['url'] ?? null) && preg_match(self::ABSOLUTE_URL, $c['url']) === 1;
    }

    /** @var array<string, string>|null what jsonString writes for each character it escapes */
    private static ?array $jsonEscapes = null;

    /**
     * A string in JSON, written here so that JS writes the same bytes. "<", ">" and "&" are escapes
     * too, so no value can end the script or open a comment in it; so are U+2028 and U+2029.
     */
    private static function jsonString(string $s): string
    {
        if (self::$jsonEscapes === null) {
            $escapes = ['"' => '\\"', '\\' => '\\\\', '<' => '\\u003c', '>' => '\\u003e', '&' => '\\u0026', "\u{2028}" => '\\u2028', "\u{2029}" => '\\u2029'];
            for ($i = 0; $i < 0x20; $i++) {
                $escapes[chr($i)] = sprintf('\\u%04x', $i);
            }
            self::$jsonEscapes = $escapes;
        }
        return '"' . strtr($s, self::$jsonEscapes) . '"';
    }

    /**
     * An object from [key, value written already] pairs, in their order.
     *
     * @param list<array{0: string, 1: string}> $pairs
     */
    private static function jsonObject(array $pairs): string
    {
        return '{' . implode(',', array_map(static fn (array $p): string => self::jsonString($p[0]) . ':' . $p[1], $pairs)) . '}';
    }

    /**
     * The page's structured data (rendering.md §5.1), each item a <script type="application/ld+json">
     * of one line. The values are the head's and the page's own: its title, address, description,
     * picture and site name, and the page's language.
     *
     * @return list<string>
     */
    private static function structuredLines(string $title, string $lang, array $head): array
    {
        $d = $head['structuredData'];
        $s = self::jsonString(...);
        $ld = static fn (string $type, array $pairs): string => '<script type="application/ld+json">' . self::jsonObject([['@context', $s('https://schema.org')], ['@type', $s($type)], ...$pairs]) . '</script>';
        if ($d['type'] === 'WebSite') {
            if (!is_string($head['siteName'] ?? null) || $head['siteName'] === '') {
                return [];
            }
            return [$ld('WebSite', [['name', $s($head['siteName'])], ['url', $s($head['url'])], ['inLanguage', $s($lang)]])];
        }
        $post = [['headline', $s($title)]];
        if (is_string($head['description'] ?? null) && $head['description'] !== '') {
            $post[] = ['description', $s($head['description'])];
        }
        if (is_string($head['image'] ?? null)) {
            $post[] = ['image', $s($head['image'])];
        }
        $post[] = ['datePublished', $s($d['datePublished'])];
        if (isset($d['dateModified'])) {
            $post[] = ['dateModified', $s($d['dateModified'])];
        }
        array_push($post, ['inLanguage', $s($lang)], ['url', $s($head['url'])]);
        if (isset($d['publisher'])) {
            // The site, as the post's author and its publisher (rendering.md §5.1.3.1): never a person.
            $org = self::jsonObject([['@type', $s('Organization')], ['name', $s($d['publisher']['name'])], ['url', $s($d['publisher']['url'])]]);
            array_push($post, ['author', $org], ['publisher', $org]);
        }
        $lines = [$ld('BlogPosting', $post)];
        if (isset($d['breadcrumb'])) {
            $items = [];
            foreach ([...$d['breadcrumb'], ['name' => $title, 'url' => $head['url']]] as $i => $c) {
                $items[] = self::jsonObject([['@type', $s('ListItem')], ['position', (string) ($i + 1)], ['name', $s($c['name'])], ['item', $s($c['url'])]]);
            }
            $lines[] = $ld('BreadcrumbList', [['itemListElement', '[' . implode(',', $items) . ']']]);
        }
        return $lines;
    }

    /**
     * The same page in other languages (i18n.md §3): a list of {lang, href}, href absolute, each
     * language once; "x-default" names the page for any other language. Empty is none.
     */
    private static function alternatesOk(mixed $v): bool
    {
        if (!is_array($v) || !array_is_list($v)) {
            return false;
        }
        $langs = [];
        foreach ($v as $a) {
            if (!is_array($a) || count($a) !== 2 || !is_string($a['lang'] ?? null) || !is_string($a['href'] ?? null)) {
                return false;
            }
            if (!($a['lang'] === 'x-default' || preg_match(self::LANG, $a['lang']) === 1) || isset($langs[$a['lang']]) || preg_match(self::ABSOLUTE_URL, $a['href']) !== 1) {
                return false;
            }
            $langs[$a['lang']] = true;
        }
        return true;
    }

    /** The feed of the blog the page is of (blog.md §17): {title, href}, href as a link to it (BLOG_HREF). */
    private static function feedOk(mixed $v): bool
    {
        return is_array($v) && count($v) === 2 && is_string($v['title'] ?? null) && $v['title'] !== '' && is_string($v['href'] ?? null) && preg_match(self::BLOG_HREF, $v['href']) === 1;
    }

    /** @return list<string> */
    private function headLines(string $title, array $head, string $lang): array
    {
        $has = static fn (string $k): bool => array_key_exists($k, $head) && $head[$k] !== null;
        foreach (array_merge(self::HEAD_KEYS, array_keys($head)) as $k) {
            if (!in_array($k, self::HEAD_KEYS, true)) {
                throw new RenderError('E_HEAD', "head.{$k}", Messages::said('source-errors.option.unknown'));
            }
            if (!$has($k)) {
                continue;
            }
            $v = $head[$k];
            $ok = match ($k) {
                'url', 'image' => is_string($v) && preg_match(self::ABSOLUTE_URL, $v) === 1,
                'type' => $v === 'website' || $v === 'article',
                'alternates' => self::alternatesOk($v),
                'icon' => is_string($v) && preg_match(self::ICON, $v) === 1,
                'robots' => $v === 'noindex' || $v === 'noindex-follow',
                'verification' => is_string($v) && preg_match(self::VERIFICATION, $v) === 1,
                'analytics' => self::googleTagOk($v, self::MEASUREMENT_ID, self::ANALYTICS_SRC),
                'tagManager' => self::googleTagOk($v, self::CONTAINER_ID, self::TAG_MANAGER_SRC),
                'structuredData' => self::structuredDataOk($v),
                'feed' => self::feedOk($v),
                default => is_string($v),
            };
            if (!$ok) {
                throw new RenderError('E_HEAD', "head.{$k}", Messages::said('source-errors.option.value'));
            }
        }
        // Both would queue Google's start twice in one dataLayer (and count each view twice when the
        // container has Google Analytics too): one or the other (tag-manager.md §4).
        if ($has('analytics') && $has('tagManager')) {
            throw new RenderError('E_HEAD', 'head.tagManager', Messages::said('source-errors.page.analytics-both'));
        }
        $meta = static fn (string $attr, string $name, string $content): string => '<meta ' . $attr . '="' . $name . '" content="' . self::escapeAttr($content) . '">';
        $description = $has('description') ? $head['description'] : '';
        // Next to the canonical address, or after the description when the page has no address.
        $alternates = array_map(
            static fn (array $a): string => '<link rel="alternate" hreflang="' . self::escapeAttr($a['lang']) . '" href="' . self::escapeAttr($a['href']) . '">',
            $has('alternates') ? $head['alternates'] : [],
        );
        // Then the blog's feed, where a feed reader given the page's address looks for it (blog.md §17).
        if ($has('feed')) {
            $alternates[] = '<link rel="alternate" type="application/rss+xml" title="' . self::escapeAttr($head['feed']['title']) . '" href="' . self::escapeAttr($head['feed']['href']) . '">';
        }
        // The site's icon comes last, with or without an address; then Search Console's token (the
        // site's top page only, which the server says).
        $last = [
            ...($has('icon') ? ['<link rel="icon" href="' . self::escapeAttr($head['icon']) . '">'] : []),
            ...($has('verification') ? [$meta('name', 'google-site-verification', $head['verification'])] : []),
        ];
        $lines = [];
        // A page not for search engines (a site being prepared, editions.md §5) says so first; one page kept
        // out of the search results (noindex-follow, wp-import.md §12.9) lets its links be followed.
        if ($has('robots')) {
            $lines[] = $meta('name', 'robots', $head['robots'] === 'noindex-follow' ? 'noindex, follow' : 'noindex, nofollow');
        }
        if ($description !== '') {
            $lines[] = $meta('name', 'description', $description);
        }
        if (!$has('url')) {
            return [...$lines, ...$alternates, ...$last];
        }
        $lines[] = '<link rel="canonical" href="' . self::escapeAttr($head['url']) . '">';
        array_push($lines, ...$alternates);
        $lines[] = $meta('property', 'og:type', $has('type') ? $head['type'] : 'website');
        $lines[] = $meta('property', 'og:title', $title);
        $lines[] = $meta('property', 'og:url', $head['url']);
        if ($has('siteName') && $head['siteName'] !== '') {
            $lines[] = $meta('property', 'og:site_name', $head['siteName']);
        }
        if ($description !== '') {
            $lines[] = $meta('property', 'og:description', $description);
        }
        if ($has('image')) {
            $lines[] = $meta('property', 'og:image', $head['image']);
        }
        $lines[] = $meta('name', 'twitter:card', $has('image') ? 'summary_large_image' : 'summary');
        // Structured data needs the address too, and is for search engines: none on a page not for them.
        if ($has('structuredData') && !$has('robots')) {
            array_push($lines, ...self::structuredLines($title, $lang, $head));
        }
        return [...$lines, ...$last];
    }

    /**
     * $forms keeps the rules of base.css's "@forms" block: a site has them while a published page
     * has a form (rendering.md §7.15). Null asks withFormStyles, else none: the stylesheet as before.
     * $layout keeps those of its "@layout" block the same way, while the site uses layouts or their
     * parts (§7.21); null asks withLayoutStyles.
     */
    public function stylesheet(?bool $forms = null, ?bool $layout = null): string
    {
        $forms ??= $this->formStyles !== null && ($this->formStyles)();
        $layout ??= $this->layoutStyles !== null && ($this->layoutStyles)();
        $t = $this->theme();
        $s = $this->schema;
        $lines = ['/* WebGenEngine stylesheet. Generated from the theme; edit the theme instead. */', ':root {'];
        foreach ($s['tokens']['space'] as $k) {
            $lines[] = "  --wge-space-{$k}: {$t['space'][$k]};";
        }
        foreach ($s['theme']['fontSize'] as $k) {
            $lines[] = "  --wge-font-size-{$k}: {$t['fontSize'][$k]};";
        }
        // The headings' sizes on a wide screen, only when the theme has them: base.css falls back to its own.
        foreach ($s['theme']['fontSizeOptional'] as $k) {
            if (isset($t['fontSize'][$k])) {
                $lines[] = "  --wge-font-size-{$k}: {$t['fontSize'][$k]};";
            }
        }
        foreach ($s['theme']['width'] as $k) {
            $lines[] = "  --wge-width-{$k}: {$t['width'][$k]};";
        }
        $lines[] = "  --wge-radius: {$t['radius']};";
        foreach ($s['theme']['color'] as $k) {
            $lines[] = "  --wge-color-{$k}: {$t['color'][$k]};";
        }
        // The optional tokens are written only when the theme has them: where base.css uses one,
        // it falls back to the default look (rendering.md §4.1).
        foreach ($s['theme']['colorOptional'] as $k) {
            if (isset($t['color'][$k])) {
                $lines[] = "  --wge-color-{$k}: {$t['color'][$k]};";
            }
        }
        // A dark page (its words lighter than its ground): the browser draws its own parts dark too (a
        // form's fields and lists, the scroll bar; rendering.md §4.1). A light page writes nothing.
        if (self::luminance($t['color']['background']) < self::luminance($t['color']['text'])) {
            $lines[] = '  color-scheme: dark;';
        }
        $lines[] = "  --wge-font-body: {$t['font']['body']};";
        // The headings' font (design.md), only when the theme has one: base.css falls back to the body's.
        if (isset($t['font']['heading'])) {
            $lines[] = "  --wge-font-heading: {$t['font']['heading']};";
        }
        if (isset($t['font']['lineHeight'])) {
            $lines[] = "  --wge-line-height: {$t['font']['lineHeight']};";
        }
        if (isset($t['font']['buttonWeight'])) {
            $lines[] = "  --wge-button-weight: {$t['font']['buttonWeight']};";
        }
        foreach ($s['theme']['logo'] as $k) {
            if (isset($t['logo'][$k])) {
                $lines[] = "  --wge-logo-{$k}: {$t['logo'][$k]};";
            }
        }
        $lines[] = '}';
        // A look the theme chooses by name (decor) is a block of base.css, kept only when chosen. The
        // rules for narrow screens (@narrow) are moved into the breakpoint's @media, and so are those of a
        // chosen look's block marked "@decor <name>=<value> @narrow" (rendering.md §7.22), before them.
        $narrow = [];
        $toNarrow = static function (string $rules) use (&$narrow): void {
            foreach (explode("\n", (string) preg_replace('/\n$/D', '', $rules)) as $line) {
                $narrow[] = $line === '' ? '' : '  ' . $line;
            }
        };
        $base = rtrim(str_replace("\r\n", "\n", $this->baseCss), "\n") . "\n";
        $base = (string) preg_replace_callback('#/\* @forms \*/\n(.*?)/\* @end \*/\n#s', static fn (array $m): string => $forms ? $m[1] : '', $base);
        $base = (string) preg_replace_callback('#/\* @layout \*/\n(.*?)/\* @end \*/\n#s', static fn (array $m): string => $layout ? $m[1] : '', $base);
        $base = (string) preg_replace_callback(
            '#/\* @decor ([a-z0-9]+)=([a-z0-9-]+)( @narrow)? \*/\n(.*?)/\* @end \*/\n#s',
            static function (array $m) use ($t, $toNarrow): string {
                if (($t['decor'][$m[1]] ?? null) !== $m[2]) {
                    return '';
                }
                if ($m[3] === '') {
                    return $m[4];
                }
                $toNarrow($m[4]);
                return '';
            },
            $base,
        );
        $lines[] = (string) preg_replace_callback(
            '#/\* @narrow \*/\n(.*?)/\* @end \*/\n#s',
            static function (array $m) use ($toNarrow): string {
                $toNarrow($m[1]);
                return '';
            },
            $base,
        );
        foreach ($s['tokens']['space'] as $k) {
            $lines[] = '.wge-gap-' . self::slug($k) . " { gap: var(--wge-space-{$k}); }";
        }
        foreach ($s['tokens']['space'] as $k) {
            $lines[] = '.wge-padding-' . self::slug($k) . " { padding-block: var(--wge-space-{$k}); }";
        }
        array_push($lines, '', "@media (max-width: {$t['breakpoint']}) {", '  .wge-grid { grid-template-columns: minmax(0, 1fr); }', ...[...$narrow, '}']);
        // The plugins' styles last (plugins.md §12): after WGE's own rules, those for narrow screens too.
        if ($this->pluginStyles !== null) {
            array_push($lines, ...self::pluginStyleLines(($this->pluginStyles)()));
        }
        $lines[] = '';
        return implode("\n", $lines);
    }
}
