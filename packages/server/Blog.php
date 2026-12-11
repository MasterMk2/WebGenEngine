<?php
// The blog's own pages (2026-11-23): its contents page (index.html) and its feed (feed.xml),
// made again from the published posts each time one is published, taken back or renamed,
// and the frame around each post: its date and the way back to the contents (2026-11-24).
// The contents page's heading is written in the source format and rendered like any page;
// the list of posts and the frame are written here, with fixed classes and every value
// escaped, so a post's title or description never becomes markup. Spec: docs/design/blog.md.

declare(strict_types=1);

namespace WebGenEngine\Server;

use WebGenEngine\Source\Document;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

final class Blog
{
    public function __construct(
        private readonly string $title,
        private readonly SourceFormat $format,
        private readonly Renderer $renderer,
        /** Where the site is seen (https://…/), for the feed's links; null writes no feed */
        private readonly ?string $siteUrl = null,
        private readonly string $timeZone = 'Asia/Tokyo',
        /** An edition being prepared (editions.md §5): the contents page says noindex, and no feed is written */
        private readonly bool $noindex = false,
    ) {
    }

    public function title(): string
    {
        return $this->title;
    }

    /**
     * The files to write, by name in the site folder. $posts are the published posts, newest first;
     * "image" is the post's first picture as seen from the contents page (Api::contentsImage).
     *
     * $header and $footer are the blog's published parts as seen from the contents page (blog.md §8).
     *
     * @param list<array{id: string, title: string, date: string, description?: string, image?: string|null}> $posts
     * @param array<string, string> $more more for the head: a site's icon (site.md §10)
     * @param array<string, mixed> $scripts the plugins' scripts for it (rendering.md §7.9): a site's menu that folds
     * @param list<array{id: int, name: string, href: string}> $categories the categories with published posts (taxonomy.md §5.3), listed under the posts; none: as before
     * @param Renderer|null $renderer the one to write it with (a site's, with the blog's boxes in its header and footer filled, Api::blogIn); null: the blog's own
     * @return array<string, string|null> null removes the file
     */
    public function files(array $posts, ?Document $header = null, ?Document $footer = null, array $more = [], array $scripts = [], array $categories = [], ?Renderer $renderer = null): array
    {
        $head = $this->contentsHead($more);
        // In a site (site.md §9) the contents page carries the site's header and footer, made for it.
        $html = ($renderer ?? $this->renderer)->renderPage($this->format->parse($this->contentsSource()), $this->title, 'ja', 'style.css', false, $head, $header, $footer, $scripts);
        return ['index.html' => self::insertIntoMain($html, '', $this->contentsList($posts, '', $categories)), 'feed.xml' => $this->feed($posts)];
    }

    /** The head of the contents page: for search engines and sharing where the site has an address, and $more. */
    public function contentsHead(array $more = []): array
    {
        return ($this->noindex ? ['robots' => 'noindex'] : []) + ($this->siteUrl === null ? [] : ['url' => rtrim($this->siteUrl, '/') . '/', 'type' => 'website', 'siteName' => $this->title]) + $more;
    }

    /** Whether the blog has its feed (feed.xml): where the site has an address and is for search engines. */
    public function hasFeed(): bool
    {
        return $this->siteUrl !== null && !$this->noindex;
    }

    // ------------------------------------------------------------ a layout's boxes (rendering.md §7.21)
    // What the server puts in the boxes a layout's parts write (Renderer::withBlog), each as the lines
    // inside its box, one step in from $indent: the markup of the blog's own frame and contents page,
    // with the same classes, every value escaped. $toBlog is the way from the page to the blog's folder.

    /** The post's title as the page's first heading (PostTitle). */
    public static function titleBox(string $title, string $indent): string
    {
        return $indent . '  <h1 class="wge-heading">' . self::h($title) . "</h1>\n";
    }

    /** The post's date (PostDate). */
    public static function dateBox(string $date, string $indent): string
    {
        return $indent . '  ' . self::time('wge-post-date', $date) . "\n";
    }

    /**
     * The post's categories or tags (PostTerms), as links ({name, href}); null with none.
     *
     * @param list<array{name: string, href: string}> $terms
     */
    public static function termsBox(string $kind, array $terms, string $indent): ?string
    {
        if ($terms === []) {
            return null;
        }
        [$class, $label] = $kind === 'tags' ? ['wge-post-tags', 'タグ'] : ['wge-post-categories', 'カテゴリー'];
        $out = $indent . '  <ul class="' . $class . '" aria-label="' . $label . "\">\n";
        foreach ($terms as $t) {
            $out .= $indent . '    <li><a href="' . self::h($t['href']) . '">' . self::h($t['name']) . "</a></li>\n";
        }
        return $out . $indent . "  </ul>\n";
    }

