<?php
// Contact forms on the published site (docs/design/forms.md). The pages stay static files (R6): a
// form posts to the editor's own address (POST /api/forms/<page>/<form>, a way in that anyone may
// use, Standalone::FORM_POST), which takes only the fields the published version of that form
// declares, keeps the message in SQLite, and answers 303 with one of the site's own static pages
// ("sent", or why it was not). No script, no cookie: a plain HTML form works without JavaScript.
// The editor lists the messages to those who publish (GET /api/inquiries…), and, when admins turn
// it on, people are told by e-mail that one came (FormNotices.php, mail.md): after it is kept, never
// instead. Only the server on its own builds this, with the site's address; behind a front there is
// none, and forms say they cannot be sent (rendering.md §7.15).

declare(strict_types=1);

namespace WebGenEngine\Server;

require_once __DIR__ . '/Words.php';

use PDO;
use WebGenEngine\Source\Node;
use WebGenEngine\Source\RenderError;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceError;
use WebGenEngine\Source\SourceFormat;

final class Forms
{
    /** A form's name and a field's, as the schema's "ident" (SourceFormat::IDENT). */
    public const NAME = '[a-z][a-z0-9]*(?:-[a-z0-9]+)*';
    /**
     * A request's body at most (bytes). A form may take MAX_TOTAL characters (publishProblem), and a
     * browser sends a character in 9 bytes at most (%E3%81%82): 90,000, and room for the names. So
     * what a browser lets one type is never refused for its size.
     */
    public const MAX_BODY = 131_072;
    /** Messages deleted at once by their numbers, at most (the list shows them all). */
    public const MAX_DELETE = 2000;
    /** All the values of one message together, in characters: what a form's fields may take together. */
    public const MAX_TOTAL = 10_000;
    /** Addresses (http://, https://, www.) in one message at most: more is how advertising robots write. */
    public const MAX_LINKS = 3;
    /** Forms on a page, and fields in a form, at most (forms.md §2). */
    public const MAX_FORMS = 5;
    public const MAX_FIELDS = 30;
    /** A field's choices at most (the schema's "options" of Field: max) */
    public const MAX_CHOICES = 30;
    /** The kinds of field that offer choices (their "options") */
    public const CHOOSING = ['select', 'radio', 'checkboxes'];
    /** Where the pages a form answers with are written, in the site: WebGenEngine's own folder. */
    public const DIR = '_wge/forms/';
    /** The pages the answer goes to: "sent", and each reason a message was not taken. */
    public const RESULTS = ['sent', 'error-invalid', 'error-links', 'error-busy', 'error-changed', 'error-refused'];

    /**
     * How many messages are taken (forms.md §4): by one form and by all of them in a window, and
     * how many are kept at most. Past either, new messages are refused; old ones are never pushed out.
     */
    private const LIMITS = ['form' => 20, 'all' => 60, 'windowMs' => 600_000, 'kept' => 2_000];

    /** The words of the pages a form answers with (forms.md §5), in Japanese and English. */
    private const PAGES = [
        'ja' => [
            'top' => 'トップページへ',
            'back' => 'ブラウザの「戻る」で入力の画面に戻れます。入力した内容は、多くのブラウザで残っています。',
            'sent' => ['送信しました', 'お問い合わせを受け付けました。ありがとうございました。'],
            'error-invalid' => ['送信できませんでした', '入力した内容に、受け付けられないものがありました（必須の欄が空、メールアドレスの形、長さ、選択肢など）。確認してから、もう一度送信してください。'],
            'error-links' => ['送信できませんでした', 'URL（http:// など）が多すぎます。' . self::MAX_LINKS . ' つまでにして、もう一度送信してください。'],
            'error-busy' => ['送信できませんでした', 'いまは送信が集中しているため、受け付けを停止しています。しばらく（10 分ほど）待ってから、もう一度送信してください。'],
            'error-changed' => ['送信できませんでした', 'このフォームは変更されたか、削除されました。お手数ですが、フォームのページを開き直してから送信してください。'],
            'error-refused' => ['送信できませんでした', 'この方法での送信は受け付けていません。サイトのページのフォームから送信してください。'],
        ],
        'en' => [
            'top' => 'Back to the top page',
            'back' => 'Use your browser\'s Back button to return to the form. Most browsers keep what you typed.',
            'sent' => ['Sent', 'Thank you. We have received your message.'],
            'error-invalid' => ['Not sent', 'Something you entered could not be accepted (a required field left empty, the form of an e-mail address, a length, a choice). Please check it and send it again.'],
            'error-links' => ['Not sent', 'There are too many addresses (http:// and the like). Please keep to ' . self::MAX_LINKS . ' and send it again.'],
            'error-busy' => ['Not sent', 'We are not taking messages for a while, as there have been many. Please wait about 10 minutes and send it again.'],
            'error-changed' => ['Not sent', 'This form has changed or is no longer there. Please open the form\'s page again and send it from there.'],
            'error-refused' => ['Not sent', 'Messages are taken only from the forms on this site\'s pages.'],
        ],
    ];

    /** Why a page with a form is not published (forms.md §2), in the editor's words (words/<language>/forms.json). */
    private const PROBLEMS = [
        'form-in-part' => 'forms.problem.in-part',
        'too-many-forms' => 'forms.problem.too-many-forms',
        'form-name-twice' => 'forms.problem.form-name-twice',
        'no-fields' => 'forms.problem.no-fields',
        'too-many-fields' => 'forms.problem.too-many-fields',
        'no-submit' => 'forms.problem.no-submit',
        'field-name-twice' => 'forms.problem.field-name-twice',
        'no-label' => 'forms.problem.no-label',
        'no-choices' => 'forms.problem.no-choices',
        'bad-range' => 'forms.problem.bad-range',
        'too-long' => 'forms.problem.too-long',
    ];
    /** The most each of them says. */
    private const MOST = ['too-many-forms' => self::MAX_FORMS, 'too-many-fields' => self::MAX_FIELDS, 'too-long' => self::MAX_TOTAL];

    /** @var array{form: int, all: int, windowMs: int, kept: int} */
    private readonly array $limits;
    /** @var list<string> the origins a form may be sent from: the site's and the editor's (and the site's top's, $origins) */
    private readonly array $from;
    /** @var \Closure(): int */
    private readonly \Closure $now;

