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
    /**
     * How many posts a page of a list shows (blog.md §14): the contents page and the pages of categories
     * and tags. WordPress's own default, so that a blog taken from one keeps the addresses of its lists' pages.
     */
    public const PER_PAGE = 10;
    /** The folder of a list's pages after its first, in the list's own folder: page/<n>/ (as WordPress). */
    public const PAGES = 'page';

    /**
     * The blog's own words, in the site's main language (rendering.md §7.22): Japanese, and English for a
     * site whose main language is English (i18n.md §1). A page, its posts on either side and the lists'
     * pages say where they go in words; the arrows beside them are for the eye only (aria-hidden).
     */
    private const WORDS = [
        'ja' => [
            'page' => '（%d ページ目）', 'pageOf' => '%d / %d ページ', 'listPages' => '記事の一覧のページ', 'older' => '古い記事', 'newer' => '新しい記事',
            'pager' => '前後の記事', 'prev' => '前の記事', 'next' => '次の記事', 'back' => '記事の一覧へ', 'empty' => 'まだ記事はありません。',
            'feed' => 'RSS フィード（新しい記事の知らせを受け取る）',
            'feedAbout' => 'これは、新しい記事の知らせを受け取るための RSS フィードです。このページのアドレスを、RSS リーダー（新着記事を読むアプリ）に登録してください。',
            'categories' => 'カテゴリー', 'tags' => 'タグ', 'category' => 'カテゴリー', 'tag' => 'タグ', 'colon' => '：',
        ],
        'en' => [
            'page' => ' (page %d)', 'pageOf' => 'Page %d of %d', 'listPages' => 'Pages of the posts', 'older' => 'Older posts', 'newer' => 'Newer posts',
            'pager' => 'Previous and next posts', 'prev' => 'Previous post', 'next' => 'Next post', 'back' => 'All posts', 'empty' => 'No posts yet.',
            'feed' => 'RSS feed (news of new posts)',
            'feedAbout' => 'This is an RSS feed, for getting news of new posts. Add the address of this page to an RSS reader (an app that shows new posts).',
            'categories' => 'Categories', 'tags' => 'Tags', 'category' => 'Category', 'tag' => 'Tag', 'colon' => ': ',
        ],
    ];
    private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    /** The site's main language (withLang): what the blog's pages say they are in, and its words' */
    private string $lang = 'ja';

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

    /** The blog of a site whose main language is $lang (i18n.md §1): Japanese unless it is English. */
    public function withLang(string $lang): self
    {
        $blog = clone $this;
        $blog->lang = self::langOf($lang);
        return $blog;
    }

    /** The language the blog's pages are written in. */
    public function lang(): string
    {
        return $this->lang;
    }

    private static function langOf(string $lang): string
    {
        return isset(self::WORDS[$lang]) ? $lang : 'ja';
    }

    /** One of the blog's words in $lang. */
    private static function w(string $lang, string $key): string
    {
        return self::WORDS[self::langOf($lang)][$key];
    }

    // The way back (‹ words) and the way on (words ›): the arrows for the eye only (rendering.md §7.22).
    // The space goes with the arrow, unbreakable: in a link laid out as a flex box (the way back), the
    // arrow and the words are two items, and a plain space between them would be dropped.
    private static function back(string $words): string
    {
        return '<span aria-hidden="true">‹&nbsp;</span>' . $words;
    }

    private static function on(string $words): string
    {
        return $words . '<span aria-hidden="true">&nbsp;›</span>';
    }

    /**
     * The title of the page of a category or tag: what it is, its name and which page, in the blog's
     * language; the name after it in <title> is Site::titledHead's (rendering.md §5.2).
     */
    public function termPageTitle(string $kind, string $name, int $n): string
    {
        return self::pageTitle(self::w($this->lang, $kind === 'tag' ? 'tag' : 'category') . self::w($this->lang, 'colon') . $name, $n, $this->lang);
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
     * @param bool $paged whether the list is in pages (blog.md §14): the first PER_PAGE posts here and the way to the others; else all of them, as before
     * @param string $name the name after its title in <title> (a site's, rendering.md §5.2); "": its title alone, as a blog alone's
     * @return array<string, string|null> null removes the file
     */
    public function files(array $posts, ?Document $header = null, ?Document $footer = null, array $more = [], array $scripts = [], array $categories = [], ?Renderer $renderer = null, bool $paged = false, string $name = ''): array
    {
        $head = Site::titledHead($this->contentsHead($more), $this->title, $name);
        // In a site (site.md §9) the contents page carries the site's header and footer, made for it.
        $html = ($renderer ?? $this->renderer)->renderPage($this->format->parse($this->contentsSource()), $this->title, $this->lang, 'style.css', false, $head, $header, $footer, $scripts);
        $pages = $paged ? self::pageCount(count($posts)) : 1;
        $list = $pages > 1 ? self::pageOf($posts, 1) : $posts;
        return ['index.html' => self::insertIntoMain($html, '', $this->contentsList($list, '', $categories, null, false, self::listPagerBox(1, $pages, '', $this->lang))), 'feed.xml' => $this->feed($posts)];
    }

    /**
     * Page $n (2 and after) of the contents (blog.md §14), $up below the blog's folder ("../../" for
     * page/<n>/): the heading of the first, the way back to it, its posts and the way to the others.
     *
     * @param list<array{id: string, title: string, date: string, description?: string, image?: string|null}> $posts all the published posts, newest first, their pictures as seen from this page
     * @param list<array{id: int, name: string, href: string}> $categories as files() takes them
     * @param array<string, mixed> $head
     * @param array<string, mixed> $scripts
     * @param string $name as files() takes it
     */
    public function contentsPage(int $n, array $posts, string $up, array $categories, ?Document $header, ?Document $footer, array $head, array $scripts = [], ?Renderer $renderer = null, string $name = ''): string
    {
        $title = self::pageTitle($this->title, $n, $this->lang);
        $html = ($renderer ?? $this->renderer)->renderPage($this->format->parse($this->contentsSource()), $title, $this->lang, $up . 'style.css', false, Site::titledHead($head, $title, $name), $header, $footer, $scripts);
        return self::insertIntoMain($html, $this->crumb($up), $this->contentsList(self::pageOf($posts, $n), $up, $categories, null, false, self::listPagerBox($n, self::pageCount(count($posts)), '', $this->lang)));
    }

    /** How many pages a list of $count posts takes (blog.md §14): one at least, which says there are none yet. */
    public static function pageCount(int $count): int
    {
        return max(1, intdiv($count + self::PER_PAGE - 1, self::PER_PAGE));
    }

    /**
     * The posts on page $n of a list.
     *
     * @template T
     * @param list<T> $posts
     * @return list<T>
     */
    public static function pageOf(array $posts, int $n): array
    {
        return array_slice($posts, ($n - 1) * self::PER_PAGE, self::PER_PAGE);
    }

    /** Where page $n of a list is, from the list's own folder: "" for the first, page/<n>/ after it. */
    public static function pageAddress(int $n): string
    {
        return $n <= 1 ? '' : self::PAGES . '/' . $n . '/';
    }

    /** The title of page $n of a list called $title: as it is on the first, with which page it is after it. */
    public static function pageTitle(string $title, int $n, string $lang = 'ja'): string
    {
        return $n <= 1 ? $title : $title . sprintf(self::w($lang, 'page'), $n);
    }

    /**
     * The way from page $n of a list of $pages to the pages beside it (blog.md §14), as the lines inside
     * a box one step in from $indent: the older posts (the next page) on the left and the newer (the
     * page before) on the right, as the posts on either side of a post; each says which page it opens.
     * Null with one page, so a list of PER_PAGE posts or fewer is as it was.
     */
    public static function listPagerBox(int $n, int $pages, string $indent, string $lang = 'ja'): ?string
    {
        if ($pages <= 1) {
            return null;
        }
        // From the first page, the others are in page/<k>/; from page/<n>/, the first is two folders up.
        $root = $n <= 1 ? '' : '../../';
        $link = static fn (int $k, string $class, string $rel, string $label): string => $indent . '    <a class="wge-post-pager-link ' . $class . '" href="' . self::h($k <= 1 ? $root : $root . self::pageAddress($k)) . '" rel="' . $rel . '">'
            . '<span class="wge-post-pager-label">' . $label . '</span><span class="wge-post-pager-title">' . sprintf(self::w($lang, 'pageOf'), $k, $pages) . "</span></a>\n";
        return $indent . '  <nav class="wge-post-pager wge-posts-pager" aria-label="' . self::w($lang, 'listPages') . "\">\n"
            . ($n < $pages ? $link($n + 1, 'wge-post-older', 'next', self::back(self::w($lang, 'older'))) : '')
            . ($n > 1 ? $link($n - 1, 'wge-post-newer', 'prev', self::on(self::w($lang, 'newer'))) : '')
            . $indent . "  </nav>\n";
    }

    /** The way back to the contents above a page of a category or tag, or above the contents' pages after the first. */
    private function crumb(string $up): string
    {
        return "<div class=\"wge-archive-head\">\n  <div>\n    <p class=\"wge-post-crumb\"><a href=\"" . self::h($up) . '">' . self::back(self::h($this->title)) . "</a></p>\n  </div>\n</div>\n";
    }

    /**
     * The head of the contents page: for search engines and sharing where the site has an address, and $more;
     * and the blog's feed, $up below the blog's folder ("../../" for its pages after the first).
     */
    public function contentsHead(array $more = [], string $up = ''): array
    {
        return $this->feedHead($up) + ($this->noindex ? ['robots' => 'noindex'] : []) + ($this->siteUrl === null ? [] : ['url' => rtrim($this->siteUrl, '/') . '/', 'type' => 'website', 'siteName' => $this->title]) + $more;
    }

    /** Whether the blog has its feed (feed.xml): where the site has an address and is for search engines. */
    public function hasFeed(): bool
    {
        return $this->siteUrl !== null && !$this->noindex;
    }

    /**
     * For the head of the blog's pages (the lists of posts and each post), $up below the blog's folder: where
     * its feed is, so that a feed reader given the page's address finds it (blog.md §17). Empty without a feed.
     *
     * @return array{feed?: array{title: string, href: string}}
     */
    public function feedHead(string $up): array
    {
        return $this->hasFeed() && $this->title !== '' ? ['feed' => ['title' => $this->title, 'href' => $up . 'feed.xml']] : [];
    }

    /** The style.css of the blog's folder: $sheet, the site's, after the feed's own rules where there is a feed (blog.md §17). */
    public function stylesheet(string $sheet): string
    {
        return ($this->hasFeed() ? $this->feedRules() : '') . $sheet;
    }

    /**
     * How a browser shows the feed when a person opens it (blog.md §17): without a style of its own it
     * shows the XML's tags under a warning, which looks broken. No page has these elements, so the rules
     * change nothing else. What the feed is for is said in the blog's language. XSLT would do more (links
     * that open), but browsers are taking it away. A phone lays an XML document out as a wide page and
     * shrinks it, so the letters there are sized by the screen's width.
     */
    private function feedRules(): string
    {
        $about = self::w($this->lang, 'feedAbout');
        return <<<CSS
            /* The blog's feed (feed.xml) as a browser shows it. */
            rss { display: block; max-width: var(--wge-width-narrow); margin-inline: auto; padding: var(--wge-space-lg) var(--wge-space-md); color: var(--wge-color-text); background: var(--wge-color-background); font-family: var(--wge-font-body); font-size: var(--wge-font-size-md); line-height: 1.7; overflow-wrap: anywhere; -webkit-text-size-adjust: 100%; text-size-adjust: 100%; }
            rss > channel, rss item { display: block; }
            rss > channel::before { content: "{$about}"; display: block; margin-block-end: var(--wge-space-lg); padding: var(--wge-space-md); background: var(--wge-color-subtle); border-radius: var(--wge-radius); }
            rss > channel > title { display: block; font-size: 1.5em; font-weight: 700; line-height: 1.4; }
            rss > channel > description, rss guid { display: none; }
            rss item { margin-block-start: var(--wge-space-md); padding-block-start: var(--wge-space-md); border-block-start: 1px solid var(--wge-color-border, var(--wge-color-subtle)); }
            rss item > title { display: block; font-weight: 700; }
            rss item > description { display: block; }
            rss link, rss pubDate { display: block; font-size: var(--wge-font-size-sm); }
            @media (max-device-width: 600px) { rss { font-size: 4.2vw; } }

            CSS;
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
    public static function dateBox(string $date, string $indent, string $lang = 'ja'): string
    {
        return $indent . '  ' . self::time('wge-post-date', $date, $lang) . "\n";
    }

    /**
     * The post's categories or tags (PostTerms), as links ({name, href}); null with none.
     *
     * @param list<array{name: string, href: string}> $terms
     */
    public static function termsBox(string $kind, array $terms, string $indent, string $lang = 'ja'): ?string
    {
        if ($terms === []) {
            return null;
        }
        [$class, $label] = $kind === 'tags' ? ['wge-post-tags', self::w($lang, 'tags')] : ['wge-post-categories', self::w($lang, 'categories')];
        $out = $indent . '  <ul class="' . $class . '" aria-label="' . $label . "\">\n";
        foreach ($terms as $t) {
            $out .= $indent . '    <li><a href="' . self::h($t['href']) . '">' . self::h($t['name']) . "</a></li>\n";
        }
        return $out . $indent . "  </ul>\n";
    }

    /** The posts on either side (PostPager), older first; null with neither. */
    public static function pagerBox(?array $newer, ?array $older, string $toBlog, string $indent, string $lang = 'ja'): ?string
    {
        if ($newer === null && $older === null) {
            return null;
        }
        $link = static fn (array $post, string $class, string $rel, string $label): string => $indent . '    <a class="wge-post-pager-link ' . $class . '" href="' . self::h($toBlog . $post['id']) . '/" rel="' . $rel . '">'
            . '<span class="wge-post-pager-label">' . $label . '</span><span class="wge-post-pager-title">' . self::h($post['title']) . "</span></a>\n";
        return $indent . '  <nav class="wge-post-pager" aria-label="' . self::w($lang, 'pager') . "\">\n"
            . ($older !== null ? $link($older, 'wge-post-older', 'prev', self::back(self::w($lang, 'prev'))) : '')
            . ($newer !== null ? $link($newer, 'wge-post-newer', 'next', self::on(self::w($lang, 'next'))) : '')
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
        return $in . '<p class="wge-text wge-size-sm wge-tone-muted">' . self::h(self::w($this->lang, $term['kind'] === 'tag' ? 'tag' : 'category')) . "</p>\n"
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
    public static function postsBox(array $posts, string $toBlog, array $props, string $indent, string $lang = 'ja'): string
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
            return $in . '<div class="' . implode(' ', $classes) . "\">\n" . $in . '  <p class="wge-posts-empty">' . self::w($lang, 'empty') . "</p>\n" . $in . "</div>\n";
        }
        $lines = ['<div class="' . implode(' ', $classes) . '">', '  <ol class="wge-posts-list">'];
        foreach ($posts as $post) {
            $lines[] = '    <li class="wge-posts-item">';
            $lines[] = '      <div class="wge-posts-body">';
            $lines[] = '        ' . self::time('wge-posts-date', $post['date'], $lang);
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
    public static function termListBox(string $kind, array $terms, string $toBlog, ?int $current, string $indent, string $lang = 'ja'): ?string
    {
        if ($terms === []) {
            return null;
        }
        $out = $indent . '  <ul class="wge-posts-categories-list" aria-label="' . self::w($lang, $kind === 'tags' ? 'tags' : 'categories') . "\">\n";
        foreach ($terms as $t) {
            $out .= $indent . '    <li><a href="' . self::h($toBlog . $t['href']) . '"' . ($t['id'] === $current ? ' aria-current="page"' : '') . '>' . self::h($t['name']) . "</a></li>\n";
        }
        return $out . $indent . "  </ul>\n";
    }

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
     * @param int $n which of its pages this is (blog.md §14): its posts, its title and the way to the others; 0, all of them on one, as before
     * @param string|null $siteName the name after its title in <title> (a site's, rendering.md §5.2); null: the blog's
     */
    public function archive(string $kind, int $id, string $name, string $description, array $posts, string $up, array $categories, ?Document $header, ?Document $footer, array $head, array $scripts = [], ?Renderer $renderer = null, int $n = 0, ?string $siteName = null): string
    {
        // What each kind is called on its pages (taxonomy.md §5), in the blog's language.
        $words = self::w($this->lang, $kind === 'tag' ? 'tag' : 'category');
        $source = "<Section background=\"subtle\" padding=\"md\" width=\"narrow\">\n  <Stack>\n    <Text size=\"sm\" tone=\"muted\">" . self::text($words) . "</Text>\n    <Heading level=\"1\">" . self::text($name) . "</Heading>\n"
            . ($description !== '' ? '    <Text>' . self::text($description) . "</Text>\n" : '') . "  </Stack>\n</Section>\n";
        // Its own title for og:title; the name after it in <title> only (before 2026-12-12, in both).
        $title = $this->termPageTitle($kind, $name, $n);
        $html = ($renderer ?? $this->renderer)->renderPage($this->format->parse($source), $title, $this->lang, $up . 'style.css', false, Site::titledHead($head, $title, $siteName ?? $this->title), $header, $footer, $scripts);
        $pager = $n > 0 ? self::listPagerBox($n, self::pageCount(count($posts)), '', $this->lang) : null;
        return self::insertIntoMain($html, $this->crumb($up), $this->contentsList($n > 0 ? self::pageOf($posts, $n) : $posts, $up, $categories, $kind === 'category' ? $id : null, true, $pager));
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
     * @param string|null $pager the way to the list's other pages under its posts (listPagerBox); null: none, as before
     */
    public function contentsList(array $posts, string $up = '', array $categories = [], ?int $current = null, bool $archive = false, ?string $pager = null): string
    {
        if ($posts === []) {
            return "<div class=\"wge-posts\">\n  <p class=\"wge-posts-empty\">" . self::w($this->lang, 'empty') . "</p>\n</div>\n";
        }
        $lines = ['<div class="wge-posts">', '  <ol class="wge-posts-list">'];
        foreach ($posts as $post) {
            $lines[] = '    <li class="wge-posts-item">';
            $lines[] = '      <div class="wge-posts-body">';
            $lines[] = '        ' . self::time('wge-posts-date', $post['date'], $this->lang);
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
        if ($pager !== null) {
            $lines[] = rtrim($pager, "\n");
        }
        if ($categories !== []) {
            $lines[] = '  <nav class="wge-posts-categories" aria-label="' . self::w($this->lang, 'categories') . '">';
            $lines[] = '    <h2 class="wge-posts-categories-title">' . self::w($this->lang, 'categories') . '</h2>';
            $lines[] = '    <ul class="wge-posts-categories-list">';
            foreach ($categories as $c) {
                $lines[] = '      <li><a href="' . self::h($up . $c['href']) . '"' . ($c['id'] === $current ? ' aria-current="page"' : '') . '>' . self::h($c['name']) . '</a></li>';
            }
            $lines[] = '    </ul>';
            $lines[] = '  </nav>';
        }
        if ($archive) {
            $lines[] = '  <p class="wge-posts-back"><a class="wge-post-back" href="' . self::h($up) . '">' . self::back(self::w($this->lang, 'back')) . '</a></p>';
        } elseif ($this->siteUrl !== null && !$this->noindex) {
            $lines[] = '  <p class="wge-posts-feed"><a href="' . self::h($up . 'feed.xml') . '">' . self::w($this->lang, 'feed') . '</a></p>';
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
        $w = fn (string $key): string => self::w($this->lang, $key);
        $head = "<div class=\"wge-post-head\">\n  <div>\n    <p class=\"wge-post-crumb\"><a href=\"../\">" . self::back(self::h($this->title)) . "</a></p>\n    "
            . ($title === null ? '' : '<h1 class="wge-heading">' . self::h($title) . "</h1>\n    ")
            . self::time('wge-post-date', $date, $this->lang) . "\n" . self::termList('wge-post-categories', $w('categories'), $terms['categories'] ?? []) . "  </div>\n</div>\n";
        $tags = self::termList('wge-post-tags', $w('tags'), $terms['tags'] ?? []);
        $back = '<a class="wge-post-back" href="../">' . self::back($w('back')) . '</a>';
        if ($newer === null && $older === null) {
            $foot = $tags === ''
                ? "<div class=\"wge-post-foot\">\n  <div>" . $back . "</div>\n</div>\n"
                : "<div class=\"wge-post-foot\">\n  <div>\n" . $tags . '    ' . $back . "\n  </div>\n</div>\n";
            return self::insertIntoMain($page, $head, $foot);
        }
        // Older first (on the left), as one reads back in time; each link names the post it opens.
        $link = static fn (array $post, string $class, string $rel, string $label): string => '      <a class="wge-post-pager-link ' . $class . '" href="../' . self::h($post['id']) . '/" rel="' . $rel . '">'
            . '<span class="wge-post-pager-label">' . $label . '</span><span class="wge-post-pager-title">' . self::h($post['title']) . "</span></a>\n";
        $foot = "<div class=\"wge-post-foot\">\n  <div>\n" . $tags . '    <nav class="wge-post-pager" aria-label="' . $w('pager') . "\">\n"
            . ($older !== null ? $link($older, 'wge-post-older', 'prev', self::back($w('prev'))) : '')
            . ($newer !== null ? $link($newer, 'wge-post-newer', 'next', self::on($w('next'))) : '')
            . "    </nav>\n    " . $back . "\n  </div>\n</div>\n";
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

    private static function time(string $class, string $date, string $lang = 'ja'): string
    {
        return '<time class="' . $class . '" datetime="' . self::h($date) . '">' . self::h(self::dateLabel($date, $lang)) . '</time>';
    }

    /** @param list<array{id: string, title: string, date: string, description?: string}> $posts */
    public function feed(array $posts): ?string
    {
        if ($this->siteUrl === null || $this->noindex) {
            return null;
        }
        $base = rtrim($this->siteUrl, '/') . '/';
        $x = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        // Its look for a person who opens it (feedRules, in the style.css beside it); a feed reader passes it
        // over. Named by what the rules are, so that a browser never shows it with a style.css kept from before them.
        $style = 'style.css?v=' . substr(hash('sha256', $this->feedRules()), 0, 16);
        $out = ['<?xml version="1.0" encoding="UTF-8"?>', '<?xml-stylesheet type="text/css" href="' . $style . '"?>', '<rss version="2.0">', '<channel>', '<title>' . $x($this->title) . '</title>', '<link>' . $x($base) . '</link>', '<description>' . $x($this->title) . '</description>'];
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

    // 2026-11-23 → 2026年11月23日; in English, November 23, 2026.
    private static function dateLabel(string $date, string $lang = 'ja'): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', $date) + [0, 0, 0]);
        if (self::langOf($lang) === 'en' && $m >= 1 && $m <= 12) {
            return self::MONTHS[$m - 1] . " {$d}, {$y}";
        }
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