    /** The posts on either side (PostPager), older first; null with neither. */
    public static function pagerBox(?array $newer, ?array $older, string $toBlog, string $indent): ?string
    {
        if ($newer === null && $older === null) {
            return null;
        }
        $link = static fn (array $post, string $class, string $rel, string $label): string => $indent . '    <a class="wge-post-pager-link ' . $class . '" href="' . self::h($toBlog . $post['id']) . '/" rel="' . $rel . '">'
            . '<span class="wge-post-pager-label">' . $label . '</span><span class="wge-post-pager-title">' . self::h($post['title']) . "</span></a>\n";
        return $indent . "  <nav class=\"wge-post-pager\" aria-label=\"前後の記事\">\n"
            . ($older !== null ? $link($older, 'wge-post-older', 'prev', '‹ 前の記事') : '')
            . ($newer !== null ? $link($newer, 'wge-post-newer', 'next', '次の記事 ›') : '')
            . $indent . "  </nav>\n";
    }

    /**
     * A list's heading (ListTitle): the blog's name on its contents page; on a category's or tag's page
     * what it is, its name and its description.
     *
     * @param array{kind: string, name: string, description: string}|null $term
     */
    public function listTitleBox(?array $term, string $indent): string
    {
        $in = $indent . '  ';
        if ($term === null) {
            return $in . '<h1 class="wge-heading">' . self::h($this->title) . "</h1>\n";
        }
        return $in . '<p class="wge-text wge-size-sm wge-tone-muted">' . self::h(self::KIND_WORDS[$term['kind']] ?? $term['kind']) . "</p>\n"
            . $in . '<h1 class="wge-heading">' . self::h($term['name']) . "</h1>\n"
            . ($term['description'] !== '' ? $in . '<p class="wge-text">' . self::h($term['description']) . "</p>\n" : '');
    }

    /**
     * Posts as the contents page lists them (PostList, and RecentPosts but as titles): rows by default,
     * as cards in two or three columns, the picture at the end, the start, on top or none ($props of
     * the part, checked by the parser). "image" is each post's picture as seen from the page.
     *
     * @param list<array{id: string, title: string, date: string, description?: string, image?: string|null}> $posts
     * @param array<string, string> $props
     */
    public static function postsBox(array $posts, string $toBlog, array $props, string $indent): string
    {
        $cards = ($props['view'] ?? null) === 'cards';
        $classes = ['wge-posts'];
        if ($cards) {
            $classes[] = 'wge-posts-cards';
            $classes[] = 'wge-posts-columns-' . (($props['columns'] ?? '2') === '3' ? '3' : '2');
        }
        $thumb = in_array($props['thumb'] ?? null, ['start', 'end', 'top', 'none'], true) ? $props['thumb'] : null;
        // A class only where it changes something (base.css "@layout"): the rows have the picture at
        // the end and the cards on top already, and with none there is no picture.
        if ($thumb === 'start' || $thumb === 'top' || ($thumb === 'end' && $cards)) {
            $classes[] = 'wge-posts-thumb-' . $thumb;
        }
        $in = $indent . '  ';
        if ($posts === []) {
            return $in . '<div class="' . implode(' ', $classes) . "\">\n" . $in . "  <p class=\"wge-posts-empty\">まだ記事はありません。</p>\n" . $in . "</div>\n";
        }
        $lines = ['<div class="' . implode(' ', $classes) . '">', '  <ol class="wge-posts-list">'];
        foreach ($posts as $post) {
            $lines[] = '    <li class="wge-posts-item">';
            $lines[] = '      <div class="wge-posts-body">';
            $lines[] = '        ' . self::time('wge-posts-date', $post['date']);
            $lines[] = '        <h2 class="wge-posts-title"><a href="' . self::h($toBlog . $post['id']) . '/">' . self::h($post['title']) . '</a></h2>';
            if (($post['description'] ?? '') !== '') {
                $lines[] = '        <p class="wge-posts-description">' . self::h($post['description']) . '</p>';
            }
            $lines[] = '      </div>';
            if (($post['image'] ?? null) !== null && $thumb !== 'none') {
                $lines[] = '      <img class="wge-posts-thumb" src="' . self::h($post['image']) . '" alt="" loading="lazy" decoding="async">';
            }
            $lines[] = '    </li>';
        }
        $lines[] = '  </ol>';
        $lines[] = '</div>';
        return implode('', array_map(static fn (string $l): string => $in . $l . "\n", $lines));
    }