    /**
     * @param string $endpoint the editor's origin and folder, such as https://cms.example.com or https://example.com/cms
     * @param list<string> $origins the editor's origins (Standalone::origins), and the site's top's where
     *        the site is an edition seen at an address of its own (SiteAdmin::open's $siteTop): the
     *        origins besides the site's a form may be sent from
     * @param list<string>|null $langs the site's languages, the main one first (i18n.md §1); null for Japanese alone
     * @param FormNotices|null $notices the e-mail notices (mail.md §4); null: none
     */
    public function __construct(
        private readonly PDO $db,
        private readonly SourceFormat $format,
        private readonly Renderer $renderer,
        private readonly string $siteDir,
        private readonly string $siteUrl,
        private readonly string $endpoint,
        array $origins,
        private readonly ?array $langs = null,
        ?\Closure $now = null,
        array $limits = [],
        private readonly ?FormNotices $notices = null,
        /** Google Analytics' measurement ID (docs/design/analytics.md): the result pages load it too; null: none, as before */
        private readonly ?string $analytics = null,
        /** The site's rules for its forms (FormRules.php, docs/design/rules.md); null: none, as before */
        private readonly ?FormRules $rules = null,
        /** Google Tag Manager's container ID (docs/design/tag-manager.md): the result pages load it too; null: none, as before */
        private readonly ?string $tagManager = null,
        /** The site's name in a language (Site::nameIn; a blog alone's, its name): the result pages' titles end with it (rendering.md §5.2); null: none, as before */
        private readonly ?\Closure $nameIn = null,
        /** The site's time zone: the times the CSV of the messages says (forms.md §7.2) */
        private readonly string $timeZone = 'Asia/Tokyo',
        /** WGE's data folder: the CSV's temporary file is made there (forms.md §7.2); null: the system's temporary folder */
        private readonly ?string $dataDir = null,
    ) {
        $site = Standalone::originOf($siteUrl);
        if ($site === null || preg_match('#^https?://[^\s"<>]+$#D', $siteUrl) !== 1) {
            throw new \InvalidArgumentException('the site\'s address must be an http(s) address');
        }
        $this->from = array_values(array_unique([$site, ...$origins]));
        $this->limits = $limits + self::LIMITS;
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /**
     * Whether a published page (a header or footer too) has a form: the site's style.css then has the
     * forms' rules (Renderer::withFormStyles). A comment that writes "<Form" counts too: a rule more.
     */
    public static function anyPublished(PDO $db): bool
    {
        return $db->query("SELECT 1 FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published
            WHERE p.id NOT IN (SELECT id FROM deleted_pages) AND instr(v.source, '<Form') > 0 LIMIT 1")->fetchColumn() !== false;
    }

    /**
     * The forms the published site can send now, by name (FormRules: what a rule may name): the pages
     * each is on, and its fields as each page has them (a name twice where two pages differ). Not a
     * header's or footer's, whose forms never send; nor a page in the bin.
     *
     * @return array<string, array{pages: list<array{id: string, title: string}>, fields: list<array{name: string, label: string, type: string, options?: list<string>}>}>
     */
    public function publishedForms(): array
    {
        $rows = $this->db->query("SELECT p.id, v.source, t.title FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published LEFT JOIN page_meta t ON t.id = p.id
            WHERE p.id NOT IN (SELECT id FROM deleted_pages) AND instr(v.source, '<Form') > 0 ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $page = (string) $r['id'];
            if (str_starts_with($page, Site::PART_PREFIX)) {
                continue;
            }
            try {
                $doc = $this->format->parse((string) $r['source']);
            } catch (SourceError) {
                continue;
            }
            foreach (self::all($doc, 'Form') as $form) {
                $name = (string) $form->props['name'];
                $out[$name]['pages'][] = ['id' => $page, 'title' => $r['title'] !== null ? (string) $r['title'] : ($page === 'top' ? 'トップページ' : $page)];
                $out[$name]['fields'] ??= [];
                foreach (self::all($form, 'Field') as $f) {
                    $field = ['name' => (string) $f->props['name'], 'label' => (string) $f->props['label'], 'type' => (string) $f->props['type']];
                    if (in_array($f->props['type'], self::CHOOSING, true)) {
                        $field['options'] = explode('|', (string) ($f->props['options'] ?? ''));
                    }
                    if (!in_array($field, $out[$name]['fields'], true)) {
                        $out[$name]['fields'][] = $field;
                    }
                }
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /** Where a page's form sends (Renderer::withFormAction): this editor's way in for forms. */
    public function actionFor(string $pageId, array $props): ?string
    {
        $name = $props['name'] ?? null;
        return is_string($name) && preg_match('#^' . self::NAME . '$#D', $name) === 1 ? $this->endpoint . '/api/forms/' . $pageId . '/' . $name : null;
    }

    // ------------------------------------------------------------ publishing (forms.md §2)

    /**
     * Why the draft at $revision of $pageId may not be published with its forms, or null: forms and
     * fields with names of their own (the address and the ids are made from them), something to send
     * and a button to send it with, a label for every field, choices for every select field; and
     * none in the header or footer, whose forms would be in every page. A revision that is not the
     * draft's is left to Api, which refuses it.
     *
     * @return array{reason: string, problem: string, message: string, form?: string, field?: string}|null
     */
    public function publishProblem(string $pageId, mixed $revision): ?array
    {
        $q = $this->db->prepare('SELECT draft_source, draft_revision FROM pages WHERE id = ?');
        $q->execute([$pageId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !is_int($revision) || (int) $row['draft_revision'] !== $revision || !str_contains((string) $row['draft_source'], '<Form')) {
            return null;
        }
        try {
            $doc = $this->format->parse((string) $row['draft_source']);
        } catch (SourceError) {
            return null;
        }
        $forms = self::all($doc, 'Form');
        if ($forms === []) {
            return null;
        }
        if (str_starts_with($pageId, Site::PART_PREFIX)) {
            return self::problem('form-in-part');
        }
        if (count($forms) > self::MAX_FORMS) {
            return self::problem('too-many-forms');
        }
        $seen = [];
        foreach ($forms as $form) {
            $name = $form->props['name'];
            if (isset($seen[$name])) {
                return self::problem('form-name-twice', $name);
            }
            $seen[$name] = true;
            $fields = self::all($form, 'Field');
            if ($fields === []) {
                return self::problem('no-fields', $name);
            }
            if (count($fields) > self::MAX_FIELDS) {
                return self::problem('too-many-fields', $name);
            }
            if (self::all($form, 'Submit') === []) {
                return self::problem('no-submit', $name);
            }
            $names = [];
            foreach ($fields as $f) {
                $field = $f->props['name'];
                if (isset($names[$field])) {
                    return self::problem('field-name-twice', $name, $field);
                }
                $names[$field] = true;
                if (self::strip($f->props['label']) === '') {
                    return self::problem('no-label', $name, $field);
                }
                if (in_array($f->props['type'], self::CHOOSING, true) && ($f->props['options'] ?? '') === '') {
                    return self::problem('no-choices', $name, $field);
                }
                // A date's first and last day, a number's least, most and step, written as the field takes them (§2.3).
                if (!self::rangeWritten($f->props)) {
                    return self::problem('bad-range', $name, $field);
                }
            }
            // What the browser lets one type in all the fields stays within what is taken (MAX_TOTAL).
            $most = 0;
            foreach ($fields as $f) {
                $lengths = in_array($f->props['type'], self::CHOOSING, true) ? array_map(static fn (string $c): int => mb_strlen($c, 'UTF-8'), explode('|', $f->props['options'])) : [];
                $most += match ($f->props['type']) {
                    'select', 'radio' => max($lengths),
                    // Every choice, one to a line.
                    'checkboxes' => array_sum($lengths) + count($lengths) - 1,
                    'checkbox' => 2,
                    // A number box (a range written, §2.3) has no maxlength: what the server takes.
                    'number' => self::ranged($f->props) ? self::RANGE_LENGTH : (int) $this->renderer->formMaxLength('number'),
                    default => (int) $this->renderer->formMaxLength($f->props['type']),
                };
            }
            if ($most > self::MAX_TOTAL) {
                return self::problem('too-long', $name);
            }
        }
        return null;
    }

    private static function problem(string $problem, ?string $form = null, ?string $field = null): array
    {
        return ['reason' => 'form-invalid', 'problem' => $problem, 'message' => Words::say(self::PROBLEMS[$problem], ['form' => $form ?? '', 'field' => $field ?? '', 'max' => self::MOST[$problem] ?? ''])]
            + ($form !== null ? ['form' => $form] : []) + ($field !== null ? ['field' => $field] : []);
    }

    /** @return list<Node> $type nodes in $node and below, in the order the page has them */
    private static function all(Node $node, string $type): array
    {
        $found = $node->type === $type ? [$node] : [];
        foreach ($node->children ?? [] as $child) {
            array_push($found, ...self::all($child, $type));
        }
        return $found;
    }

    // ------------------------------------------------------------ taking a message (forms.md §3, §4)

    /**
     * A message sent by a form on the site: where the answer goes (303). The form's own static page
     * says it was sent, or why it was not; a message a robot filled the hidden field of is dropped
     * and answered as sent. Nothing of what was typed goes to a log.
     *
     * @param array<string, string> $headers lower-case names
     */
    public function receive(string $pageId, string $formName, string $body, array $headers): string
    {
        $lang = 'ja';
        try {
            $lang = $this->langOf($pageId);
            return $this->take($pageId, $formName, $body, $headers, $lang);
        } catch (\Throwable) {
            // The database busy or the disk full: the visitor gets the page that says to try later,
            // and the log a fixed line only (what was typed is not written anywhere, forms.md §3.3).
            error_log('wge: a contact form could not take a message (the database or the disk)');
            return $this->resultUrl('error-busy', $lang);
        }
    }

    private function take(string $pageId, string $formName, string $body, array $headers, string $lang): string
    {
        // As a browser's form sends it, from the site's pages (or the editor's), not too big.
        if (!str_starts_with(strtolower($headers['content-type'] ?? ''), 'application/x-www-form-urlencoded') || strlen($body) > self::MAX_BODY || !$this->fromSite($headers)) {
            return $this->resultUrl('error-refused', $lang);
        }
        $input = self::pairs($body);
        if ($input === null) {
            return $this->resultUrl('error-invalid', $lang);
        }
        $trap = $this->renderer->formTrap();
        if (count($input[$trap] ?? []) > 1) {
            return $this->resultUrl('error-invalid', $lang);
        }
        $form = $this->publishedForm($pageId, $formName);
        // Filled in by a robot: people neither see it nor reach it. Answered as sent (where a person
        // would go after sending, so it cannot tell), kept nowhere.
        if (($input[$trap][0] ?? '') !== '') {
            return $form === null ? $this->resultUrl('sent', $lang) : $this->sentUrl($form, $lang);
        }
        unset($input[$trap]);
        if ($form === null) {
            return $this->resultUrl('error-changed', $lang);
        }
        // The pages the answer goes to are written when a page is published through the editor's
        // way in; a page published some other way (a schedule, a command) gets them here (forms.md
        // §5). Only once a published form is found: a site without forms is never searched for one.
        if (!is_file($this->siteDir . '/' . $this->resultPath('sent', $lang))) {
            $this->writePages();
        }
        $fields = self::all($form, 'Field');
        $declared = array_map(static fn (Node $f): string => $f->props['name'], $fields);
        // A field the form does not have (now): the page was opened before it was published again
        // (a group of check boxes since taken out says so too, however many of its boxes are sent).
        if (array_diff(array_keys($input), $declared) !== []) {
            return $this->resultUrl('error-changed', $lang);
        }
        // A name sent twice: a group of check boxes' only (a value for each box checked).
        $groups = array_map(static fn (Node $f): string => $f->props['name'], array_filter($fields, static fn (Node $f): bool => $f->props['type'] === 'checkboxes'));
        foreach ($input as $name => $sent) {
            if (count($sent) > 1 && !in_array((string) $name, $groups, true)) {
                return $this->resultUrl('error-invalid', $lang);
            }
        }
        $values = [];
        $total = 0;
        foreach ($fields as $f) {
            $sent = $input[$f->props['name']] ?? [];
            $value = $f->props['type'] === 'checkboxes' ? self::checkedChoices($f->props, $sent) : $this->checked($f->props, $sent[0] ?? '');
            if ($value === null) {
                return $this->resultUrl('error-invalid', $lang);
            }
            $total += mb_strlen($value, 'UTF-8');
            $values[] = ['name' => $f->props['name'], 'label' => $f->props['label'], 'type' => $f->props['type'], 'value' => $value];
        }
        if ($total > self::MAX_TOTAL) {
            return $this->resultUrl('error-invalid', $lang);
        }
        $links = 0;
        foreach ($values as $v) {
            $links += preg_match_all('#https?://|www\.#i', $v['value']);
        }
        if ($links > self::MAX_LINKS) {
            return $this->resultUrl('error-links', $lang);
        }
        $id = $this->keep($pageId, $formName, $values);
        if ($id === null) {
            return $this->resultUrl('error-busy', $lang);
        }
        // Kept (committed): now the notice, or the form's rules (which send it in their place, or
        // leave it to the notices). Whatever becomes of them, the message stays and the visitor is
        // told it was sent (mail.md §4.1): rules.json that cannot be read is no rule.
        try {
            $rules = $this->rules?->for($formName) ?? [];
        } catch (\Throwable) {
            error_log('wge: the form rules could not be read');
            $rules = [];
        }
        try {
            if ($rules === []) {
                $this->notices?->afterKept();
            } else {
                $this->rules->afterKept($id, $values, $rules);
            }
        } catch (\Throwable) {
            error_log('wge: a contact form notice could not be sent');
        }
        return $this->sentUrl($form, $lang);
    }

    /**
     * Where the answer goes once a message is taken (forms.md §5.1): the site's page the form names
     * (its `thanks`, a page's id), while that page is published and written on the site; else the
     * fixed page that says it was sent. The address is made from the site's address and the path
     * WGE wrote the page at (the ledger of the site's files): never from what the request says, and
     * never from the attribute itself, so no address elsewhere ("https://…", "//…", "javascript:")
     * can be where a form sends people.
     */
    private function sentUrl(Node $form, string $lang): string
    {
        $id = $form->props['thanks'] ?? null;
        if (!is_string($id) || preg_match('#^[a-z0-9][a-z0-9-]{0,63}$#D', $id) !== 1 || str_starts_with($id, Site::PART_PREFIX)) {
            return $this->resultUrl('sent', $lang);
        }
        $path = $this->one('SELECT f.path FROM site_files f JOIN pages p ON p.id = f.page
            WHERE f.page = ? AND p.published IS NOT NULL AND p.id NOT IN (SELECT id FROM deleted_pages) ORDER BY f.path LIMIT 1', [$id]);
        // A path as WGE writes a page's: below the site's root, of letters, digits, "-", "_", "." and
        // folders, an HTML file; no "..", no empty folder (a "//" would make the address another host's).
        if (!is_string($path) || preg_match('#^(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.html$#D', $path) !== 1 || preg_match('#(?:^|/)\.\.?(?:/|$)#', $path) === 1) {
            return $this->resultUrl('sent', $lang);
        }
        return rtrim($this->siteUrl, '/') . '/' . Site::addressOf($path);
    }

    // Browsers say where a form was sent from (Origin; older ones Referer). When they do, it must be
    // the site or the editor; "null" (a sandboxed frame, a file) is not. Without either it passes:
    // a robot can write them anyway, so this stops other sites' pages, not robots (forms.md §4).
    private function fromSite(array $headers): bool
    {
        if (isset($headers['origin'])) {
            return in_array(Standalone::originOf($headers['origin']), $this->from, true);
        }
        if (isset($headers['referer'])) {
            return in_array(Standalone::originOf($headers['referer']), $this->from, true);
        }
        return true;
    }

    /**
     * The body as a browser's form writes it (name=value&…, + for a space), read here rather than by
     * parse_str, which renames and nests names: each name's values in order (a group of check boxes
     * sends its name once for each box checked; take() refuses a name twice for any other field).
     * Null when there are more pairs than any form has (a value for each field, each choice of a group,
     * and the field for robots), or a name or value is not UTF-8.
     *
     * @return array<string, list<string>>|null
     */
    private static function pairs(string $body): ?array
    {
        $out = [];
        if ($body === '') {
            return $out;
        }
        $pairs = explode('&', $body);
        if (count($pairs) > self::MAX_FIELDS * self::MAX_CHOICES + 1) {
            return null;
        }
        foreach ($pairs as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            $value = urldecode($value);
            if (!mb_check_encoding($name, 'UTF-8') || !mb_check_encoding($value, 'UTF-8')) {
                return null;
            }
            $out[$name][] = $value;
        }
        return $out;
    }

    /**
     * A group of check boxes' value as kept, or null when the form must refuse it: each value sent one
     * of its choices (a page opened before its choices changed sends another), no more than it has. The
     * choices checked, in the order the field has them, one to a line (no choice has a line end); none,
     * an empty value; required, one checked at least (forms.md §2.3).
     *
     * @param list<string> $sent
     */
    private static function checkedChoices(array $props, array $sent): ?string
    {
        $choices = explode('|', $props['options'] ?? '');
        // Required: one checked at least (forms.md §2.3). No browser checks it; the page that says
        // why has the way back to the form, with what was typed.
        if (($props['required'] ?? null) === 'true' && array_filter($sent, static fn (string $v): bool => $v !== '') === []) {
            return null;
        }
        if (count($sent) > count($choices)) {
            return null;
        }
        foreach ($sent as $value) {
            if (!in_array($value, $choices, true)) {
                return null;
            }
        }
        return implode("\n", array_values(array_unique(array_filter($choices, static fn (string $c): bool => in_array($c, $sent, true)))));
    }

    /**
     * A field's value as kept, or null when the form must refuse it: the rules the browser checks
     * before sending (required, the length, an e-mail address, a choice), so what a browser lets
     * through is taken here too, and lines only where there may be lines.
     */
    private function checked(array $props, string $value): ?string
    {
        $type = $props['type'];
        $required = ($props['required'] ?? null) === 'true';
        // A range not written as its kind takes it is not used: the field takes what it takes without
        // one (§2.3). Publishing refuses one (publishProblem), but a page may be published past it (Api
        // alone, the forms off then); then a step of zero or a word for a least must mean nothing here.
        if (self::ranged($props) && !self::rangeWritten($props)) {
            unset($props['min'], $props['max'], $props['step']);
        }
        if ($type === 'checkbox') {
            return match ($value) {
                'on' => 'on',
                '' => $required ? null : '',
                default => null,
            };
        }
        // Lines end in CRLF as a browser sends a textarea; counted as maxlength counts them (one each).
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $controls = $type === 'textarea' ? '/[\x00-\x08\x0b-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/';
        if (preg_match($controls, $value) === 1) {
            return null;
        }
        if ($type !== 'textarea') {
            $value = self::strip($value);
        }
        if (self::strip($value) === '') {
            return $required ? null : '';
        }
        if ($type === 'select' || $type === 'radio') {
            return in_array($value, explode('|', $props['options'] ?? ''), true) ? $value : null;
        }
        // A date as a browser's date field sends it (YYYY-MM-DD), a day there is; its year of four
        // digits, as the field's max says (forms.md §2.2).
        // Within its first and last day, as the field's min and max say (§2.3; the same shape, compared as written).
        if ($type === 'date') {
            return self::isDate($value) && $value >= ($props['min'] ?? '0001-01-01') && $value <= ($props['max'] ?? '9999-12-31') ? $value : null;
        }
        if ($type === 'number') {
            // With a least, a most or a step (§2.3): a number box, which the browser lets send a number
            // as HTML writes one, within the range and on a step from the least (one when none is
            // written). Not longer than RANGE_LENGTH (the box has no maxlength); its digits onStep checks.
            if (self::ranged($props)) {
                return strlen($value) <= self::RANGE_LENGTH && self::onStep($value, $props) ? $value : null;
            }
            // Without: the digits 0 to 9, as the field's pattern and maxlength let one type.
            return preg_match('/^[0-9]+$/D', $value) === 1 && strlen($value) <= (int) $this->renderer->formMaxLength('number') ? $value : null;
        }
        $max = $this->renderer->formMaxLength($type);
        if ($max === null || mb_strlen($value, 'UTF-8') > $max) {
            return null;
        }
        // As the HTML standard checks type="email" (a valid e-mail address).
        if ($type === 'email' && preg_match('/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/D', $value) !== 1) {
            return null;
        }
        return $value;
    }

    // ------------------------------------------------------------ ranges (forms.md §2.3)

    /** A number a field's least, most and step may be: up to ten digits, up to six after a point (a step: none below zero). */
    public const RANGE_NUMBER = '-?[0-9]{1,10}(?:\.[0-9]{1,6})?';
    private const SCALE = 6;
    /**
     * The longest number a field with a range takes (a number box has no maxlength): a sign, the
     * sixteen digits RANGE_NUMBER writes at most, a point and an exponent of four ("e-10"), so every
     * number within any range written may be typed out; how many digits, onStep checks.
     */
    public const RANGE_LENGTH = 22;

    /** Whether a field has a least, a most or a step written. */
    private static function ranged(array $props): bool
    {
        return isset($props['min']) || isset($props['max']) || isset($props['step']);
    }

    /** Whether $s is a day as a date field writes it: YYYY-MM-DD, a year of four digits from 0001, a day there is. */
    private static function isDate(string $s): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m) === 1 && (int) $m[1] >= 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * Whether a field's min, max and step are written as its kind takes them: a date's two days (no
     * step), the first not after the last; a number's least and most (RANGE_NUMBER), the least not
     * above the most, and a step above zero. Other kinds have none.
     */
    private static function rangeWritten(array $props): bool
    {
        $min = $props['min'] ?? null;
        $max = $props['max'] ?? null;
        $step = $props['step'] ?? null;
        if ($min === null && $max === null && $step === null) {
            return true;
        }
        if ($props['type'] === 'date') {
            return $step === null && ($min === null || self::isDate($min)) && ($max === null || self::isDate($max)) && ($min === null || $max === null || $min <= $max);
        }
        if ($props['type'] !== 'number') {
            return false;
        }
        $number = '/^' . self::RANGE_NUMBER . '$/D';
        foreach ([$min, $max, $step] as $n) {
            if ($n !== null && preg_match($number, $n) !== 1) {
                return false;
            }
        }
        return ($step === null || (!str_starts_with($step, '-') && self::scaled($step) > 0))
            && ($min === null || $max === null || self::scaled($min) <= self::scaled($max));
    }

    /** A number written as RANGE_NUMBER, times 10^SCALE: an integer (at most 17 digits, within PHP's). */
    private static function scaled(string $n): int
    {
        [$whole, $part] = array_pad(explode('.', ltrim($n, '-'), 2), 2, '');
        $v = (int) ($whole . str_pad($part, self::SCALE, '0'));
        return str_starts_with($n, '-') ? -$v : $v;
    }

    /**
     * Whether $value is a number as a browser's number box sends one (HTML's valid floating-point
     * number: "-1.5", ".5", "1e2"), within the field's min and max, and on its step from its min (or
     * zero; a step of one when none is written), as browsers check: exactly, in decimals, never in
     * binary fractions. Its digits times 10^SCALE are kept as a string (an exponent may make it long),
     * so nothing overflows: the step is reached by a remainder taken digit by digit.
     */
    private static function onStep(string $value, array $props): bool
    {
        if (preg_match('/^(-?)([0-9]*)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/D', $value, $m) !== 1 || ($m[2] === '' && ($m[3] ?? '') === '')) {
            return false;
        }
        // "1." and "." are no numbers (HTML wants a digit after the point); "1" and ".5" are.
        if (str_contains($value, '.') && ($m[3] ?? '') === '') {
            return false;
        }
        $digits = $m[2] . ($m[3] ?? '');
        $exp = (int) ($m[4] ?? '0') - strlen($m[3] ?? '');
        $digits = ltrim($digits, '0');
        while ($digits !== '' && str_ends_with($digits, '0')) {
            $digits = substr($digits, 0, -1);
            $exp++;
        }
        $negative = $m[1] === '-' && $digits !== '';
        // More decimals than any step and least are written with, or more digits than are taken.
        if ($digits !== '' && ($exp < -self::SCALE || strlen($digits) + $exp > 15)) {
            return false;
        }
        $big = $digits === '' ? '0' : $digits . str_repeat('0', $exp + self::SCALE);
        // Compared with an integer of the field's: by sign, then length, then digits.
        $cmp = static function (int $bound) use ($negative, $big): int {
            $b = (string) abs($bound);
            if ($big === '0' && $bound === 0) {
                return 0;
            }
            $sign = $big === '0' ? 0 : ($negative ? -1 : 1);
            $boundSign = $bound <=> 0;
            if ($sign !== $boundSign) {
                return $sign <=> $boundSign;
            }
            $abs = strlen($big) <=> strlen($b) ?: strcmp($big, $b) <=> 0;
            return $sign * $abs;
        };
        if ((isset($props['min']) && $cmp(self::scaled($props['min'])) < 0) || (isset($props['max']) && $cmp(self::scaled($props['max'])) > 0)) {
            return false;
        }
        // A step of zero or below, or not of RANGE_NUMBER, is no step (nothing is divided by zero).
        $stepWritten = $props['step'] ?? '1';
        if (preg_match('/^' . self::RANGE_NUMBER . '$/D', $stepWritten) !== 1 || ($step = self::scaled($stepWritten)) <= 0) {
            return false;
        }
        $remainder = 0;
        foreach (str_split($big) as $d) {
            $remainder = ($remainder * 10 + (int) $d) % $step;
        }
        if ($negative) {
            $remainder = ($step - $remainder) % $step;
        }
        $base = isset($props['min']) ? self::scaled($props['min']) : 0;
        return $remainder === (($base % $step) + $step) % $step;
    }

    // Spaces at either end, the wide one too (trim() would cut the bytes of other characters).
    private static function strip(string $s): string
    {
        return (string) preg_replace('/^[ \t\n\r\x{3000}]+|[ \t\n\r\x{3000}]+$/uD', '', $s);
    }

    // The form named $name in the published version of $pageId (not a header's or footer's, whose
    // forms never send), or null.
    private function publishedForm(string $pageId, string $name): ?Node
    {
        if (str_starts_with($pageId, Site::PART_PREFIX)) {
            return null;
        }
        $q = $this->db->prepare('SELECT v.source FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published
            WHERE p.id = ? AND p.id NOT IN (SELECT id FROM deleted_pages)');
        $q->execute([$pageId]);
        $source = $q->fetchColumn();
        if (!is_string($source) || !str_contains($source, '<Form')) {
            return null;
        }
        try {
            $doc = $this->format->parse($source);
        } catch (SourceError) {
            return null;
        }
        foreach (self::all($doc, 'Form') as $form) {
            if ($form->props['name'] === $name) {
                return $form;
            }
        }
        return null;
    }

    // Keeps a message, unless the forms have taken too many in the window or too many are kept:
    // counted and written under one write lock, so messages sent at once are all counted. Its
    // number, or null when it is not kept.
    private function keep(string $pageId, string $formName, array $values): ?int
    {
        $this->makeTable();
        $now = ($this->now)();
        $since = $now - $this->limits['windowMs'];
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $count = fn (string $sql, array $args): int => (int) $this->one($sql, $args);
            if ($count('SELECT COUNT(*) FROM form_messages WHERE at > ?', [$since]) >= $this->limits['all']
                || $count('SELECT COUNT(*) FROM form_messages WHERE at > ? AND page = ? AND form = ?', [$since, $pageId, $formName]) >= $this->limits['form']
                || $count('SELECT COUNT(*) FROM form_messages', []) >= $this->limits['kept']) {
                $this->db->exec('ROLLBACK');
                return null;
            }
            $this->db->prepare('INSERT INTO form_messages (page, form, at, fields, read_at) VALUES (?, ?, ?, ?, NULL)')
                ->execute([$pageId, $formName, $now, json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
            $id = (int) $this->db->lastInsertId();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return $id;
    }

    // The table is made when the first message comes, so a site that never takes one keeps the
    // database it had (forms.md §6). Its rows are never changed by anything but the list's own ways.
    private function makeTable(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS form_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            page TEXT NOT NULL,
            form TEXT NOT NULL,
            at INTEGER NOT NULL,
            fields TEXT NOT NULL,
            read_at INTEGER
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS form_messages_at ON form_messages (at)');
    }

    private function hasTable(): bool
    {
        return $this->one("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'form_messages'", []) !== false;
    }

    private function one(string $sql, array $args): mixed
    {
        $q = $this->db->prepare($sql);
        $q->execute($args);
        return $q->fetchColumn();
    }

    // ------------------------------------------------------------ the pages a form answers with (forms.md §5)

    /** The language of $pageId's pages (a translation's, else the site's main one). */
    private function langOf(string $pageId): string
    {
        $main = $this->langs[0] ?? 'ja';
        if ($this->langs === null || $this->one("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'page_lang'", []) === false) {
            return $main;
        }
        $lang = $this->one('SELECT lang FROM page_lang WHERE id = ?', [$pageId]);
        return is_string($lang) && in_array($lang, $this->langs, true) ? $lang : $main;
    }

    /** Where in the site a result page is: the main language's in DIR, the others' in DIR/<lang>/. */
    private function resultPath(string $name, string $lang): string
    {
        return self::DIR . ($lang === ($this->langs[0] ?? 'ja') ? '' : $lang . '/') . $name . '.html';
    }

    // The answer's address, made from the site's address alone: never from what the request says.
    private function resultUrl(string $name, string $lang): string
    {
        return rtrim($this->siteUrl, '/') . '/' . $this->resultPath($name, $lang);
    }

    /**
     * The result pages, written while a published page has a form (after publishing, and by
     * --rebuild): each the same as the last time, or written again. A file WebGenEngine did not write
     * is never replaced (the ledger of the site's files, site.md §4).
     */
    public function writePages(): void
    {
        if (!self::anyPublished($this->db)) {
            return;
        }
        foreach ($this->langs ?? ['ja'] as $lang) {
            foreach (self::RESULTS as $name) {
                $path = $this->resultPath($name, $lang);
                try {
                    $html = $this->resultPage($name, $lang, substr_count($path, '/'));
                } catch (SourceError | RenderError $e) {
                    error_log('wge: cannot render the form\'s page ' . $path . ': ' . $e->getMessage());
                    continue;
                }
                $owner = $this->one('SELECT page FROM site_files WHERE path = ?', [$path]);
                $file = $this->siteDir . '/' . $path;
                if (($owner === false && (file_exists($file) || is_link($file))) || ($owner !== false && $owner !== '')) {
                    error_log('wge: not writing ' . $path . ': a file WGE did not write is there');
                    continue;
                }
                if (!is_file($file) || file_get_contents($file) !== $html) {
                    self::writeAtomically($file, $html);
                }
                $this->db->prepare('INSERT OR REPLACE INTO site_files (path, page) VALUES (?, ?)')->execute([$path, '']);
            }
        }
    }

    // A short page in the site's look: what happened, how to go back to the form, and the way to the top.
    private function resultPage(string $name, string $lang, int $depth): string
    {
        $words = self::PAGES[$lang] ?? self::PAGES['ja'];
        [$title, $text] = $words[$name];
        $esc = static fn (string $s): string => str_replace(['&', '<', '>', '"'], ['&amp;', '&lt;', '&gt;', '&quot;'], $s);
        $up = str_repeat('../', $depth);
        // In a stack, so the button keeps to the column of the words (a section does not move one).
        $source = "<Section>\n  <Stack gap=\"md\" align=\"start\">\n    <Heading level=\"1\">{$esc($title)}</Heading>\n    <Text>{$esc($text)}</Text>\n"
            . ($name === 'sent' ? '' : "    <Text>{$esc($words['back'])}</Text>\n")
            . "    <Button href=\"{$up}\" variant=\"secondary\">{$esc($words['top'])}</Button>\n  </Stack>\n</Section>\n";
        // Google Analytics as on the site's pages (analytics.md): a message sent is seen there as a visit to sent.html.
        $head = $this->analytics === null ? [] : ['analytics' => Site::analyticsHead($this->analytics, $depth)];
        // And Google Tag Manager the same way (tag-manager.md; never with Google Analytics: Editions::checkSettings).
        $head += $this->tagManager === null ? [] : ['tagManager' => Site::tagManagerHead($this->tagManager, $depth)];
        // Titled with the site's name in the page's language, as the site's pages (rendering.md §5.2).
        $head = Site::titledHead($head, $title, $this->nameIn === null ? '' : (string) ($this->nameIn)($lang));
        return $this->renderer->renderPage($this->format->parse($source), $title, $lang, $up . 'style.css', false, $head);
    }

    private static function writeAtomically(string $file, string $content): void
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $tmp = $dir . '/.' . basename($file) . '.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $content);
        rename($tmp, $file);
    }

    // ------------------------------------------------------------ the messages, in the editor (forms.md §7)

    /**
     * GET /api/inquiries (the list, newest first), GET /api/inquiries/<id> (one), POST …/<id>/read
     * ({"read": true|false}) and POST …/<id>/delete (gone for good: it is someone's personal data).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function manage(string $method, string $target, ?array $input): array
    {
        if ($target === '/api/inquiries') {
            $listed = $this->listed();
            // With notices: whether they are on, the last one that could not be sent, and each message's (mail.md §4.4).
            if ($this->notices !== null) {
                $marks = $this->notices->marks(array_column($listed, 'id'));
                $listed = array_map(static fn (array $m): array => $m + (isset($marks[$m['id']]) ? ['notice' => $marks[$m['id']]] : []), $listed);
            }
            return [200, ['ok' => true, 'inquiries' => $listed, 'unread' => $this->unread(), 'kept' => $this->kept(), 'limit' => $this->limits['kept']]
                + ($this->notices !== null ? ['notify' => $this->notices->summary()] : [])];
        }
        // The e-mail notices' settings, an addition to the recipients and the test (admins only, Standalone::ROUTES).
        if ($target === '/api/inquiries/notify' || $target === '/api/inquiries/notify/add' || $target === '/api/inquiries/notify/test') {
            return $this->notices === null ? [404, ['ok' => false, 'reason' => 'not-found']] : $this->notices->manage($method, $target, $input);
        }
        // All of them as a CSV file (forms.md §7.2): a POST, so it needs the editor's header and is in
        // the record of changes (its way only, nothing of what it holds).
        if ($method === 'POST' && $target === '/api/inquiries/export') {
            try {
                return [200, ['ok' => true] + $this->exported()];
            } catch (\Throwable $e) {
                // Not made (the database, the temporary file): said, and in the record of changes as a 500.
                // What happened is the log's (it may name files), never the answer's.
                error_log('wge: the CSV of the messages was not made: ' . get_class($e) . ': ' . $e->getMessage());
                return [500, ['ok' => false, 'reason' => 'export-failed', 'message' => Words::say('forms.csv.failed')]];
            }
        }
        // Only how many: the list of pages asks this each time it opens, without reading them all.
        if ($method === 'GET' && $target === '/api/inquiries/count') {
            return [200, ['ok' => true, 'unread' => $this->unread(), 'kept' => $this->kept(), 'limit' => $this->limits['kept']]];
        }
        // Many at once ({"ids": [..]}, or {"all": true} with "upTo", the newest number the list
        // showed): after a flood of junk, the list is emptied without deleting them one by one
        // (forms.md §4). With "upTo", what came after the list was read is not deleted unread.
        if ($method === 'POST' && $target === '/api/inquiries/delete') {
            $input ??= [];
            $ids = $input['ids'] ?? null;
            $upTo = $input['upTo'] ?? null;
            $byIds = !array_key_exists('all', $input) && !array_key_exists('upTo', $input)
                && is_array($ids) && $ids !== [] && count($ids) <= self::MAX_DELETE
                && array_filter($ids, static fn ($i): bool => !is_int($i) || $i < 1) === [];
            $byAll = ($input['all'] ?? null) === true && !array_key_exists('ids', $input)
                && ($upTo === null || (is_int($upTo) && $upTo >= 1));
            if (!$byIds && !$byAll) {
                return [400, ['ok' => false, 'reason' => 'bad-request']];
            }
            $deleted = 0;
            if ($this->hasTable()) {
                if ($byAll && $upTo === null) {
                    $deleted = (int) $this->db->exec('DELETE FROM form_messages');
                } elseif ($byAll) {
                    $q = $this->db->prepare('DELETE FROM form_messages WHERE id <= ?');
                    $q->execute([$upTo]);
                    $deleted = $q->rowCount();
                } else {
                    $q = $this->db->prepare('DELETE FROM form_messages WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
                    $q->execute(array_values($ids));
                    $deleted = $q->rowCount();
                }
            }
            return [200, ['ok' => true, 'deleted' => $deleted, 'unread' => $this->unread(), 'kept' => $this->kept()]];
        }
        if (preg_match('#^/api/inquiries/(\d{1,12})(?:/(read|delete))?$#D', $target, $m) !== 1) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        $id = (int) $m[1];
        $row = $this->hasTable() ? $this->row($id) : null;
        if ($row === null) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        $action = $m[2] ?? null;
        if ($method === 'GET' && $action === null) {
            return [200, ['ok' => true, 'inquiry' => $this->shown($row, true)]];
        }
        if ($action === 'read') {
            $read = $input['read'] ?? null;
            if (!is_bool($read)) {
                return [400, ['ok' => false, 'reason' => 'bad-request']];
            }
            $this->db->prepare('UPDATE form_messages SET read_at = ? WHERE id = ?')->execute([$read ? ($this->now)() : null, $id]);
            return [200, ['ok' => true, 'read' => $read, 'unread' => $this->unread()]];
        }
        if ($method === 'POST' && $action === 'delete') {
            $this->db->prepare('DELETE FROM form_messages WHERE id = ?')->execute([$id]);
            return [200, ['ok' => true, 'unread' => $this->unread(), 'kept' => $this->kept()]];
        }
        // Nothing else: a way given a row in the table but no answer here does nothing.
        return [405, ['ok' => false, 'reason' => 'method']];
    }

    private function unread(): int
    {
        return $this->hasTable() ? (int) $this->one('SELECT COUNT(*) FROM form_messages WHERE read_at IS NULL', []) : 0;
    }

    private function kept(): int
    {
        return $this->hasTable() ? (int) $this->one('SELECT COUNT(*) FROM form_messages', []) : 0;
    }

    private function row(int $id): ?array
    {
        $q = $this->db->prepare('SELECT m.id, m.page, m.form, m.at, m.fields, m.read_at, t.title FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page WHERE m.id = ?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    private function listed(): array
    {
        if (!$this->hasTable()) {
            return [];
        }
        $rows = $this->db->query('SELECT m.id, m.page, m.form, m.at, m.fields, m.read_at, t.title FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page ORDER BY m.at DESC, m.id DESC')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn (array $r): array => $this->shown($r, false), $rows);
    }

    // A message as the editor shows it: in the list a line of who and what, alone every field.
    private function shown(array $row, bool $whole): array
    {
        $fields = json_decode((string) $row['fields'], true);
        $fields = is_array($fields) ? $fields : [];
        $out = [
            'id' => (int) $row['id'],
            'page' => (string) $row['page'],
            'pageTitle' => $row['title'] !== null ? (string) $row['title'] : ((string) $row['page'] === 'top' ? 'トップページ' : (string) $row['page']),
            'form' => (string) $row['form'],
            'at' => (int) $row['at'],
            'read' => $row['read_at'] !== null,
        ];
        if ($whole) {
            return $out + ['fields' => $fields];
        }
        // Who: the first line field or e-mail written; what: the first lines written, cut short.
        $who = '';
        $what = '';
        foreach ($fields as $f) {
            $value = (string) ($f['value'] ?? '');
            if ($who === '' && in_array($f['type'] ?? '', ['text', 'email'], true) && $value !== '') {
                $who = $value;
            } elseif ($what === '' && ($f['type'] ?? '') === 'textarea' && $value !== '') {
                $what = $value;
            }
        }
        $what = (string) preg_replace('/\s+/u', ' ', $what);
        return $out + ['who' => mb_substr($who, 0, 60, 'UTF-8'), 'summary' => mb_strlen($what, 'UTF-8') > 80 ? mb_substr($what, 0, 80, 'UTF-8') . '…' : $what];
    }

    // ------------------------------------------------------------ the CSV of the messages (forms.md §7.2)

    /** The CSV's own columns, before one for each field: their words (words/<language>/forms.json), in the language of whoever takes it out. */
    private const CSV_HEAD = ['forms.csv.number', 'forms.csv.at', 'forms.csv.page', 'forms.csv.form', 'forms.csv.state'];

    /**
     * Every message kept, oldest first, as a CSV file a spreadsheet opens: UTF-8 with its BOM (Excel
     * reads one without as the local code page), CRLF between rows, every cell quoted. A column for
     * each field's name, in the order the names first came, headed by the label the newest message
     * had for it (and its name besides, where two columns would have the same label). Read twice, a
     * row at a time, rather than all at once (on MySQL too: pdo_mysql holds a result whole by default),
     * and written a row at a time to a temporary file (csvFile), never held as one string: 2,000 messages
     * of 10,000 four-byte characters make some 80 MB (the review of #240, middle 1). The file is answered
     * with its length (and its path where its name is still there: csvDone takes it away once sent).
     *
     * @return array{file: resource, path: ?string, length: int, filename: string, count: int}
     */
    private function exported(): array
    {
        $zone = new \DateTimeZone($this->timeZone);
        $time = static fn (int $ms, string $format): string => (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone($zone)->format($format);
        [$file, $path] = $this->csvFile();
        $length = 0;
        $write = static function (string $line) use ($file, &$length): void {
            if (fwrite($file, $line) !== strlen($line)) {
                throw new \RuntimeException('the CSV was not written whole (the temporary file)');
            }
            $length += strlen($line);
        };
        $labels = [];
        $last = 0;
        $count = 0;
        $table = $this->hasTable();
        // On MySQL the rows are read as they come, not all held first (as Backups reads its tables).
        $buffered = $table && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? self::bufferedAttribute() : null;
        if ($buffered !== null) {
            $this->db->setAttribute($buffered, false);
        }
        try {
            if ($table) {
                // The names and their labels only are kept of the first read (the values come with them, a row at a time).
                $q = $this->db->query('SELECT id, fields FROM form_messages ORDER BY at, id');
                foreach ($q as $r) {
                    foreach (self::fieldsOf($r['fields']) as $f) {
                        $labels[$f['name']] = $f['label'] !== '' ? $f['label'] : $f['name'];
                    }
                    $last = max($last, (int) $r['id']);
                }
                $q->closeCursor();
            }
            $seen = array_count_values(array_values($labels));
            $heads = [];
            foreach ($labels as $name => $label) {
                $heads[] = $seen[$label] > 1 ? Words::say('forms.csv.column', ['label' => $label, 'name' => $name]) : $label;
            }
            $write("\xEF\xBB\xBF" . self::csvLine([...array_map(static fn (string $key): string => Words::say($key), self::CSV_HEAD), ...$heads]));
            if ($last > 0) {
                // Those the columns were made from: one that came between the two reads (a field of no
                // column) waits for the next CSV; the count is of the rows written.
                $q = $this->db->prepare('SELECT m.id, m.page, m.form, m.at, m.fields, m.read_at, t.title FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page WHERE m.id <= ? ORDER BY m.at, m.id');
                $q->execute([$last]);
                foreach ($q as $r) {
                    $by = [];
                    foreach (self::fieldsOf($r['fields']) as $f) {
                        $by[$f['name']] = $f;
                    }
                    $cells = [(string) $r['id'], $time((int) $r['at'], 'Y-m-d H:i:s'),
                        $r['title'] !== null ? (string) $r['title'] : ((string) $r['page'] === 'top' ? 'トップページ' : (string) $r['page']),
                        (string) $r['form'], $r['read_at'] !== null ? Words::say('forms.csv.read') : Words::say('forms.csv.unread')];
                    foreach (array_keys($labels) as $name) {
                        $cells[] = isset($by[$name]) ? self::csvValue($by[$name]) : '';
                    }
                    $write(self::csvLine($cells));
                    $count++;
                }
                $q->closeCursor();
            }
        } catch (\Throwable $e) {
            self::csvDone($file, $path);
            throw $e;
        } finally {
            if ($buffered !== null) {
                $this->db->setAttribute($buffered, true);
            }
        }
        rewind($file);
        return ['file' => $file, 'path' => $path, 'length' => $length, 'filename' => 'inquiries-' . $time(($this->now)(), 'Ymd-Hi') . '.csv', 'count' => $count];
    }

    /** The name of the CSV's temporary files (csvFile): one made by a request cut off is taken away at the next. */
    private const CSV_TEMP = '/^\.csv-[0-9a-f]{16}\.tmp$/D';

    /**
     * The CSV's temporary file (the review of #240's second look, low 1): made new in WGE's data folder
     * (never through a link: "x" fails where anything of the name is there), its mode 0600 before a byte
     * is written, and its name taken away at once where the system lets an open file go (POSIX): so that
     * a process killed while it sends (a shared server's limits, PHP-FPM's request_terminate_timeout)
     * leaves nothing of the messages behind. Where the name stays (Windows), it is the path given back,
     * taken away when sent (csvDone). Those of the name left by a request cut off are taken away first:
     * one another request is sending now is still sent whole where its name can go (its file is open).
     *
     * @return array{0: resource, 1: ?string} the file, and its path where its name is still there
     */
    private function csvFile(): array
    {
        $dir = $this->dataDir ?? sys_get_temp_dir();
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
            if (preg_match(self::CSV_TEMP, $name) === 1 && is_file($dir . '/' . $name) && !is_link($dir . '/' . $name)) {
                @unlink($dir . '/' . $name);
            }
        }
        $path = $dir . '/.csv-' . bin2hex(random_bytes(8)) . '.tmp';
        $file = @fopen($path, 'x+b');
        if ($file === false) {
            throw new \RuntimeException('no temporary file for the CSV in ' . $dir);
        }
        if (!@chmod($path, 0600) && DIRECTORY_SEPARATOR === '/') {
            fclose($file);
            @unlink($path);
            throw new \RuntimeException('the CSV\'s temporary file could not be made private');
        }
        return [$file, @unlink($path) ? null : $path];
    }

    /**
     * Writes the CSV exported() made, from its start, a piece of 1 MB at most at a time (fpassthru maps
     * the file and writes it whole at once, which PHP's output buffers would then hold whole).
     *
     * @param resource $file
     */
    public static function sendCsv($file): void
    {
        rewind($file);
        while (!feof($file)) {
            $piece = fread($file, 1_048_576);
            if ($piece === false || $piece === '') {
                break;
            }
            echo $piece;
        }
    }

    /**
     * The CSV's temporary file closed and, where its name was still there (csvFile), taken away.
     *
     * @param resource $file
     */
    public static function csvDone($file, ?string $path): void
    {
        if (is_resource($file)) {
            fclose($file);
        }
        if ($path !== null && preg_match(self::CSV_TEMP, basename($path)) === 1) {
            @unlink($path);
        }
    }

    /** pdo_mysql's attribute for reading a result as it comes (PHP 8.4 named it anew), or null: as Backups'. */
    private static function bufferedAttribute(): ?int
    {
        if (defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')) {
            return (int) constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY');
        }
        return defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY') ? (int) constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY') : null;
    }

    /** @return list<array{name: string, label: string, type: string, value: string}> a kept message's fields, as far as they can be read */
    private static function fieldsOf(mixed $json): array
    {
        $fields = json_decode((string) $json, true);
        $out = [];
        foreach (is_array($fields) ? $fields : [] as $f) {
            if (is_array($f) && is_string($f['name'] ?? null) && $f['name'] !== '') {
                $out[] = ['name' => $f['name'], 'label' => (string) ($f['label'] ?? ''), 'type' => (string) ($f['type'] ?? ''), 'value' => (string) ($f['value'] ?? '')];
            }
        }
        return $out;
    }

    // A field's value in the CSV: a check box's as the list says it, the rest as kept (the choices of
    // a group of check boxes one to a line, as kept).
    private static function csvValue(array $f): string
    {
        if ($f['type'] === 'checkbox') {
            return $f['value'] === 'on' ? Words::say('forms.csv.checked') : Words::say('forms.csv.unchecked');
        }
        return $f['value'];
    }

    private static function csvLine(array $cells): string
    {
        return implode(',', array_map(self::csvCell(...), $cells)) . "\r\n";
    }

    /**
     * One cell, quoted, its quotes doubled. What anyone typed in a form may start as a spreadsheet's
     * formula does (=, +, -, @, |, a tab, a line end; the wide ＝＋－＠, the small ﹦﹢ and the minus
     * sign − too, which some spreadsheets may read so), also after spaces or marks that are not seen
     * (CSV_PASSED): such a cell starts with ' so that it is read as words, never run (forms.md §7.2).
     * Bytes that are not UTF-8 (the test cannot read them) get it too.
     */
    public static function csvCell(string $value): string
    {
        $formula = preg_match('/^(?:[\t\r\n]|[' . self::CSV_PASSED . ']*[=+\-@|\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}\x{FE66}\x{FE62}\x{2212}])/u', $value);
        if ($formula !== 0) {
            $value = "'" . $value;
        }
        return '"' . str_replace('"', '""', $value) . '"';
    }

    /**
     * What a cell may start with before a formula's first character (csvCell), by Unicode's categories:
     * spaces (Z: the no-break and wide ones and the rest), the control characters (Cc), and the marks of
     * format that are not seen (Cf: zero width, the byte order mark, the soft hyphen, those that turn the
     * direction of the words).
     */
    private const CSV_PASSED = '\s\p{Z}\p{Cc}\p{Cf}';
}
