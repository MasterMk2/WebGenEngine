<?php
// Runs ../fixtures/*.json against the PHP implementation. Usage: php run-fixtures.php

declare(strict_types=1);

require __DIR__ . '/SourceFormat.php';
require __DIR__ . '/Renderer.php';
require __DIR__ . '/Fonts.php';
require_once __DIR__ . '/Displays.php';

use WebGenEngine\Source\DisplayError;
use WebGenEngine\Source\Displays;
use WebGenEngine\Source\Document;
use WebGenEngine\Source\EditError;
use WebGenEngine\Source\Fonts;
use WebGenEngine\Source\Messages;
use WebGenEngine\Source\PartError;
use WebGenEngine\Source\Parts;
use WebGenEngine\Source\RenderError;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceError;
use WebGenEngine\Source\SourceFormat;
use WebGenEngine\Source\TemplateError;
use WebGenEngine\Source\Templates;

$root = dirname(__DIR__);
$fmt = SourceFormat::fromSchemaFile($root . '/schema.json');

// Key-sorted JSON, so both runners compare trees the same way.
function canon(mixed $v): string
{
    if ($v instanceof stdClass) {
        $v = get_object_vars($v);
        if ($v === []) {
            return '{}';
        }
    }
    if (is_array($v)) {
        if (array_is_list($v)) {
            return '[' . implode(',', array_map('canon', $v)) . ']';
        }
        ksort($v, SORT_STRING);
        $parts = [];
        foreach ($v as $k => $x) {
            $parts[] = json_encode((string) $k, JSON_UNESCAPED_UNICODE) . ':' . canon($x);
        }
        return '{' . implode(',', $parts) . '}';
    }
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// Fixture ops are decoded as objects (to keep {} distinct from []); edits take arrays.
function toArrays(mixed $v): mixed
{
    if ($v instanceof stdClass) {
        $v = get_object_vars($v);
    }
    return is_array($v) ? array_map('toArrays', $v) : $v;
}

function applyOp(SourceFormat $fmt, $doc, array $op): void
{
    match ($op['op']) {
        'setProp' => $fmt->setProp($doc, $op['path'], $op['name'], $op['value']),
        'insert' => $fmt->insert($doc, $op['parent'], $op['index'], $op['node']),
        'remove' => $fmt->remove($doc, $op['path']),
        'move' => $fmt->move($doc, $op['from'], $op['parent'], $op['index']),
        'setInline' => $fmt->setInline($doc, $op['path'], $op['children']),
        'setRaw' => $fmt->setRaw($doc, $op['path'], $op['raw']),
    };
}

// A source is a string, or a list of strings and {"repeat": s, "times": n} (for the limits'
// cases, source-format.md §12).
function sourceOf(stdClass $c): string
{
    if (is_string($c->source)) {
        return $c->source;
    }
    return implode('', array_map(static fn ($p): string => is_string($p) ? $p : str_repeat($p->repeat, $p->times), $c->source));
}

// Elements and comments in a tree's JSON, counted again (the kept count must be this).
function recount(array $list): int
{
    $n = 0;
    foreach ($list as $c) {
        if ($c['type'] !== 'text') {
            $n += 1 + recount($c['children'] ?? []);
        }
    }
    return $n;
}

function runCase(SourceFormat $fmt, stdClass $c): array
{
    $errors = [];
    $check = static function (bool $ok, string $what, mixed $actual, mixed $expected) use (&$errors): void {
        if (!$ok) {
            $errors[] = $what . "\n      actual:   " . canon($actual) . "\n      expected: " . canon($expected);
        }
    };
    $source = sourceOf($c);

    try {
        $doc = $fmt->parse($source);
    } catch (SourceError $e) {
        if (isset($c->error)) {
            $got = (object) ['code' => $e->errorCode, 'line' => $e->sourceLine, 'column' => $e->sourceColumn];
            $check(canon($got) === canon($c->error), 'error', $got, $c->error);
        } else {
            $errors[] = 'unexpected error: ' . $e->getMessage();
        }
        return $errors;
    }
    if (isset($c->error)) {
        return ['expected error ' . canon($c->error) . ' but parsed'];
    }

    if (isset($c->tree)) {
        $check(canon($fmt->toJSON($doc)) === canon($c->tree), 'tree', $fmt->toJSON($doc), $c->tree);
    }
    $check($fmt->serialize($doc) === $source, 'untouched serialize must return the source', $fmt->serialize($doc), $source);
    $canonical = $fmt->serializeCanonical($doc);
    if (isset($c->canonical)) {
        $check($canonical === $c->canonical, 'canonical', $canonical, $c->canonical);
    }
    $again = $fmt->parse($canonical);
    $check($fmt->serializeCanonical($again) === $canonical, 'canonical must be stable', $fmt->serializeCanonical($again), $canonical);
    $check(canon($fmt->toJSON($again)) === canon($fmt->toJSON($doc)), 'canonical must keep the tree', $fmt->toJSON($again), $fmt->toJSON($doc));

    if (isset($c->edits)) {
        foreach ($c->edits as $opObj) {
            $op = toArrays($opObj);
            try {
                applyOp($fmt, $doc, $op);
                if (isset($op['expectError'])) {
                    $errors[] = "op {$op['op']} should fail with {$op['expectError']}";
                }
            } catch (EditError $e) {
                if (($op['expectError'] ?? null) !== $e->errorCode) {
                    $errors[] = "op {$op['op']} failed: " . $e->getMessage();
                }
            }
        }
        $kept = recount($fmt->toJSON($doc)['children']);
        $check($doc->nodeCount === $kept, 'the kept count of elements and comments', $doc->nodeCount, $kept);
        $out = $fmt->serialize($doc);
        if (isset($c->output)) {
            $check($out === $c->output, 'output after edits', $out, $c->output);
        }
        // The preserved output must read back as the edited tree.
        $reread = $fmt->parse($out);
        $check(canon($fmt->toJSON($reread)) === canon($fmt->toJSON($doc)), 'output must reparse to the edited tree', $fmt->toJSON($reread), $fmt->toJSON($doc));
        if (isset($c->canonicalAfter)) {
            $check($fmt->serializeCanonical($doc) === $c->canonicalAfter, 'canonical after edits', $fmt->serializeCanonical($doc), $c->canonicalAfter);
        }
    }
    return $errors;
}

// -------------------------------------------------------------- render

$schema = json_decode((string) file_get_contents($root . '/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$defaultTheme = json_decode((string) file_get_contents($root . '/theme.default.json'), true, 512, JSON_THROW_ON_ERROR);
$baseCss = (string) file_get_contents($root . '/render/base.css');

// Deep merge where null deletes a key.
function patch(array $base, array $p): array
{
    foreach ($p as $k => $v) {
        if ($v === null) {
            unset($base[$k]);
        } elseif (is_array($v) && !array_is_list($v) && is_array($base[$k] ?? null)) {
            $base[$k] = patch($base[$k], $v);
        } else {
            $base[$k] = $v;
        }
    }
    return $base;
}

// Every class name the schema can put on an element. A form's are in base.css's "@forms" block,
// which only a stylesheet with forms has (rendering.md §7.15); the layouts' and their parts' (a
// component or an attribute marked "css": "layout") in its "@layout" block the same way (§7.21).
function producibleClasses(array $schema, bool $withForms = false, bool $withLayout = false): array
{
    $list = [];
    foreach ($schema['components'] as $comp) {
        if (!isset($comp['render']) || (($comp['render']['css'] ?? null) === 'forms' && !$withForms) || (($comp['render']['css'] ?? null) === 'layout' && !$withLayout)) {
            continue;
        }
        if (isset($comp['render']['class'])) {
            $list[] = $comp['render']['class'];
        }
        if (isset($comp['render']['link'])) {
            $list[] = $comp['render']['link']['class'];
        }
        // A quotation's figure and caption, a disclosure's summary (rendering.md §7.17).
        if (isset($comp['render']['caption'])) {
            array_push($list, $comp['render']['caption']['class'], $comp['render']['caption']['captionClass']);
        }
        // A stacked table's cells' column headings (rendering.md §7.22).
        if (isset($comp['render']['cellLabels'])) {
            $list[] = $comp['render']['cellLabels']['class'];
        }
        if (isset($comp['render']['summary'])) {
            $list[] = $comp['render']['summary']['class'];
        }
        foreach ($comp['render']['classes'] ?? [] as $entry) {
            $parts = explode(':', $entry);
            $prefix = $parts[1] ?? $parts[0];
            $attr = array_values(array_filter($comp['attributes'], static fn ($a) => $a['name'] === $parts[0]))[0];
            if (($attr['css'] ?? null) === 'layout' && !$withLayout) {
                continue;
            }
            $values = match ($attr['type']) {
                'space' => $schema['tokens']['space'],
                'enum' => $attr['values'],
                default => array_map('strval', range($attr['min'], $attr['max'])),
            };
            foreach ($values as $v) {
                $list[] = 'wge-' . $prefix . '-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($v));
            }
        }
    }
    return $list;
}

function runRenderCase(SourceFormat $fmt, array $schema, array $defaultTheme, string $baseCss, string $root, array $c): array
{
    $errors = [];
    $check = static function (bool $ok, string $what, mixed $actual, mixed $expected) use (&$errors): void {
        if (!$ok) {
            $errors[] = $what . "\n      actual:   " . canon($actual) . "\n      expected: " . canon($expected);
        }
    };
    try {
        $theme = isset($c['themePatch']) ? patch($defaultTheme, $c['themePatch']) : $defaultTheme;
        // "themeRead" is a theme as a file gives it (a later version's, updates.md §11): read as the
        // entries read one (knownTheme), the keys left out said in "unknown".
        if (isset($c['themeRead'])) {
            [$theme, $unknown] = Renderer::knownTheme($schema, patch($defaultTheme, $c['themeRead']));
            $check($unknown === $c['unknown'], 'unknown', $unknown, $c['unknown']);
        }
        $renderer = new Renderer($schema, $theme, $baseCss);
        // "forms" asks for the stylesheet of a site with a form (rendering.md §7.15), "layout" for that
        // of a site with layouts (§7.21).
        $forms = ($c['forms'] ?? false) === true;
        $layout = ($c['layout'] ?? false) === true;
        // "pluginStyles" are the plugins' styles at the stylesheet's end (plugins.md §12).
        if (array_key_exists('pluginStyles', $c)) {
            $renderer = $renderer->withPluginStyles(static fn (): mixed => $c['pluginStyles']);
        }
        if (isset($c['stylesheet'])) {
            // "stylesheetEnd" is what follows the named stylesheet (the plugins' styles), not kept in a file of its own.
            $expected = (string) file_get_contents($root . '/fixtures/render/' . $c['stylesheet']) . ($c['stylesheetEnd'] ?? '');
            $check($renderer->stylesheet($forms, $layout) === $expected, 'stylesheet', $renderer->stylesheet($forms, $layout), $c['stylesheet']);
        }
        if (isset($c['classCoverage'])) {
            $css = $renderer->stylesheet($forms, $layout);
            foreach (producibleClasses($schema, $forms, $layout) as $cls) {
                if (preg_match('/\.' . preg_quote($cls, '/') . '(?![a-z0-9-])/', $css) !== 1) {
                    $errors[] = "no CSS rule for .{$cls}";
                }
            }
        }
        if (array_key_exists('source', $c)) {
            $doc = $fmt->parse($c['source']);
            // "unchecked" puts values on the tree as they are, past the checks of the source (as a rewrite of
            // the server's might leave them, site.md §3.1): each a path of child indexes, a prop and its value.
            foreach ($c['unchecked'] ?? [] as $u) {
                $n = $doc;
                foreach ($u['path'] as $i) {
                    $n = $n->children[$i];
                }
                $n->props[$u['name']] = $u['value'];
            }
            // `trustRaw` marks a case rendered for an author who may publish raw HTML: true (every Html), or
            // the contents an admin trusted for the page (rendering.md §7.23).
            $trustRaw = is_array($c['trustRaw'] ?? null) ? $c['trustRaw'] : ($c['trustRaw'] ?? false) === true;
            // "formAction" is where the server says a form sends: the address before the form's name.
            if (is_string($c['formAction'] ?? null)) {
                $prefix = $c['formAction'];
                $renderer = $renderer->withFormAction(static fn (array $props): string => $prefix . $props['name']);
            }
            // Where links to the blog and its feed go from the page (BlogLink, rendering.md §7.21).
            if (array_key_exists('blogHref', $c) || array_key_exists('feedHref', $c)) {
                $renderer = $renderer->withBlogLinks($c['blogHref'] ?? null, $c['feedHref'] ?? null);
            }
            if (isset($c['html'])) {
                $html = $renderer->renderFragment($doc, '', $trustRaw, $c['lang'] ?? 'ja');
                $check($html === $c['html'], 'html', $html, $c['html']);
            }
            if (isset($c['page'])) {
                $p = $c['page'];
                // The site's header and footer are given as sources (site.md §5).
                $header = isset($p['header']) ? $fmt->parse($p['header']) : null;
                $footer = isset($p['footer']) ? $fmt->parse($p['footer']) : null;
                $page = $renderer->renderPage($doc, $p['title'], $p['lang'] ?? 'ja', $p['stylesheetHref'] ?? 'style.css', $trustRaw, $p['head'] ?? [], $header, $footer, $p['scripts'] ?? [], $p['headerLang'] ?? null, $p['footerLang'] ?? null);
                if (isset($c['pageHtml'])) {
                    $check($page === $c['pageHtml'], 'page', $page, $c['pageHtml']);
                }
            }
        }
        if (isset($c['renderError'])) {
            $errors[] = 'expected ' . canon($c['renderError']) . ' but rendered';
        }
    } catch (RenderError $e) {
        $got = ['code' => $e->errorCode, 'key' => $e->key];
        if (isset($c['renderError'])) {
            $check(canon($got) === canon($c['renderError']), 'render error', $got, $c['renderError']);
        } else {
            $errors[] = 'unexpected error: ' . $e->getMessage();
        }
    }
    return $errors;
}

$passed = 0;
$failed = 0;
foreach (json_decode((string) file_get_contents($root . '/fixtures/render/cases.json'), true, 512, JSON_THROW_ON_ERROR) as $c) {
    $errors = runRenderCase($fmt, $schema, $defaultTheme, $baseCss, $root, $c);
    if ($errors === []) {
        $passed++;
    } else {
        $failed++;
        echo 'FAIL render/cases.json :: ' . $c['name'] . "\n";
        foreach ($errors as $e) {
            echo "    {$e}\n";
        }
    }
}

// ---------------------------------------------------------------- a site's design (design.md)

$fontList = json_decode((string) file_get_contents($root . '/fonts.json'), true, 512, JSON_THROW_ON_ERROR);
$fonts = new Fonts($fontList);

function runDesignCase(SourceFormat $fmt, Fonts $fonts, array $schema, array $defaultTheme, string $baseCss, array $c): array
{
    $errors = [];
    $check = static function (bool $ok, string $what, mixed $actual, mixed $expected) use (&$errors): void {
        if (!$ok) {
            $errors[] = $what . "\n      actual:   " . canon($actual) . "\n      expected: " . canon($expected);
        }
    };
    if (isset($c['sourceError'])) {
        try {
            $fmt->parse($c['source']);
            $errors[] = 'expected ' . canon($c['sourceError']) . ' but parsed';
        } catch (SourceError $e) {
            $got = ['code' => $e->errorCode, 'line' => $e->sourceLine, 'column' => $e->sourceColumn];
            $check(canon($got) === canon($c['sourceError']), 'source error', $got, $c['sourceError']);
        }
        return $errors;
    }
    if (array_key_exists('check', $c)) {
        $problem = $fonts->check($c['design']);
        $got = $problem === null ? null : ['key' => $problem['key']];
        $check(canon($got) === canon($c['check']), 'check', $got, $c['check']);
    }
    if (isset($c['google'])) {
        $check($fonts->google($c['google']) === $c['url'], 'google', $fonts->google($c['google']), $c['url']);
    }
    try {
        $base = isset($c['themePatch']) ? patch($defaultTheme, $c['themePatch']) : $defaultTheme;
        $theme = array_key_exists('design', $c) ? $fonts->apply($base, $c['design']) : $base;
        if (isset($c['font'])) {
            $check(canon($theme['font']) === canon($c['font']), 'font', $theme['font'], $c['font']);
        }
        if (isset($c['rootFonts']) || array_key_exists('source', $c) || isset($c['renderError'])) {
            $renderer = new Renderer($schema, $theme, $baseCss);
            if (isset($c['rootFonts'])) {
                $got = array_values(array_filter(explode("\n", $renderer->stylesheet()), static fn (string $l): bool => preg_match('/^ {2}--wge-font-(?!size-)/', $l) === 1));
                $check(canon($got) === canon($c['rootFonts']), 'root fonts', $got, $c['rootFonts']);
            }
            if (array_key_exists('source', $c)) {
                $doc = $fmt->parse($c['source']);
                if (isset($c['html'])) {
                    $check($renderer->renderFragment($doc) === $c['html'], 'html', $renderer->renderFragment($doc), $c['html']);
                }
                if (isset($c['page'])) {
                    $page = $renderer->renderPage($doc, $c['page']['title']);
                    $check($page === $c['pageHtml'], 'page', $page, $c['pageHtml']);
                }
            }
        }
        if (isset($c['renderError'])) {
            $errors[] = 'expected ' . canon($c['renderError']) . ' but rendered';
        }
    } catch (RenderError $e) {
        $got = ['code' => $e->errorCode, 'key' => $e->key];
        if (isset($c['renderError'])) {
            $check(canon($got) === canon($c['renderError']), 'render error', $got, $c['renderError']);
        } else {
            $errors[] = 'unexpected error: ' . $e->getMessage();
        }
    }
    return $errors;
}

// The list itself: ids once, known kinds and groups, Google's families and weights as the css2 API
// takes them, every candidate a theme accepts in both slots, and the slots the parts' "font" names.
function listProblems(Fonts $fonts, array $fontList, array $schema, array $defaultTheme, string $baseCss): array
{
    $errors = [];
    $ids = [];
    foreach ($fontList['fonts'] as $f) {
        if (isset($ids[$f['id']]) || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $f['id']) !== 1) {
            $errors[] = "id {$f['id']}";
        }
        $ids[$f['id']] = true;
        if (!in_array($f['kind'], ['system', 'google'], true) || !array_key_exists($f['group'], $fontList['groups']) || !is_string($f['label'])) {
            $errors[] = "kind, group or label of {$f['id']}";
        }
        if ($f['kind'] === 'google' && (preg_match('/^[A-Za-z0-9]+( [A-Za-z0-9]+)*$/D', $f['family']) !== 1 || array_filter($f['weights'], static fn (mixed $w): bool => !is_int($w) || $w < 100 || $w > 900 || $w % 100 !== 0) !== [])) {
            $errors[] = "family or weights of {$f['id']}";
        }
        try {
            new Renderer($schema, $fonts->apply($defaultTheme, ['fonts' => ['body' => $f['id'], 'heading' => $f['id']]]), $baseCss);
        } catch (RenderError $e) {
            $errors[] = "{$f['id']}: " . $e->getMessage();
        }
    }
    foreach (['Heading', 'Text'] as $name) {
        $comp = array_values(array_filter($schema['components'], static fn (array $comp): bool => $comp['name'] === $name))[0];
        $attr = array_values(array_filter($comp['attributes'], static fn (array $a): bool => $a['name'] === 'font'))[0] ?? null;
        if (canon($attr['values'] ?? null) !== canon($fontList['slots'])) {
            $errors[] = "{$name}'s font is not the slots";
        }
    }
    return $errors;
}

$designResults = [];
foreach (json_decode((string) file_get_contents($root . '/fixtures/render/design.json'), true, 512, JSON_THROW_ON_ERROR) as $c) {
    $designResults['render/design.json :: ' . $c['name']] = runDesignCase($fmt, $fonts, $schema, $defaultTheme, $baseCss, $c);
}
$designResults['fonts.json :: the list of candidates'] = listProblems($fonts, $fontList, $schema, $defaultTheme, $baseCss);
foreach ($designResults as $name => $errors) {
    if ($errors === []) {
        $passed++;
    } else {
        $failed++;
        echo "FAIL {$name}\n";
        foreach ($errors as $e) {
            echo "    {$e}\n";
        }
    }
}

// (displays.json holds definitions and things, not pages: it is read below, on its own.)
$files = array_values(array_filter(glob($root . '/fixtures/*.json') ?: [], static fn (string $f): bool => basename($f) !== 'displays.json'));
sort($files);
foreach ($files as $file) {
    foreach (json_decode((string) file_get_contents($file), false, 512, JSON_THROW_ON_ERROR) as $c) {
        try {
            $errors = runCase($fmt, $c);
        } catch (Throwable $e) {
            $errors = ['crashed: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getLine()];
        }
        if ($errors === []) {
            $passed++;
        } else {
            $failed++;
            echo 'FAIL ' . basename($file) . ' :: ' . $c->name . "\n";
            foreach ($errors as $e) {
                echo "    {$e}\n";
            }
        }
    }
}
// -------------------------------------------------------------- parts (source-format.md §13)

// A definition is written as a source is: a string, or a list of strings and repeats.
function textOf(mixed $s): string
{
    return is_string($s) ? $s : implode('', array_map(static fn ($p): string => is_string($p) ? $p : str_repeat($p['repeat'], $p['times']), $s));
}

function placeOfProblem(?array $p): ?array
{
    return $p === null ? null : ['code' => $p['code'], 'line' => $p['line'], 'column' => $p['column']];
}

// A page with its parts' definitions: the definitions' rules, the page's slots, the expansion (or why
// it is refused), the Fills noted, the HTML; and, on every case, that writing the page with its parts
// is writing the page expanded, and that the page and the definitions are not changed.
function runPartsCase(SourceFormat $fmt, Parts $partsApi, Renderer $renderer, array $c): array
{
    $errors = [];
    $check = static function (bool $ok, string $what, mixed $actual, mixed $expected) use (&$errors): void {
        if (!$ok) {
            $errors[] = $what . "\n      actual:   " . canon($actual) . "\n      expected: " . canon($expected);
        }
    };
    $source = textOf($c['source']);
    $page = $fmt->parse($source);
    $texts = array_map('textOf', $c['parts'] ?? []);
    $parts = array_map(static fn (string $t): Document => $fmt->parse($t), $texts);
    foreach ($parts as $name => $def) {
        $got = placeOfProblem($partsApi->definitionProblem($def));
        $want = $c['definitionErrors'][$name] ?? null;
        $check(canon($got) === canon($want), "definition {$name}", $got, $want);
    }
    $pageGot = placeOfProblem($partsApi->pageProblem($page));
    $check(canon($pageGot) === canon($c['pageError'] ?? null), 'page', $pageGot, $c['pageError'] ?? null);
    if (isset($c['names'])) {
        $check(canon($partsApi->partNames($page)) === canon($c['names']), 'names', $partsApi->partNames($page), $c['names']);
    }
    $trustRaw = ($c['trustRaw'] ?? false) === true;
    $lenient = ($c['lenient'] ?? false) === true;
    $withParts = $renderer->withParts($parts, $lenient);
    $trees = array_map(static fn (Document $d): string => canon($fmt->toJSON($d)), [$page, ...array_values($parts)]);
    $notices = [];
    try {
        $out = $partsApi->expandParts($page, $parts, $lenient, $notices);
    } catch (PartError $e) {
        $got = ['code' => $e->errorCode, 'line' => $e->sourceLine, 'column' => $e->sourceColumn];
        if (isset($c['partError'])) {
            $check(canon($got) === canon($c['partError']), 'part error', $got, $c['partError']);
        } else {
            $errors[] = 'unexpected error: ' . $e->getMessage();
        }
        // The renderer refuses it the same way.
        try {
            $withParts->renderFragment($page, '', $trustRaw);
            $errors[] = 'the renderer wrote a page it cannot expand';
        } catch (PartError $e2) {
            if ($e2->errorCode !== $e->errorCode) {
                throw $e2;
            }
        }
        return $errors;
    }
    if (isset($c['partError'])) {
        return ['expected ' . canon($c['partError']) . ' but expanded'];
    }
    $expanded = $fmt->serializeCanonical($out);
    if (isset($c['expanded'])) {
        $check($expanded === $c['expanded'], 'expanded', $expanded, $c['expanded']);
    }
    if (isset($c['nodes'])) {
        $check($out->nodeCount === $c['nodes'], 'nodes', $out->nodeCount, $c['nodes']);
    }
    $noted = array_map(static fn (array $n): array => ['code' => $n['code'], 'slot' => $n['slot'], 'line' => $n['line'], 'column' => $n['column']], $notices);
    $check(canon($noted) === canon($c['notices'] ?? []), 'notices', $noted, $c['notices'] ?? []);
    // The expansion is a page as the format has it: the count it keeps, its canonical form read again.
    $kept = recount($fmt->toJSON($out)['children']);
    $check($out->nodeCount === $kept, 'the kept count of the expansion', $out->nodeCount, $kept);
    $check($fmt->serialize($out) === $expanded, 'the expansion is written in the canonical form', $fmt->serialize($out), $expanded);
    if (strlen($expanded) <= 300000) {
        $check(canon($fmt->toJSON($fmt->parse($expanded))) === canon($fmt->toJSON($out)), 'the expansion reads back as itself', null, null);
    }
    $html = $withParts->renderFragment($page, '', $trustRaw);
    if (isset($c['html'])) {
        $check($html === $c['html'], 'html', $html, $c['html']);
    }
    if (!$trustRaw) {
        $check($renderer->renderFragment($out) === $html, 'writing with the parts is writing the expansion', $renderer->renderFragment($out), $html);
    }
    if (isset($c['htmlWithoutParts'])) {
        $check($renderer->renderFragment($page) === $c['htmlWithoutParts'], 'html without the parts', $renderer->renderFragment($page), $c['htmlWithoutParts']);
    }
    if (isset($c['page'])) {
        $p = $c['page'];
        $header = isset($p['header']) ? $fmt->parse($p['header']) : null;
        $footer = isset($p['footer']) ? $fmt->parse($p['footer']) : null;
        $written = $withParts->renderPage($page, $p['title'], $p['lang'] ?? 'ja', $p['stylesheetHref'] ?? 'style.css', $trustRaw, $p['head'] ?? [], $header, $footer);
        if (isset($c['pageHtml'])) {
            $check($written === $c['pageHtml'], 'page', $written, $c['pageHtml']);
        }
    }
    // Nothing was changed in what was given.
    $check($fmt->serialize($page) === $source, 'the page is written as it was read', $fmt->serialize($page), $source);
    foreach ($parts as $name => $def) {
        $check($fmt->serialize($def) === $texts[$name], "definition {$name} is written as it was read", null, null);
    }
    $after = array_map(static fn (Document $d): string => canon($fmt->toJSON($d)), [$page, ...array_values($parts)]);
    $check($after === $trees, 'the page and the definitions are as they were', null, null);
    return $errors;
}

$partsApi = new Parts($fmt);
$partsRenderer = new Renderer($schema, $defaultTheme, $baseCss);
foreach (json_decode((string) file_get_contents($root . '/fixtures/parts.json'), true, 512, JSON_THROW_ON_ERROR) as $c) {
    try {
        $errors = runPartsCase($fmt, $partsApi, $partsRenderer, $c);
    } catch (Throwable $e) {
        $errors = ['crashed: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getLine()];
    }
    if ($errors === []) {
        $passed++;
    } else {
        $failed++;
        echo 'FAIL parts.json (expanding) :: ' . $c['name'] . "\n";
        foreach ($errors as $e) {
            echo "    {$e}\n";
        }
    }
}

// -------------------------------------------------------------- layouts (rendering.md §7.21)

/**
 * A layout (its "source"): where its parts break the rules for a kind of layout ("kind", null for a
 * source that is no layout); and with a "page" (a source, or null for a list's layout), the page in it
 * (or why it is refused), its HTML with the site's parts and the links to the blog, the whole page. On
 * every case: writing the page in its layout is writing the expansion, and nothing given changes.
 */
function runTemplatesCase(SourceFormat $fmt, Templates $templatesApi, Renderer $renderer, array $c): array
{
    $errors = [];
    $check = static function (bool $ok, string $what, mixed $actual, mixed $expected) use (&$errors): void {
        if (!$ok) {
            $errors[] = $what . "\n      actual:   " . canon($actual) . "\n      expected: " . canon($expected);
        }
    };
    $source = textOf($c['source']);
    $layout = $fmt->parse($source);
    if (array_key_exists('kind', $c)) {
        $got = placeOfProblem($templatesApi->templateProblem($layout, $c['kind']));
        $check(canon($got) === canon($c['problem'] ?? null), 'problem', $got, $c['problem'] ?? null);
    }
    if (!array_key_exists('page', $c)) {
        return $errors;
    }
    $pageText = $c['page'] === null ? '' : textOf($c['page']);
    $page = $fmt->parse($pageText);
    $texts = array_map('textOf', $c['parts'] ?? []);
    $parts = isset($c['parts']) ? array_map(static fn (string $t): Document => $fmt->parse($t), $texts) : null;
    $with = $renderer->withParts($parts)->withBlogLinks($c['blogHref'] ?? null, $c['feedHref'] ?? null);
    $inLayout = $with->withTemplate($layout);
    $trees = array_map(static fn (Document $d): string => canon($fmt->toJSON($d)), [$layout, $page, ...array_values($parts ?? [])]);
    try {
        $out = $templatesApi->expandTemplate($layout, $c['page'] === null ? null : $page);
    } catch (TemplateError $e) {
        $got = ['code' => $e->errorCode, 'line' => $e->sourceLine, 'column' => $e->sourceColumn];
        if (isset($c['templateError'])) {
            $check(canon($got) === canon($c['templateError']), 'template error', $got, $c['templateError']);
        } else {
            $errors[] = 'unexpected error: ' . $e->getMessage();
        }
        // The renderer refuses it the same way.
        try {
            $inLayout->renderFragment($page);
            $errors[] = 'the renderer wrote a page it cannot put in its layout';
        } catch (TemplateError $e2) {
            if ($e2->errorCode !== $e->errorCode) {
                throw $e2;
            }
        }
        return $errors;
    }
    if (isset($c['templateError'])) {
        return ['expected ' . canon($c['templateError']) . ' but expanded'];
    }
    $expanded = $fmt->serializeCanonical($out);
    if (isset($c['expanded'])) {
        $check($expanded === $c['expanded'], 'expanded', $expanded, $c['expanded']);
    }
    if (isset($c['nodes'])) {
        $check($out->nodeCount === $c['nodes'], 'nodes', $out->nodeCount, $c['nodes']);
    }
    // The expansion is a page as the format has it: the count it keeps, its canonical form read again.
    $kept = recount($fmt->toJSON($out)['children']);
    $check($out->nodeCount === $kept, 'the kept count of the expansion', $out->nodeCount, $kept);
    $check($fmt->serialize($out) === $expanded, 'the expansion is written in the canonical form', $fmt->serialize($out), $expanded);
    if (strlen($expanded) <= 300000) {
        $check(canon($fmt->toJSON($fmt->parse($expanded))) === canon($fmt->toJSON($out)), 'the expansion reads back as itself', null, null);
    }
    $html = $inLayout->renderFragment($page);
    if (isset($c['html'])) {
        $check($html === $c['html'], 'html', $html, $c['html']);
    }
    $check($with->renderFragment($out) === $html, 'writing the page in its layout is writing the expansion', $with->renderFragment($out), $html);
    if (isset($c['pageHtml'])) {
        $p = $c['pageOptions'] ?? [];
        $header = isset($p['header']) ? $fmt->parse($p['header']) : null;
        $footer = isset($p['footer']) ? $fmt->parse($p['footer']) : null;
        $written = $inLayout->renderPage($page, $p['title'], $p['lang'] ?? 'ja', $p['stylesheetHref'] ?? 'style.css', false, $p['head'] ?? [], $header, $footer);
        $check($written === $c['pageHtml'], 'page', $written, $c['pageHtml']);
    }
    // Nothing was changed in what was given.
    $check($fmt->serialize($layout) === $source, 'the layout is written as it was read', $fmt->serialize($layout), $source);
    $check($fmt->serialize($page) === $pageText, 'the page is written as it was read', $fmt->serialize($page), $pageText);
    $after = array_map(static fn (Document $d): string => canon($fmt->toJSON($d)), [$layout, $page, ...array_values($parts ?? [])]);
    $check($after === $trees, 'the layout, the page and the parts are as they were', null, null);
    return $errors;
}

$templatesApi = new Templates($fmt);
foreach (json_decode((string) file_get_contents($root . '/fixtures/templates.json'), true, 512, JSON_THROW_ON_ERROR) as $c) {
    try {
        $errors = runTemplatesCase($fmt, $templatesApi, $partsRenderer, $c);
    } catch (Throwable $e) {
        $errors = ['crashed: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getLine()];
    }
    if ($errors === []) {
        $passed++;
    } else {
        $failed++;
        echo 'FAIL templates.json (layouts) :: ' . $c['name'] . "\n";
        foreach ($errors as $e) {
            echo "    {$e}\n";
        }
    }
}

// The blog's boxes filled by the server (PHP only; rendering.md §7.21): what withBlog gives for a box's
// type and attributes goes inside it as lines; a box it gives nothing for (null or "") stays empty.
$filled = $partsRenderer->withBlog(static function (string $type, array $props, string $indent): ?string {
    return match ($type) {
        'PostDate' => $indent . '  <time class="wge-post-date" datetime="2026-12-11">2026年12月11日</time>' . "\n",
        'PostTerms' => ($props['kind'] ?? null) === 'tags' ? null : $indent . '  <ul class="wge-post-categories" aria-label="カテゴリー"><li><a href="../category/news/">お知らせ</a></li></ul>' . "\n",
        default => '',
    };
});
$got = $filled->renderFragment($fmt->parse("<Stack>\n  <PostDate />\n  <PostTerms kind=\"categories\" />\n  <PostTerms kind=\"tags\" />\n  <PostPager />\n</Stack>\n"));
$want = "<div class=\"wge-stack\">\n  <div class=\"wge-blog-post-date\">\n    <time class=\"wge-post-date\" datetime=\"2026-12-11\">2026年12月11日</time>\n  </div>\n"
    . "  <div class=\"wge-blog-post-terms\">\n    <ul class=\"wge-post-categories\" aria-label=\"カテゴリー\"><li><a href=\"../category/news/\">お知らせ</a></li></ul>\n  </div>\n"
    . "  <div class=\"wge-blog-post-terms\"></div>\n  <div class=\"wge-blog-post-pager\"></div>\n</div>\n";
if ($got === $want) {
    $passed++;
} else {
    $failed++;
    echo "FAIL templates (the blog's boxes filled by the server)\n      actual:   " . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n      expected: " . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n";
}

// Whether raw HTML ends closed (rendering.md §7.23.3): the same answer as sanitize-html.mjs's rawHtmlProblem.
foreach (json_decode((string) file_get_contents($root . '/fixtures/render/raw-html.json'), true, 512, JSON_THROW_ON_ERROR)['cases'] as $c) {
    $got = \WebGenEngine\Source\HtmlSanitizer::rawProblem($c['html']);
    if ($got === $c['problem']) {
        $passed++;
    } else {
        $failed++;
        echo 'FAIL render/raw-html.json :: ' . json_encode($c['html'], JSON_UNESCAPED_UNICODE) . "\n      actual:   " . json_encode($got) . "\n      expected: " . json_encode($c['problem']) . "\n";
    }
}

// -------------------------------------------------------------- displays (display-templates.md)

/**
 * A display's definition with the fields its slots take: why it is refused (and that filling refuses it
 * the same way); else one thing filled in (its canonical source), written by the renderer, with no
 * script, no picture but an uploaded or stand-in one, and the definition as it was. And, on every one
 * filled, that the renderer writes it again from inside a Collection it is writing (display-templates.md
 * §5: the server writes each thing while it writes the page), the same as alone.
 */
function runDisplaysCase(SourceFormat $fmt, Displays $displaysApi, Renderer $renderer, array $c): array
{
    $errors = [];
    $check = static function (bool $ok, string $what, mixed $actual, mixed $expected) use (&$errors): void {
        if (!$ok) {
            $errors[] = $what . "\n      actual:   " . canon($actual) . "\n      expected: " . canon($expected);
        }
    };
    // What a display may hold, and every other part of the schema named as refused: a part allowed on
    // one side only, or one the schema gains, is caught here.
    if (isset($c['allowed'])) {
        $allowed = Displays::ALLOWED;
        sort($allowed);
        $want = $c['allowed'];
        sort($want);
        $check($allowed === $want, 'what a display may hold', Displays::ALLOWED, $c['allowed']);
        $named = [...$c['allowed'], ...$c['refused']];
        sort($named);
        $all = array_map(static fn (array $x): string => $x['name'], $fmt->schema()['components']);
        sort($all);
        $check($named === $all, 'every part of the schema named once', $named, $all);
        return $errors;
    }
    $def = $fmt->parse($c['definition']);
    $tree = canon($fmt->toJSON($def));
    $found = $displaysApi->displayProblem($def, $c['fields'], $c['declaration'] ?? null);
    $got = placeOfProblem($found);
    $wanted = isset($c['problem']) ? ['code' => $c['problem']['code'], 'line' => $c['problem']['line'], 'column' => $c['problem']['column']] : null;
    $check(canon($got) === canon($wanted), 'problem', $got, $wanted);
    // Its words too, where the case gives them (the same in JS and PHP).
    if (isset($c['problem']['message'])) {
        $check(($found['message'] ?? null) === $c['problem']['message'], 'the problem\'s words', $found['message'] ?? null, $c['problem']['message']);
    }
    // A value {"text": […]} is that text, as a source's (for the limits); any other value as it is. So
    // are the title, and "filled" when it is a list.
    $valueOf = static fn (mixed $v): mixed => is_array($v) && array_key_exists('text', $v) ? textOf($v['text']) : $v;
    $level = $c['titleLevel'] ?? 2;
    $title = $valueOf($c['title'] ?? '');
    $item = array_map($valueOf, $c['item'] ?? []);
    if (isset($c['problem'])) {
        try {
            $displaysApi->fillDisplay($def, $c['fields'], $item, $c['declaration'] ?? [], $level, $title);
            $errors[] = 'filled a definition that is refused';
        } catch (DisplayError $e) {
            $check($e->errorCode === $c['problem']['code'], 'filling refuses it the same way', $e->errorCode, $c['problem']['code']);
        }
        return $errors;
    }
    $out = $displaysApi->fillDisplay($def, $c['fields'], $item, $c['declaration'], $level, $title);
    $filled = $fmt->serializeCanonical($out);
    $want = textOf($c['filled']);
    $short = static fn (string $s): string => mb_strlen($s, 'UTF-8') > 2000 ? mb_substr($s, 0, 2000, 'UTF-8') . '…' : $s;
    $check($filled === $want, 'filled', $short($filled), $short($want));
    $html = $renderer->renderFragment($out);
    if (array_key_exists('html', $c)) {
        $check($html === $c['html'], 'html', $html, $c['html']);
    }
    $check(preg_match('/<script|<img src=x|javascript:/i', $html) !== 1, 'no script nor a thing\'s markup in the HTML', $html, null);
    // (A stand-in picture stands only in a slot, which a thing's picture fills or takes out.)
    preg_match_all('/ src="([^"]*)"/', $html, $srcs);
    foreach ($srcs[1] as $src) {
        $check(preg_match('#^\.\./media/[0-9a-f]{16}\.(?:jpg|png|gif|webp)$#D', $src) === 1, 'a picture is an uploaded one', $src, '../media/…');
    }
    $check(!str_contains($filled, ' slot='), 'no slot is left', $filled, null);
    $check(canon($fmt->toJSON($def)) === $tree && $fmt->serialize($def) === $c['definition'], 'the definition is as it was', null, null);
    // Written again from inside a Collection by the very renderer writing the page (the copy
    // withCollection made, the closure holding it), in a fragment and in a whole page: as the thing
    // written alone and put in at the list's indent.
    $page = $fmt->parse("<Section>\n  <Collection type=\"stall\" />\n  <Collection type=\"stall\" />\n</Section>\n");
    $self = null;
    $self = $renderer->withCollection(static function (array $props, string $indent) use (&$self, $out): string {
        return $self->renderFragment($out, $indent);
    });
    $alone = $renderer->withCollection(static fn (array $props, string $indent): string => implode('', array_map(static fn (string $l): string => $indent . $l . "\n", $html === '' ? [] : explode("\n", rtrim($html, "\n")))));
    $check($self->renderFragment($page) === $alone->renderFragment($page), 'written again from inside a Collection, as alone', $self->renderFragment($page), $alone->renderFragment($page));
    $check($self->renderPage($page, '合成') === $alone->renderPage($page, '合成'), 'written again from inside a Collection of a whole page, as alone', null, null);
    return $errors;
}

$displaysApi = new Displays($fmt);
$displaysRenderer = new Renderer($schema, $defaultTheme, $baseCss);
foreach (json_decode((string) file_get_contents($root . '/fixtures/displays.json'), true, 512, JSON_THROW_ON_ERROR) as $c) {
    try {
        $errors = runDisplaysCase($fmt, $displaysApi, $displaysRenderer, $c);
    } catch (Throwable $e) {
        $errors = ['crashed: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getLine()];
    }
    if ($errors === []) {
        $passed++;
    } else {
        $failed++;
        echo 'FAIL displays.json :: ' . $c['name'] . "\n";
        foreach ($errors as $e) {
            echo "    {$e}\n";
        }
    }
}

// -------------------------------------------------- the words of the errors (admin-english.md §36)

/** The error a case's input makes, thrown or given (a part's Fill not used is its first notice); null for none. */
$errorOf = static function (array $c) use ($fmt, $schema, $defaultTheme, $fonts, $partsApi, $templatesApi, $displaysApi, $displaysRenderer): ?array {
    $source = static fn (): Document => $fmt->parse(isset($c['bytes']) ? (string) hex2bin($c['bytes']) : textOf($c['source']));
    switch ($c['do']) {
        case 'parse':
            $source();
            return null;
        case 'edit':
            $doc = $source();
            foreach ($c['edits'] as $op) {
                applyOp($fmt, $doc, $op);
            }
            return null;
        case 'definition':
            return $partsApi->definitionProblem($source());
        case 'page':
            return $partsApi->pageProblem($source());
        case 'expand':
            $notices = [];
            $partsApi->expandParts($source(), array_map(static fn (string|array $t): Document => $fmt->parse(textOf($t)), $c['parts']), ($c['lenient'] ?? false) === true, $notices);
            return $notices[0] ?? null;
        case 'layout':
            return $templatesApi->templateProblem($source(), $c['kind']);
        case 'in-layout':
            $templatesApi->expandTemplate($source(), $fmt->parse(textOf($c['page'])));
            return null;
        case 'display':
            return $displaysApi->displayProblem($source(), $c['fields'], $c['declaration'] ?? null);
        case 'fill':
            $displaysApi->fillDisplay($source(), $c['fields'], [], $c['declaration']);
            return null;
        case 'design':
            return $fonts->check($c['design']);
        case 'theme':
            Renderer::validateTheme($schema, array_key_exists('theme', $c) ? $c['theme'] : patch($defaultTheme, $c['themePatch']));
            return null;
        case 'write':
            $p = $c['page'];
            $displaysRenderer->withBlogLinks($c['blogHref'] ?? null, null)->renderPage($fmt->parse(''), $p['title'], $p['lang'] ?? 'ja', head: $p['head'] ?? [], scripts: $p['scripts'] ?? []);
            return null;
        case 'styles':
            $displaysRenderer->withPluginStyles(static fn (): mixed => $c['pluginStyles'])->stylesheet();
            return null;
        default:
            throw new LogicException("unknown do {$c['do']}");
    }
};

/** A word kept, as the cases have it: without "with" when nothing fills it. */
function keptAs(array $kept): array
{
    $values = array_map(static fn (mixed $v): mixed => is_array($v) ? keptAs($v) : $v, $kept['with'] ?? []);
    return $values === [] ? ['word' => $kept['word']] : ['word' => $kept['word'], 'with' => $values];
}

// Each case breaks one rule: the same code, key and values in JS and PHP (a difference would say another
// thing on the screen than on the server), and the Japanese they were before there was a table. What the
// words are made of is read by a reader that writes down what it is given; an exception keeps it too.
const WRITTEN = '["source-errors.';
function unwritten(string $text): array
{
    [$word, $values] = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    return ['word' => $word, 'with' => array_map(static fn (mixed $v): mixed => is_string($v) && str_starts_with($v, WRITTEN) ? unwritten($v) : $v, $values)];
}
/** @param array<string, true> $seen */
function runWordsCase(Closure $errorOf, array $c, array &$seen): array
{
    $errors = [];
    $check = static function (mixed $actual, string $what, mixed $expected) use (&$errors): void {
        if (canon($actual) !== canon($expected)) {
            $errors[] = $what . "\n      actual:   " . canon($actual) . "\n      expected: " . canon($expected);
        }
    };
    $found = static function (?Closure $words) use ($errorOf, $c): array {
        $before = Messages::readWith($words);
        try {
            $problem = $errorOf($c);
            return $problem === null ? [] : $problem + ['thrown' => null, 'names' => array_keys($problem)];
        } catch (SourceError | EditError | PartError | TemplateError | DisplayError | RenderError $e) {
            return ['code' => $e->errorCode, 'key' => $e instanceof RenderError ? $e->key : null, 'message' => $e->getMessage(), 'thrown' => $e->words];
        } finally {
            Messages::readWith($before);
        }
    };
    $japanese = $found(null);
    if (!isset($japanese['message'])) {
        return ['no error'];
    }
    $check($japanese['code'] ?? null, 'code', $c['expect']['code'] ?? null);
    $check($japanese['key'] ?? null, 'key', $c['expect']['key'] ?? null);
    // What a problem's words are made of stays inside: the program is told the sentence, and where it is.
    $check(array_values(array_diff($japanese['names'] ?? [], ['code', 'key', 'part', 'slot', 'line', 'column', 'message'])), 'what else the program is told', []);
    // An exception's message has its code and its place before the words.
    if ($japanese['thrown'] === null || !str_starts_with($japanese['message'], $japanese['code'] . ' ') || !str_ends_with($japanese['message'], ' ' . $c['expect']['message'])) {
        $check($japanese['message'], 'message', $c['expect']['message']);
    }
    ['message' => $message, 'thrown' => $thrown] = $found(static fn (string $key, array $values): string => json_encode([$key, (object) $values], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $words = unwritten(substr($message, (int) strpos($message, WRITTEN)));
    $check(keptAs($words), 'words', $c['expect']['words']);
    if ($thrown !== null) {
        $check(keptAs($thrown), 'the words the exception keeps', $c['expect']['words']);
    }
    $walk = static function (array $kept) use (&$walk, &$seen): void {
        $seen[$kept['word']] = true;
        foreach ($kept['with'] as $v) {
            if (is_array($v)) {
                $walk($v);
            }
        }
    };
    $walk($words);
    return $errors;
}

$seen = [];
$results = [];
foreach (json_decode((string) file_get_contents($root . '/fixtures/words/errors.json'), true, 512, JSON_THROW_ON_ERROR) as $c) {
    if (($c['only'] ?? 'php') === 'php') {
        try {
            $results[$c['name']] = runWordsCase($errorOf, $c, $seen);
        } catch (Throwable $e) {
            $results[$c['name']] = ['crashed: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getLine()];
        }
    }
}
// Every word of the table is in a case, but those no input reaches: a block that stands only in another
// refused before it, and a move into itself (what moves is out of the page by then).
$notReached = ['source-errors.edit.move-inside', ...array_map(static fn (string $n): string => "source-errors.part-name.{$n}", ['fill', 'field', 'submit', 'row', 'header-cell', 'cell', 'nav-link'])];
$table = array_keys(json_decode((string) file_get_contents($root . '/words/ja/source-errors.json'), true, 512, JSON_THROW_ON_ERROR));
$results['every word of the table is in a case'] = array_values(array_diff($table, array_keys($seen), $notReached));
foreach ($results as $name => $errors) {
    if ($errors === []) {
        $passed++;
    } else {
        $failed++;
        echo 'FAIL words/errors.json :: ' . $name . "\n";
        foreach ($errors as $e) {
            echo "    {$e}\n";
        }
    }
}

echo 'php ' . PHP_VERSION . ": {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