    /**
     * The latest posts as their titles only (RecentPosts view="titles"), each a link; null with none.
     *
     * @param list<array{id: string, title: string}> $posts
     */
    public static function titlesBox(array $posts, string $toBlog, string $indent): ?string
    {
        if ($posts === []) {
            return null;
        }
        $out = $indent . "  <ul class=\"wge-recent-posts\">\n";
        foreach ($posts as $post) {
            $out .= $indent . '    <li><a href="' . self::h($toBlog . $post['id']) . '/">' . self::h($post['title']) . "</a></li>\n";
        }
        return $out . $indent . "  </ul>\n";
    }

    /**
     * The blog's categories or tags that have a published post (TermList), as the contents page lists
     * its categories ({id, name, href}, the href from the blog's folder), the one a page is of marked;
     * null with none.
     *
     * @param list<array{id: int, name: string, href: string}> $terms
     */
    public static function termListBox(string $kind, array $terms, string $toBlog, ?int $current, string $indent): ?string
    {
        if ($terms === []) {
            return null;
        }
        $out = $indent . '  <ul class="wge-posts-categories-list" aria-label="' . ($kind === 'tags' ? 'タグ' : 'カテゴリー') . "\">\n";
        foreach ($terms as $t) {
            $out .= $indent . '    <li><a href="' . self::h($toBlog . $t['href']) . '"' . ($t['id'] === $current ? ' aria-current="page"' : '') . '>' . self::h($t['name']) . "</a></li>\n";
        }
        return $out . $indent . "  </ul>\n";
    }

    /** What each kind is called on its pages (taxonomy.md §5). */
    private const KIND_WORDS = ['category' => 'カテゴリー', 'tag' => 'タグ'];

    /**
     * The page of the posts of a category or a tag (taxonomy.md §5.3), $up below the blog's folder
     * ("../../" for category/<slug>/): the way back to the contents, a band that names it as the
     * contents page's names the blog, its posts as the contents page lists them, the blog's
     * categories, and the way back again. Its name and description are written in the band as text.
     *
     * @param list<array{id: string, title: string, date: string, description?: string, image?: string|null}> $posts its published posts, newest first, their pictures as seen from this page
     * @param list<array{id: int, name: string, href: string}> $categories the categories with published posts, each href from the blog's folder
     * @param array<string, mixed> $head
     * @param array<string, mixed> $scripts
     * @param Renderer|null $renderer as files() takes it
     */
    public function archive(string $kind, int $id, string $name, string $description, array $posts, string $up, array $categories, ?Document $header, ?Document $footer, array $head, array $scripts = [], ?Renderer $renderer = null): string
    {
        $words = self::KIND_WORDS[$kind] ?? $kind;
        $source = "<Section background=\"subtle\" padding=\"md\" width=\"narrow\">\n  <Stack>\n    <Text size=\"sm\" tone=\"muted\">" . self::text($words) . "</Text>\n    <Heading level=\"1\">" . self::text($name) . "</Heading>\n"
            . ($description !== '' ? '    <Text>' . self::text($description) . "</Text>\n" : '') . "  </Stack>\n</Section>\n";
        $html = ($renderer ?? $this->renderer)->renderPage($this->format->parse($source), $words . '：' . $name . ' – ' . $this->title, 'ja', $up . 'style.css', false, $head, $header, $footer, $scripts);
        $before = "<div class=\"wge-archive-head\">\n  <div>\n    <p class=\"wge-post-crumb\"><a href=\"" . self::h($up) . '">‹ ' . self::h($this->title) . "</a></p>\n  </div>\n</div>\n";
        return self::insertIntoMain($html, $before, $this->contentsList($posts, $up, $categories, $kind === 'category' ? $id : null, true));
    }

    // The contents page's heading: the blog's name on a pale band (2026-11-26: the site's header
    // above is on the main colour, so a band of that colour too read as one heavy block), in a Stack
    // so that it lines up with the list.
    public function contentsSource(): string
    {
        return "<Section background=\"subtle\" padding=\"md\" width=\"narrow\">\n  <Stack>\n    <Heading level=\"1\">" . self::text($this->title) . "</Heading>\n  </Stack>\n</Section>\n";
    }

