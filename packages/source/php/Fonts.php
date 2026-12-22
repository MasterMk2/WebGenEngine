<?php
// A site's design (docs/design/design.md): the fonts an admin may choose from ../fonts.json, laid over
// the operator's theme. Behaviour must match js/fonts.mjs; both are checked against
// ../fixtures/render/design.json by their run-fixtures scripts.

declare(strict_types=1);

namespace WebGenEngine\Source;

require_once __DIR__ . '/Messages.php';

final class Fonts
{
    /** @var array<string, array> the candidates by id */
    private array $byId = [];

    public function __construct(private readonly array $list)
    {
        foreach ($list['fonts'] as $f) {
            $this->byId[$f['id']] = $f;
        }
    }

    public static function fromFile(string $root): self
    {
        return new self(json_decode((string) file_get_contents($root . '/fonts.json'), true, 512, JSON_THROW_ON_ERROR));
    }

    /** @return list<string> the theme's slots a design may set: body, heading */
    public function slots(): array
    {
        return $this->list['slots'];
    }

    public function fontOf(mixed $id): ?array
    {
        return is_string($id) ? ($this->byId[$id] ?? null) : null;
    }

    // json_decode gives [] for both {} and []; a design's objects may be either when empty.
    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    /**
     * The first problem of a design as it is saved, in a fixed order shared with JS: its fonts by
     * slot, then unknown slots, then unknown keys. Null when it may be saved.
     *
     * @return array{key: string, message: string}|null
     */
    public function check(mixed $design): ?array
    {
        if (!self::isObject($design)) {
            return Messages::told(['key' => '', 'words' => Messages::said('source-errors.design.object')]);
        }
        if (array_key_exists('fonts', $design)) {
            $fonts = $design['fonts'];
            if (!self::isObject($fonts)) {
                return Messages::told(['key' => 'fonts', 'words' => Messages::said('source-errors.option.object')]);
            }
            foreach ($this->slots() as $slot) {
                if (array_key_exists($slot, $fonts) && $this->fontOf($fonts[$slot]) === null) {
                    return Messages::told(['key' => "fonts.{$slot}", 'words' => Messages::said('source-errors.design.font')]);
                }
            }
            foreach (array_keys($fonts) as $k) {
                if (!in_array((string) $k, $this->slots(), true)) {
                    return Messages::told(['key' => "fonts.{$k}", 'words' => Messages::said('source-errors.design.slot')]);
                }
            }
        }
        foreach (array_keys($design) as $k) {
            if ((string) $k !== 'fonts') {
                return Messages::told(['key' => (string) $k, 'words' => Messages::said('source-errors.option.key')]);
            }
        }
        return null;
    }

    /**
     * The slots the design sets to a candidate. A saved design whose font left the list (a new
     * version of WGE) leaves that slot to the theme, so a site never stops being written over it.
     *
     * @return array<string, array> candidates by slot
     */
    public function chosen(mixed $design): array
    {
        $fonts = self::isObject($design) && self::isObject($design['fonts'] ?? null) ? $design['fonts'] : [];
        $out = [];
        foreach ($this->slots() as $slot) {
            if (array_key_exists($slot, $fonts) && ($f = $this->fontOf($fonts[$slot])) !== null) {
                $out[$slot] = $f;
            }
        }
        return $out;
    }

    /**
     * The one stylesheet of Google Fonts for the candidates named, in the list's order, each once
     * (css2 API, font-display: swap); null when none of them is Google's.
     *
     * @param list<string> $ids
     */
    public function google(array $ids): ?string
    {
        $query = [];
        foreach ($this->list['fonts'] as $f) {
            if ($f['kind'] === 'google' && in_array($f['id'], $ids, true)) {
                $weights = $f['weights'];
                sort($weights);
                $query[] = 'family=' . str_replace(' ', '+', $f['family']) . ':wght@' . implode(';', $weights);
            }
        }
        if ($query === []) {
            return null;
        }
        $query[] = 'display=' . $this->list['google']['display'];
        return $this->list['google']['css'] . '?' . implode('&', $query);
    }

    /**
     * The operator's theme with the design on it: each slot it sets gets its candidate's stack. The
     * theme's own stylesheets stay while a slot still uses the theme's own font (the body's, or the
     * headings' when the theme has one), and Google's comes after them. One stylesheet is written as
     * a string, as a theme has it; none leaves the key out.
     */
    public function apply(array $theme, mixed $design): array
    {
        $set = $this->chosen($design);
        if ($set === []) {
            return $theme;
        }
        $font = $theme['font'];
        $usesOwn = false;
        foreach ($this->slots() as $slot) {
            if (isset($set[$slot])) {
                $font[$slot] = $set[$slot]['stack'];
            } elseif ($slot === 'body' || array_key_exists($slot, $theme['font'])) {
                $usesOwn = true;
            }
        }
        $google = $this->google(array_column(array_values($set), 'id'));
        $sheets = [...($usesOwn ? self::stylesheets($theme) : []), ...($google === null ? [] : [$google])];
        unset($font['stylesheet']);
        if (count($sheets) === 1) {
            $font['stylesheet'] = $sheets[0];
        } elseif (count($sheets) > 1) {
            $font['stylesheet'] = $sheets;
        }
        $theme['font'] = $font;
        return $theme;
    }

    /**
     * The stylesheets a theme loads its fonts from (rendering.md §4): none, one, or a list.
     *
     * @return list<string>
     */
    public static function stylesheets(array $theme): array
    {
        $s = $theme['font']['stylesheet'] ?? null;
        return $s === null ? [] : (is_array($s) ? array_values($s) : [$s]);
    }
}
