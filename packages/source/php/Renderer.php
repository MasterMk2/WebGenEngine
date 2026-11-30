<?php
// Publishing: page tree -> HTML, theme -> CSS.
// Spec: docs/design/rendering.md. Behaviour must match js/render.mjs; both are
// checked against ../fixtures/render by their run-fixtures scripts.

declare(strict_types=1);

namespace WebGenEngine\Source;

require_once __DIR__ . '/SourceFormat.php';
require_once __DIR__ . '/HtmlSanitizer.php';

final class RenderError extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly string $key, string $message)
    {
        parent::__construct("{$errorCode} {$key}: {$message}");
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
    private const LANG = '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D';
    private const ABSOLUTE_URL = '#^https?://[^\s"<>]+$#D';
    /** A font's stylesheet (theme.font.stylesheet): https only, and no quote, space or angle bracket. */
    private const FONT_STYLESHEET = '{^https://[a-z0-9.-]+(:[0-9]+)?/[A-Za-z0-9._~:/?#@!$&()*+,;=%-]*$}D';
    private const HEAD_KEYS = ['description', 'url', 'image', 'type', 'siteName', 'alternates', 'icon'];
    /** The site's icon (site.md §10): an http(s) address, or a path relative to the page. */
    private const ICON = '#^(?:https?://[^\s"<>]+|(?:\.\./)*(?:[A-Za-z0-9._~-]+/)*[A-Za-z0-9._~-]+(?:\?[A-Za-z0-9._~=&%-]*)?)$#D';
    /** Where the plugins' scripts may come from (rendering.md §7.9): this origin, or the site's folder of them. */
    private const SCRIPT_SOURCE = '#^(?:\'self\'|https?://[A-Za-z0-9.-]+(?::[0-9]{1,5})?/(?:[A-Za-z0-9._~-]+/)*)$#D';
    private const SCRIPT_SRC = '#^(?:\.\./){0,4}_wge/plugins/[a-z][a-z0-9-]{0,31}/[a-z0-9][a-z0-9_-]{0,63}\.js\?v=[0-9a-f]{16}$#D';
    private const INTEGRITY = '#^sha384-[A-Za-z0-9+/]{64}$#D';
    private const MAX_SCRIPTS = 10;

    /** @var array<string, array> */
    private array $components = [];

    /** @var array<string, HtmlSanitizer> by raw component name */
    private array $sanitizers = [];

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

    public function __construct(private readonly array $schema, private readonly array $theme, private readonly string $baseCss)
    {
        self::validateTheme($schema, $theme);
        foreach ($schema['components'] as $c) {
            $this->components[$c['name']] = $c;
            if ($c['kind'] === 'raw') {
                $this->sanitizers[$c['name']] = new HtmlSanitizer($c['sanitize'], $schema['urlSchemes']);
            }
        }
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

    /** @param array<string, string> $optional keys that may be left out, each with its own pattern */
    private static function checkGroup(array $theme, string $group, array $keys, string $re, array $optional = []): void
    {
        $values = $theme[$group] ?? null;
        if (!self::isObject($values)) {
            throw new RenderError('E_THEME', $group, 'オブジェクトで指定してください');
        }
        foreach ($keys as $k) {
            if (!array_key_exists($k, $values)) {
                throw new RenderError('E_THEME', "{$group}.{$k}", '値がありません');
            }
            if (!is_string($values[$k]) || preg_match($re, $values[$k]) !== 1) {
                throw new RenderError('E_THEME', "{$group}.{$k}", '使えない値です');
            }
        }
        foreach ($optional as $k => $okRe) {
            if (!array_key_exists($k, $values)) {
                continue;
            }
            if (!is_string($values[$k]) || preg_match($okRe, $values[$k]) !== 1) {
                throw new RenderError('E_THEME', "{$group}.{$k}", '使えない値です');
            }
        }
        foreach (array_keys($values) as $k) {
            if (!in_array((string) $k, $keys, true) && !array_key_exists((string) $k, $optional)) {
                throw new RenderError('E_THEME', "{$group}.{$k}", '使えない項目です');
            }
        }
    }

    private static function checkScalar(array $theme, string $key, string $re): void
    {
        if (!is_string($theme[$key] ?? null) || preg_match($re, $theme[$key]) !== 1) {
            throw new RenderError('E_THEME', $key, '使えない値です');
        }
    }

    // Throws RenderError on the first problem, in a fixed order shared with JS.
    public static function validateTheme(array $schema, mixed $theme): void
    {
        if (!self::isObject($theme)) {
            throw new RenderError('E_THEME', '', 'テーマはオブジェクトで指定してください');
        }
        self::checkGroup($theme, 'space', $schema['tokens']['space'], self::LENGTH);
        self::checkGroup($theme, 'fontSize', $schema['theme']['fontSize'], self::LENGTH);
        self::checkGroup($theme, 'width', $schema['theme']['width'], self::LENGTH);
        self::checkScalar($theme, 'radius', self::LENGTH);
        self::checkScalar($theme, 'breakpoint', self::BREAKPOINT);
        self::checkGroup($theme, 'color', $schema['theme']['color'], self::COLOR, array_fill_keys($schema['theme']['colorOptional'], self::COLOR));
        self::checkGroup($theme, 'font', ['body'], self::FONT, ['stylesheet' => self::FONT_STYLESHEET, 'lineHeight' => self::LINE_HEIGHT, 'buttonWeight' => self::WEIGHT]);
        // Groups a theme may leave out: looks chosen by name, and the sizes of square logos.
        if (array_key_exists('decor', $theme)) {
            $choices = array_map(static fn (array $values): string => '/^(?:' . implode('|', array_map(static fn (string $v): string => preg_quote($v, '/'), $values)) . ')$/D', $schema['theme']['decor']);
            self::checkGroup($theme, 'decor', [], '', $choices);
        }
        if (array_key_exists('logo', $theme)) {
            self::checkGroup($theme, 'logo', [], '', array_fill_keys($schema['theme']['logo'], self::SIZE));
        }
        $known = ['space', 'fontSize', 'width', 'radius', 'breakpoint', 'color', 'font', 'decor', 'logo'];
        foreach (array_keys($theme) as $k) {
            if (!in_array((string) $k, $known, true)) {
                throw new RenderError('E_THEME', (string) $k, '使えない項目です');
            }
        }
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
        $s = '<' . $tag;
        $classes = $this->classesOf($comp, $node->props);
        if ($classes !== []) {
            $s .= ' class="' . implode(' ', $classes) . '"';
        }
        return [$tag, $s . self::attrsOf($r, $node->props) . '>'];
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

    // Returns null for nodes that are not published (comments).
    // Html content is sanitized unless $trustRaw says its author may publish raw HTML (§7).
    private function renderNode(Node $node, string $indent, bool $trustRaw): ?string
    {
        if ($node->type === 'comment') {
            return null;
        }
        $comp = $this->components[$node->type];
        if ($comp['kind'] === 'raw') {
            return $trustRaw ? $node->raw : $this->sanitizers[$node->type]->sanitize($node->raw);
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
            $kids = [];
            foreach ($node->children as $c) {
                $s = $this->renderNode($c, $inner, $trustRaw);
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
        return $open . $this->inline($node->children) . '</' . $tag . '>';
    }

    public function renderFragment(Document $doc, string $indent = '', bool $trustRaw = false): string
    {
        $out = '';
        foreach ($doc->children as $c) {
            $s = $this->renderNode($c, $indent, $trustRaw);
            if ($s !== null) {
                $out .= $indent . $s . "\n";
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $head the description and the page's address for search and
     *   sharing (rendering.md §5): description, url and image (absolute), type ("website" or
     *   "article"), siteName
     * @param Document|null $header,$footer the site's header and footer (site.md §5), around <main>
     */
    public function renderPage(Document $doc, string $title, string $lang = 'ja', string $stylesheetHref = 'style.css', bool $trustRaw = false, array $head = [], ?Document $header = null, ?Document $footer = null, array $scripts = []): string
    {
        if (preg_match(self::LANG, $lang) !== 1) {
            throw new RenderError('E_LANG', 'lang', '使えない言語コードです');
        }
        [$policy, $scriptTags] = self::scriptLines($scripts);
        $part = fn (string $tag, string $class, ?Document $d): array => $d === null ? [] : ['<' . $tag . ' class="' . $class . '">', $this->renderFragment($d, '  ', $trustRaw) . '</' . $tag . '>'];
        return implode("\n", [
            '<!doctype html>',
            '<html lang="' . $lang . '">',
            '<head>',
            '<meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            ...$policy,
            '<title>' . self::escapeText($title) . '</title>',
            ...$this->headLines($title, $head),
            // The theme's font, before the site's own stylesheet (rendering.md §4).
            ...(isset($this->theme['font']['stylesheet']) ? ['<link rel="stylesheet" href="' . self::escapeAttr($this->theme['font']['stylesheet']) . '">'] : []),
            '<link rel="stylesheet" href="' . self::escapeAttr($stylesheetHref) . '">',
            ...$scriptTags,
            '</head>',
            '<body>',
            ...$part('header', 'wge-site-header', $header),
            // A skip link (rendering.md §7.13) anywhere on the page has the main part to go to.
            self::hasSkipLink($doc) || ($header !== null && self::hasSkipLink($header)) || ($footer !== null && self::hasSkipLink($footer)) ? '<main class="wge-page" id="wge-main">' : '<main class="wge-page">',
            $this->renderFragment($doc, '  ', $trustRaw) . '</main>',
            ...$part('footer', 'wge-site-footer', $footer),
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
     * them are as before.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function scriptLines(array $scripts): array
    {
        if ($scripts === []) {
            return [[], []];
        }
        if (array_is_list($scripts)) {
            throw new RenderError('E_SCRIPTS', 'scripts', 'オブジェクトにしてください');
        }
        foreach (array_keys($scripts) as $k) {
            if ($k !== 'source' && $k !== 'files') {
                throw new RenderError('E_SCRIPTS', "scripts.{$k}", '知らない項目です');
            }
        }
        $source = $scripts['source'] ?? null;
        if (!is_string($source) || preg_match(self::SCRIPT_SOURCE, $source) !== 1) {
            throw new RenderError('E_SCRIPTS', 'scripts.source', '使えない読み込み元です');
        }
        $files = $scripts['files'] ?? null;
        if (!is_array($files) || !array_is_list($files) || $files === [] || count($files) > self::MAX_SCRIPTS) {
            throw new RenderError('E_SCRIPTS', 'scripts.files', '1〜' . self::MAX_SCRIPTS . ' 個のファイルの並びにしてください');
        }
        $tags = [];
        foreach ($files as $i => $f) {
            $src = is_array($f) ? ($f['src'] ?? null) : null;
            if (!is_string($src) || preg_match(self::SCRIPT_SRC, $src) !== 1) {
                throw new RenderError('E_SCRIPTS', "scripts.files[{$i}].src", 'プラグインのスクリプトの場所にしてください');
            }
            $integrity = $f['integrity'] ?? null;
            if (!is_string($integrity) || preg_match(self::INTEGRITY, $integrity) !== 1) {
                throw new RenderError('E_SCRIPTS', "scripts.files[{$i}].integrity", 'sha384 のハッシュにしてください');
            }
            if (count($f) !== 2) {
                throw new RenderError('E_SCRIPTS', "scripts.files[{$i}]", 'src と integrity だけにしてください');
            }
            $tags[] = '<script src="' . self::escapeAttr($src) . '" integrity="' . $integrity . '" defer></script>';
        }
        return [['<meta http-equiv="Content-Security-Policy" content="script-src ' . self::escapeAttr($source) . '; object-src \'none\'; base-uri \'none\'">'], $tags];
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

    /** @return list<string> */
    private function headLines(string $title, array $head): array
    {
        $has = static fn (string $k): bool => array_key_exists($k, $head) && $head[$k] !== null;
        foreach (array_merge(self::HEAD_KEYS, array_keys($head)) as $k) {
            if (!in_array($k, self::HEAD_KEYS, true)) {
                throw new RenderError('E_HEAD', "head.{$k}", '知らない項目です');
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
                default => is_string($v),
            };
            if (!$ok) {
                throw new RenderError('E_HEAD', "head.{$k}", '使えない値です');
            }
        }
        $meta = static fn (string $attr, string $name, string $content): string => '<meta ' . $attr . '="' . $name . '" content="' . self::escapeAttr($content) . '">';
        $description = $has('description') ? $head['description'] : '';
        // Next to the canonical address, or after the description when the page has no address.
        $alternates = array_map(
            static fn (array $a): string => '<link rel="alternate" hreflang="' . self::escapeAttr($a['lang']) . '" href="' . self::escapeAttr($a['href']) . '">',
            $has('alternates') ? $head['alternates'] : [],
        );
        // The site's icon comes last, with or without an address.
        $icon = $has('icon') ? ['<link rel="icon" href="' . self::escapeAttr($head['icon']) . '">'] : [];
        $lines = [];
        if ($description !== '') {
            $lines[] = $meta('name', 'description', $description);
        }
        if (!$has('url')) {
            return [...$lines, ...$alternates, ...$icon];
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
        return [...$lines, ...$icon];
    }

    public function stylesheet(): string
    {
        $t = $this->theme;
        $s = $this->schema;
        $lines = ['/* WebGenEngine stylesheet. Generated from the theme; edit the theme instead. */', ':root {'];
        foreach ($s['tokens']['space'] as $k) {
            $lines[] = "  --wge-space-{$k}: {$t['space'][$k]};";
        }
        foreach ($s['theme']['fontSize'] as $k) {
            $lines[] = "  --wge-font-size-{$k}: {$t['fontSize'][$k]};";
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
        $lines[] = "  --wge-font-body: {$t['font']['body']};";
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
        // rules for narrow screens (@narrow) are moved into the breakpoint's @media.
        $base = rtrim(str_replace("\r\n", "\n", $this->baseCss), "\n") . "\n";
        $base = (string) preg_replace_callback(
            '#/\* @decor ([a-z0-9]+)=([a-z0-9-]+) \*/\n(.*?)/\* @end \*/\n#s',
            fn (array $m): string => ($t['decor'][$m[1]] ?? null) === $m[2] ? $m[3] : '',
            $base,
        );
        $narrow = [];
        $lines[] = (string) preg_replace_callback(
            '#/\* @narrow \*/\n(.*?)/\* @end \*/\n#s',
            static function (array $m) use (&$narrow): string {
                foreach (explode("\n", (string) preg_replace('/\n$/D', '', $m[1])) as $line) {
                    $narrow[] = $line === '' ? '' : '  ' . $line;
                }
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
        array_push($lines, '', "@media (max-width: {$t['breakpoint']}) {", '  .wge-grid { grid-template-columns: minmax(0, 1fr); }', ...[...$narrow, '}', '']);
        return implode("\n", $lines);
    }
}