    /**
     * The list of posts under the heading: date, title, description and first picture of each.
     * The whole row opens the post (CSS); its link is the title. $up is the way to the blog's folder
     * from the page it is on (a category's or tag's, taxonomy.md §5.3); $categories, the blog's
     * categories with published posts, go under it ($current marked); none: as before. The page of a
     * category or tag ($archive) ends with the way back to the contents, not the feed.
     *
     * @param list<array{id: string, title: string, date: string, description?: string, image?: string|null}> $posts
     * @param list<array{id: int, name: string, href: string}> $categories
     */
    public function contentsList(array $posts, string $up = '', array $categories = [], ?int $current = null, bool $archive = false): string
    {
        if ($posts === []) {
            return "<div class=\"wge-posts\">\n  <p class=\"wge-posts-empty\">まだ記事はありません。</p>\n</div>\n";
        }
        $lines = ['<div class="wge-posts">', '  <ol class="wge-posts-list">'];
        foreach ($posts as $post) {
            $lines[] = '    <li class="wge-posts-item">';
            $lines[] = '      <div class="wge-posts-body">';
            $lines[] = '        ' . self::time('wge-posts-date', $post['date']);
            $lines[] = '        <h2 class="wge-posts-title"><a href="' . self::h($up . $post['id']) . '/">' . self::h($post['title']) . '</a></h2>';
            if (($post['description'] ?? '') !== '') {
                $lines[] = '        <p class="wge-posts-description">' . self::h($post['description']) . '</p>';
            }
            $lines[] = '      </div>';
            // Beside its title the picture says nothing more, so screen readers skip it (alt="").
            if (($post['image'] ?? null) !== null) {
                $lines[] = '      <img class="wge-posts-thumb" src="' . self::h($post['image']) . '" alt="" loading="lazy" decoding="async">';
            }
            $lines[] = '    </li>';
        }
        $lines[] = '  </ol>';
        if ($categories !== []) {
            $lines[] = '  <nav class="wge-posts-categories" aria-label="カテゴリー">';
            $lines[] = '    <h2 class="wge-posts-categories-title">カテゴリー</h2>';
            $lines[] = '    <ul class="wge-posts-categories-list">';
            foreach ($categories as $c) {
                $lines[] = '      <li><a href="' . self::h($up . $c['href']) . '"' . ($c['id'] === $current ? ' aria-current="page"' : '') . '>' . self::h($c['name']) . '</a></li>';
            }
            $lines[] = '    </ul>';
            $lines[] = '  </nav>';
        }
        if ($archive) {
            $lines[] = '  <p class="wge-posts-back"><a class="wge-post-back" href="' . self::h($up) . '">‹ 記事の一覧へ</a></p>';
        } elseif ($this->siteUrl !== null && !$this->noindex) {
            $lines[] = '  <p class="wge-posts-feed"><a href="feed.xml">RSS フィード（新しい記事の知らせを受け取る）</a></p>';
        }
        $lines[] = '</div>';
        return implode("\n", $lines) . "\n";
    }

    // A published post with its frame: the way back to the contents and the date above the
    // post's own text, and a link back to the contents after it. $newer and $older are the
    // published posts on either side ({id, title}, blog.md §10); with neither, the frame is as before.
    // $terms are its categories, listed under the date, and its tags, before the posts on either side
    // ({name, href}, the href from the post; taxonomy.md §5.2); with none, the frame is as before.
    // $title is the post's title when its own text no longer has it as its first heading (moved to the
    // layout's PostTitle, classic-theme-import.md §8.3 の 2), or never had a heading 1 (made while the
    // posts' layout was published, §3.7.8): written above its date; null, as before.
    public function framePost(string $page, string $date, ?array $newer = null, ?array $older = null, ?array $terms = null, ?string $title = null): string
    {
        $head = "<div class=\"wge-post-head\">\n  <div>\n    <p class=\"wge-post-crumb\"><a href=\"../\">‹ " . self::h($this->title) . "</a></p>\n    "
            . ($title === null ? '' : '<h1 class="wge-heading">' . self::h($title) . "</h1>\n    ")
            . self::time('wge-post-date', $date) . "\n" . self::termList('wge-post-categories', 'カテゴリー', $terms['categories'] ?? []) . "  </div>\n</div>\n";
        $tags = self::termList('wge-post-tags', 'タグ', $terms['tags'] ?? []);
        if ($newer === null && $older === null) {
            $foot = $tags === ''
                ? "<div class=\"wge-post-foot\">\n  <div><a class=\"wge-post-back\" href=\"../\">‹ 記事の一覧へ</a></div>\n</div>\n"
                : "<div class=\"wge-post-foot\">\n  <div>\n" . $tags . "    <a class=\"wge-post-back\" href=\"../\">‹ 記事の一覧へ</a>\n  </div>\n</div>\n";
            return self::insertIntoMain($page, $head, $foot);
        }
        // Older first (on the left), as one reads back in time; each link names the post it opens.
        $link = static fn (array $post, string $class, string $rel, string $label): string => '      <a class="wge-post-pager-link ' . $class . '" href="../' . self::h($post['id']) . '/" rel="' . $rel . '">'
            . '<span class="wge-post-pager-label">' . $label . '</span><span class="wge-post-pager-title">' . self::h($post['title']) . "</span></a>\n";
        $foot = "<div class=\"wge-post-foot\">\n  <div>\n" . $tags . "    <nav class=\"wge-post-pager\" aria-label=\"前後の記事\">\n"
            . ($older !== null ? $link($older, 'wge-post-older', 'prev', '‹ 前の記事') : '')
            . ($newer !== null ? $link($newer, 'wge-post-newer', 'next', '次の記事 ›') : '')
            . "    </nav>\n    <a class=\"wge-post-back\" href=\"../\">‹ 記事の一覧へ</a>\n  </div>\n</div>\n";
        return self::insertIntoMain($page, $head, $foot);
    }

    /** A post's categories or tags as a list of links ({name, href}); "" with none. */
    private static function termList(string $class, string $label, array $terms): string
    {
        if ($terms === []) {
            return '';
        }
        $out = '    <ul class="' . $class . '" aria-label="' . $label . "\">\n";
        foreach ($terms as $t) {
            $out .= '      <li><a href="' . self::h($t['href']) . '">' . self::h($t['name']) . "</a></li>\n";
        }
        return $out . "    </ul>\n";
    }

    // renderPage puts the page's body in <main class="wge-page"> (rendering.md §5); $before goes
    // first in it and $after last. Both are markup made here, never a page's source. The page's
    // own text comes between its first opening tag and its last closing tag, so whatever that
    // text holds (Html is sanitized and has no <main>, but still) cannot move them. The tag has an
    // id when a skip link points to it (rendering.md §7.13).
    private static function insertIntoMain(string $page, string $before, string $after): string
    {
        if (preg_match('#<main class="wge-page"(?: id="wge-main")?>\n#', $page, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return $page;
        }
        $start = $m[0][1];
        $end = strrpos($page, "</main>\n");
        if ($end === false || $end < $start) {
            return $page;
        }
        $start += strlen($m[0][0]);
        return substr($page, 0, $start) . $before . substr($page, $start, $end - $start) . $after . substr($page, $end);
    }

    private static function time(string $class, string $date): string
    {
        return '<time class="' . $class . '" datetime="' . self::h($date) . '">' . self::h(self::dateLabel($date)) . '</time>';
    }

    /** @param list<array{id: string, title: string, date: string, description?: string}> $posts */
    public function feed(array $posts): ?string
    {
        if ($this->siteUrl === null || $this->noindex) {
            return null;
        }
        $base = rtrim($this->siteUrl, '/') . '/';
        $x = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $out = ['<?xml version="1.0" encoding="UTF-8"?>', '<rss version="2.0">', '<channel>', '<title>' . $x($this->title) . '</title>', '<link>' . $x($base) . '</link>', '<description>' . $x($this->title) . '</description>'];
        foreach (array_slice($posts, 0, 50) as $post) {
            $link = $base . $post['id'] . '/';
            $at = new \DateTimeImmutable($post['date'] . ' 00:00:00', new \DateTimeZone($this->timeZone));
            $description = ($post['description'] ?? '') !== '' ? '<description>' . $x($post['description']) . '</description>' : '';
            $out[] = '<item><title>' . $x($post['title']) . '</title><link>' . $x($link) . '</link><guid>' . $x($link) . '</guid><pubDate>' . $at->format(DATE_RSS) . '</pubDate>' . $description . '</item>';
        }
        $out[] = '</channel>';
        $out[] = '</rss>';
        return implode("\n", $out) . "\n";
    }

    // 2026-11-23 → 2026年11月23日
    private static function dateLabel(string $date): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        return "{$y}年{$m}月{$d}日";
    }

    // Text and attribute values in HTML: & < > " and ' as character references.
    private static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    // Text and attribute values of the source format: & < > and " as character references.
    private static function text(string $s): string
    {
        return str_replace(['&', '<', '>', '"'], ['&amp;', '&lt;', '&gt;', '&quot;'], $s);
    }
}
