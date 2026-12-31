<?php
// The editor and the save API on their own, without a front (docs/design/standalone.md): people
// sign in here (Accounts.php), and one table, ROUTES, says what each way in needs. A way not in
// the table is refused (403), so a way added to Api stays closed here until a row is added for it.
// Api itself keeps no roles (foundation.md §2): this is what stands in front of it. The published
// site is not served here: the web server serves the folder it is written to (standalone.md §8).
// handle() takes the request as plain values and returns [status, headers, body], so the tests
// call it without a web server; standalone-entry.php is the entry, for PHP's built-in server and,
// through a rental server's index.php, for Apache.

declare(strict_types=1);

namespace WebGenEngine\Server;

// The words of the answers, in the request's language (docs/design/admin-english.md).
require_once __DIR__ . '/Words.php';
// Where the editor is, from the settings, and the editor's code answered before anything else is read
// (standalone.md §7.2): the entry reads both before the large files; the installer reads this file alone.
require_once __DIR__ . '/EditorPlace.php';
require_once __DIR__ . '/EditorFiles.php';

final class Standalone
{
    /** A page's id, as Api reads it. */
    private const PAGE = '[a-z0-9][a-z0-9-]{0,63}';
    /** An edition's id, as Editions::ID (written out, so that every request is answered without Editions.php). */
    private const EDITION = '[a-z0-9][a-z0-9-]{0,31}';
    /** The editor's beat (editor-ux.md §6.1): not in the record of changes, never counted as using the session. */
    private const PRESENCE = '#^/api/pages/([a-z0-9][a-z0-9-]{0,63})/presence$#D';
    /** A beat counts for this long after it, and one this far ahead of the clock is a wrong clock's (§6.1). */
    private const PRESENCE_MS = 120_000;
    /** Rows a session may have at most (its tabs and pages); the oldest go. */
    private const PRESENCE_ROWS = 20;
    /** A link's token that shows a page's draft, as PreviewLinks::TOKEN (written out, as the others). */
    private const PREVIEW_TOKEN = '[A-Za-z0-9_-]{43}';
    /** A backup's id, as Backups::ID (written out: the table is read where Backups.php is not loaded). */
    private const BACKUP = '[0-9]{8}-[0-9]{6}-(?:auto|manual|restore|update)(?:-[2-9])?';

    /**
     * A contact form on the published site sends here (Forms.php, forms.md §3). Anyone may: it is a
     * plain HTML form, so the editor's header and JSON (§4.8) are not asked for, and no cookie is
     * read or set. Its row in ROUTES is "open"; handle() answers it before the rest. The form's name
     * is Forms::NAME written out, so that the table is read without Forms.php.
     */
    public const FORM_POST = '#^/api/forms/(' . self::PAGE . ')/([a-z][a-z0-9]*(?:-[a-z0-9]+)*)$#D';

    /**
     * Every way in: [method, path, what it needs]. "open" is answered before signing in too,
     * "signed-in" needs anyone signed in, and the others are permissions (Accounts::ROLES).
     * A fourth value is what the way needs instead when the page is published: a published page's
     * title and date are written to the site at once (Api's "meta").
     */
    /**
     * The saves under /api/ that may write every published page again (the site's settings, theme and
     * data types, a site's source or a plugin's zip taken in): the entry lets them run past PHP's time
     * limit, and their answer says where that could not be done (respond()).
     */
    public const LONG_WRITES = '(?:settings|theme|types|site-source/import|plugin-files/import)';

    public const ROUTES = [
        ['GET', '#^/$#D', 'open'],
        // A plugin's screen in the admin (plugin-admin-ui.md §1.3, PluginUi): its shell to one signed in
        // (the second step too), who it is opened to (answer()); its files by their mark and WGE's two
        // files to the shell's document; nothing else under the way. Before the editor's files' row, so
        // that no file of packages/editor/plugin-ui/ is given there as an editor's file.
        ['GET', '#^/editor/plugin-ui/' . Plugins::ID . '/$#D', 'edit'],
        ['GET', '#^/editor/plugin-ui/#', 'open'],
        // The editor's files and the source's, as in the repository; the sign-in page is one of them.
        ['GET', '#^/editor/[A-Za-z0-9._/-]*$#D', 'open'],
        // The site's theme, before the row for the source's other files.
        ['GET', '#^/source/theme\.json$#D', 'edit'],
        ['GET', '#^/source/[A-Za-z0-9._/-]*$#D', 'open'],
        // Images saved from the editor, drafts' too; images only, never SVG (as Front.php).
        ['GET', '#^/media/[0-9a-f]{16}\.(?:jpg|png|gif|webp)$#D', 'edit'],
        // Before signing in, it says only that one must.
        ['GET', '#^/api/ping$#D', 'open'],
        ['POST', '#^/api/login$#D', 'open'],
        ['POST', '#^/api/logout$#D', 'open'],
        // The first admin, from the screen, with the passphrase the operator put on the server (§8.4).
        ['GET', '#^/api/setup$#D', 'open'],
        ['POST', '#^/api/setup(?:/check)?$#D', 'open'],
        ['POST', '#^/api/account/password$#D', 'signed-in'],
        ['GET', '#^/api/pages$#D', 'edit'],
        ['GET', '#^/api/deleted-pages$#D', 'edit'],
        ['POST', '#^/api/media$#D', 'edit'],
        // The uploaded files, listed to be chosen again; one nothing uses taken away by those who
        // publish, as it goes from the site at once for good (media.md §2.7). The file's name is
        // Media::FILE written out, so that the table is read without Media.php.
        ['GET', '#^/api/media$#D', 'edit'],
        ['POST', '#^/api/media/[0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf)/delete$#D', 'publish'],
        ['POST', '#^/api/pages/' . self::PAGE . '/(?:load|draft)$#D', 'edit'],
        ['POST', '#^/api/pages/' . self::PAGE . '/meta$#D', 'edit', 'publish'],
        ['GET', '#^/api/pages/' . self::PAGE . '/versions(?:/\d{1,9})?$#D', 'edit'],
        // A page's draft and names, as load answers them, read only: one not there is never made, so
        // that an AI agent's key that may only read makes nothing (mcp.md §3).
        ['GET', '#^/api/pages/' . self::PAGE . '/draft$#D', 'edit'],
        // Who else has a page open (editor-ux.md §6.1): the editor's beat, and the list's marks; to all
        // who may open pages (every page is open to "edit").
        ['POST', self::PRESENCE, 'edit'],
        ['GET', '#^/api/presence$#D', 'edit'],
        ['POST', '#^/api/pages/' . self::PAGE . '/(?:publish|undo-publish|delete|restore)$#D', 'publish'],
        // A page's links that show its draft to someone not signed in (editor-ux.md §3.15): listed, made
        // and made unusable by those who publish, as a link shows the draft as publishing would. The
        // draft shown by one to anyone who has it, sandboxed (Api::preview); handle() keeps its headers.
        ['GET', '#^/api/pages/' . self::PAGE . '/preview-links$#D', 'publish'],
        ['POST', '#^/api/pages/' . self::PAGE . '/preview-links(?:/\d{1,9}/revoke)?$#D', 'publish'],
        ['GET', '#^/preview/' . self::PREVIEW_TOKEN . '(?:/[A-Za-z0-9._/-]*)?$#D', 'open'],
        // A part's: the pages its publishing would change, asked before it is published (nocode-plugins.md §2.6).
        ['GET', '#^/api/pages/' . self::PAGE . '/impact$#D', 'publish'],
        // Raw HTML of admins (rendering.md §7.23): which contents go out as written, seen by all who write
        // (the editor says so on the box); trusting one, or taking it back, by admins only.
        ['GET', '#^/api/pages/' . self::PAGE . '/raw-html$#D', 'edit'],
        ['POST', '#^/api/pages/' . self::PAGE . '/raw-html$#D', 'admin'],
        // A blog's categories and tags (taxonomy.md §2.7): seen by all who write and put on a post as its
        // title is; made, changed and deleted by those who publish (a change writes the published posts).
        ['GET', '#^/api/terms$#D', 'edit'],
        ['POST', '#^/api/terms(?:/\d{1,9}(?:/delete)?)?$#D', 'publish'],
        ['POST', '#^/api/pages/' . self::PAGE . '/terms$#D', 'edit', 'publish'],
        // The site's plugins, listed and turned on or off by admins (plugins.md §5).
        ['GET', '#^/api/plugins$#D', 'admin'],
        ['POST', '#^/api/plugins/' . Plugins::ID . '/(?:enable|disable)$#D', 'admin'],
        // The plugins' screens in the admin one may open (plugin-admin-ui.md §2.6): to all signed in,
        // each answered only those opened to them.
        ['GET', '#^/api/plugin-ui$#D', 'edit'],
        // A plugin as a zip (PluginFiles, nocode-plugins.md §4.3, §4.4): the site's parts and types
        // taken out, and one without scripts added from the screen and deleted again, by admins only.
        ['GET', '#^/api/plugin-files$#D', 'admin'],
        // (adopt: a plugin's zip taken into the site, nocode-plugins.md §4.9.)
        ['POST', '#^/api/plugin-files/(?:export|check|import|adopt|' . Plugins::ID . '/delete)$#D', 'admin'],
        // Asking for a page to be published and taking it back; sending it back is for those who
        // may publish (review.md §5). Publishing what was asked for is "publish" above.
        ['GET', '#^/api/reviews$#D', 'edit'],
        ['POST', '#^/api/pages/' . self::PAGE . '/(?:request|withdraw)$#D', 'edit'],
        ['POST', '#^/api/pages/' . self::PAGE . '/reject$#D', 'publish'],
        // The editions (standalone-editions.md §3): listed and made by admins, and the switch, its look
        // first and taking the last one back (§2.3; the switch and its undo ask who one is again). An
        // edition's settings come with the stage after; until then not here.
        ['GET', '#^/api/editions$#D', 'admin'],
        // The editions in brief (ids, names, states, how each is shown), to all signed in: the toolbar's
        // menu to choose the one to edit (edition-switcher.md §4). Each may be opened under /e/<id>/ by all
        // signed in already (standalone-editions.md §0.1); nothing else of the admins' list (Editions::brief).
        ['GET', '#^/api/editions/brief$#D', 'edit'],
        ['POST', '#^/api/editions$#D', 'admin'],
        ['POST', '#^/api/editions/' . self::EDITION . '/switch(?:/preview)?$#D', 'admin'],
        ['POST', '#^/api/editions/undo-switch$#D', 'admin'],
        // Each kept in its own folder: the live one moved to one, and where the site's top sends (§0.5).
        ['POST', '#^/api/editions/(?:folders|top)$#D', 'admin'],
        // An edition's settings, theme and data types, their versions before, and taking one off (§2.3).
        ['GET', '#^/api/editions/' . self::EDITION . '/(?:settings|theme|types)(?:/history)?$#D', 'admin'],
        ['POST', '#^/api/editions/' . self::EDITION . '/(?:settings|theme|types)(?:/restore)?$#D', 'admin'],
        ['POST', '#^/api/editions/' . self::EDITION . '/remove$#D', 'admin'],
        ['POST', '#^/api/editions/' . self::EDITION . '/visibility$#D', 'admin'],
        // An edition renamed: its name tag and the address name of its editor (edition-rename.md §3.1).
        ['POST', '#^/api/editions/' . self::EDITION . '/rename$#D', 'admin'],
        ['GET', '#^/api/users$#D', 'admin'],
        ['POST', '#^/api/users$#D', 'admin'],
        ['POST', '#^/api/users/' . Accounts::NAME . '/(?:role|password|disabled)$#D', 'admin'],
        // A contact form on the published site (FORM_POST), and the messages the forms took: someone's
        // personal data, so for those who publish only, never writers (forms.md §7).
        ['POST', self::FORM_POST, 'open'],
        ['GET', '#^/api/inquiries(?:/\d{1,12}|/count)?$#D', 'publish'],
        ['POST', '#^/api/inquiries/\d{1,12}/(?:read|delete)$#D', 'publish'],
        // Many deleted at once, or all taken out as a CSV file (forms.md §7.2): as the list, for those who publish.
        ['POST', '#^/api/inquiries/(?:delete|export)$#D', 'publish'],
        // Telling people by e-mail that a message came (mail.md §4): where someone's personal data
        // may be sent, so admins only. The list says to editors whether it is on, without the addresses.
        ['GET', '#^/api/inquiries/notify$#D', 'admin'],
        ['POST', '#^/api/inquiries/notify(?:/test|/add)?$#D', 'admin'],
        // The forms' rules (FormRules.php, rules.md): they send the notices and make data from what was
        // typed, so admins only, as the notices' settings. The test sends nothing and makes nothing.
        ['GET', '#^/api/rules$#D', 'admin'],
        // The rules saved, tested, and a plugin's rule turned off or back on (nocode-plugins.md §5.9, A9).
        ['POST', '#^/api/rules(?:/test|/plugin)?$#D', 'admin'],
        // Publishing at a set time (operations.md §2): seen by all who write, set and cancelled as
        // publishing is. Cron's state shows the server's paths, so admins only (operations.md §1).
        ['GET', '#^/api/schedules$#D', 'edit'],
        // The drafts not yet on the site, to publish together (editor-ux.md §3.17).
        ['GET', '#^/api/unpublished$#D', 'publish'],
        ['GET', '#^/api/year-check/\d{4}$#D', 'edit'],
        ['POST', '#^/api/pages/' . self::PAGE . '/(?:schedule|unschedule)$#D', 'publish'],
        ['GET', '#^/api/cron$#D', 'admin'],
        // The limits of time and memory this PHP was found to have, and measuring them again after the
        // server's settings changed (Limits, installer.md §16.1): admins only, as cron's state.
        ['GET', '#^/api/limits$#D', 'admin'],
        ['POST', '#^/api/limits/measure$#D', 'admin'],
        // The backups: listed, taken and put back by admins only (operations.md §3).
        ['GET', '#^/api/backups$#D', 'admin'],
        ['POST', '#^/api/backups$#D', 'admin'],
        ['POST', '#^/api/backups/' . self::BACKUP . '/restore$#D', 'admin'],
        // One taken out (operations.md §3.3): its ticket, then the zip with the ticket (admins only).
        ['POST', '#^/api/backups/' . self::BACKUP . '/download$#D', 'admin'],
        ['GET', '#^/api/backups/download/[0-9a-f]{64}$#D', 'admin'],
        // The site's design: its fonts, seen, drafted, published and taken back by admins (design.md §5).
        ['GET', '#^/api/design$#D', 'admin'],
        ['POST', '#^/api/design/(?:draft|publish|undo-publish)$#D', 'admin'],
        // The site's kind, names, icon and languages, its theme and its data types, seen and changed by
        // admins (SiteAdmin, site-settings.md §2).
        ['GET', '#^/api/(?:settings|theme|types)$#D', 'admin'],
        ['POST', '#^/api/(?:settings|theme|types)$#D', 'admin'],
        // The theme's versions before, and one put back (site-settings.md §6): admins, as the theme.
        ['GET', '#^/api/theme/history$#D', 'admin'],
        ['POST', '#^/api/theme/restore$#D', 'admin'],
        // The data types' versions before, and one put back (site-settings.md §6.2.5): admins, as the types.
        ['GET', '#^/api/types/history$#D', 'admin'],
        ['POST', '#^/api/types/restore$#D', 'admin'],
        // The site's settings' versions before, and one put back (site-settings.md §6.2.6): admins, as the settings.
        ['GET', '#^/api/settings/history$#D', 'admin'],
        ['POST', '#^/api/settings/restore$#D', 'admin'],
        // The site's source as a zip, taken out and put back as drafts (SiteSource, site-export.md §6):
        // every draft and the site's settings at once, so admins only.
        ['GET', '#^/api/site-source$#D', 'admin'],
        ['POST', '#^/api/site-source/(?:export|check|import)$#D', 'admin'],
        // The second step of signing in, and one's own sessions (§10). Someone who must set the second
        // step up first may use only these, ping, signing out and their own password.
        ['GET', '#^/api/account$#D', 'signed-in'],
        // One's language for the admin screens (admin-english.md §4.1): a choice of words, while setting the second step up too.
        ['POST', '#^/api/account/lang$#D', 'signed-in'],
        // Confirming who one is again, before the weighty changes to others' accounts (§10.6).
        ['POST', '#^/api/account/reauth$#D', 'signed-in'],
        ['POST', '#^/api/account/second-factor/(?:begin|confirm|recovery-codes|remove)$#D', 'signed-in'],
        ['POST', '#^/api/account/sessions/(?:' . Accounts::SESSION_ID . '/end|end-others)$#D', 'signed-in'],
        // One's own access keys for AI agents (AccessKeys, mcp.md §3.1): listed, made (who one is
        // confirmed again within ten minutes, as §10.6; not while the second step waits to be set up)
        // and deleted, one's own only. A key's id is AccessKeys::ID written out (the table is read
        // without AccessKeys.php).
        ['GET', '#^/api/account/access-keys$#D', 'signed-in'],
        ['POST', '#^/api/account/access-keys(?:/[0-9a-f]{16}/delete)?$#D', 'signed-in'],
        // An AI agent's way in (Mcp.php, mcp.md §4): open, as the forms' is, since the access key it
        // comes with, never a cookie, says who it is; each of its tools' requests is then gated by its
        // own row here, as the key's owner within the key's scope (asKey). No stream and no session:
        // GET and DELETE are answered 405, as the protocol allows.
        ['POST', '#^/api/mcp$#D', 'open'],
        ['GET', '#^/api/mcp$#D', 'open'],
        ['DELETE', '#^/api/mcp$#D', 'open'],
        ['POST', '#^/api/users/' . Accounts::NAME . '/second-factor$#D', 'admin'],
        // Taking a WordPress export in (WpImport, wp-import.md §6): many pages made from someone else's file, so admins only.
        ['GET', '#^/api/import(?:/runs/[0-9]{1,9})?$#D', 'admin'],
        ['POST', '#^/api/import$#D', 'admin'],
        // The next request of an import in steps, and its cancel (wp-import.md §13): by its mark, admins only.
        ['POST', '#^/api/import/steps/[0-9a-f]{32}(?:/cancel)?$#D', 'admin'],
        // Block markup of the migration plugin's export made components (WpImport, classic-theme-import.md
        // §7 T5): nothing written, as the check before an import; admins only, as the import.
        ['POST', '#^/api/import/blocks$#D', 'admin'],
        // Old addresses sent on (Redirects, redirects.md §5): what the published site answers at addresses
        // it had, so admins only, as the import that makes most of them.
        ['GET', '#^/api/redirects$#D', 'admin'],
        ['POST', '#^/api/redirects/delete$#D', 'admin'],
        // A block theme's header and footer made the site's drafts (WpThemeParts, theme-import.md §11): as the export, admins only.
        ['GET', '#^/api/import/theme-parts$#D', 'admin'],
        ['POST', '#^/api/import/theme-parts$#D', 'admin'],
        // The security status and WebGenEngine's own files (Security.php, security-status.md): admins
        // only. Moving a file aside and back asks the admin to confirm who they are, as §10.6.
        ['GET', '#^/api/security(?:/summary)?$#D', 'admin'],
        ['POST', '#^/api/security/quarantine(?:/[0-9a-f]{16}/restore)?$#D', 'admin'],
        // The lines outside a .htaccess's block of WebGenEngine's, accepted as they are now (§4.8 of
        // security-status.md): the same confirming of who one is.
        ['POST', '#^/api/security/htaccess/accept$#D', 'admin'],
        // The look that the published site refuses scripts (security-status.md §3.2): its two files put
        // and taken away. Not weighty (fixed, harmless files of its own): no confirming again.
        ['POST', '#^/api/security/site-probe(?:/done)?$#D', 'admin'],
        // One's own e-mail address and the notices one takes (mail.md §12): "edit", which every role
        // has, so not before the second step where it is required; how this server sends, for admins.
        ['GET', '#^/api/notices$#D', 'edit'],
        ['POST', '#^/api/notices/(?:address|confirm|choices)$#D', 'edit'],
        ['GET', '#^/api/notices/mail$#D', 'admin'],
        // Passkeys (Passkeys.php, passkey.md §3): signing in with one, and one's own, added and deleted
        // after confirming who one is.
        ['POST', '#^/api/login/passkey(?:/begin)?$#D', 'open'],
        // Signing in with another provider's account (ExternalLogin.php, external-login.md §3): begun
        // here, back at the callback (the one way with a query, answered before the plain paths' check),
        // and who one is confirmed again at the provider by those whose account is its.
        ['POST', '#^/api/login/external/begin$#D', 'open'],
        ['GET', '#^/api/login/external/callback$#D', 'open'],
        ['POST', '#^/api/account/reauth/external$#D', 'signed-in'],
        ['GET', '#^/api/account/passkeys$#D', 'signed-in'],
        ['POST', '#^/api/account/passkeys(?:/begin|/\d{1,9}/delete)?$#D', 'signed-in'],
        // An admin takes someone's passkeys off, the second step staying (passkey.md §2.8).
        ['POST', '#^/api/users/' . Accounts::NAME . '/passkeys$#D', 'admin'],
        // Someone's access keys, seen and deleted one by one by an admin (mcp.md §3.2): none is made for
        // another. The admins' ways are never a key's (AccessKeys::lets), and no tool asks these (MCP_WAYS).
        ['GET', '#^/api/users/' . Accounts::NAME . '/access-keys$#D', 'admin'],
        ['POST', '#^/api/users/' . Accounts::NAME . '/access-keys/[0-9a-f]{16}/delete$#D', 'admin'],
        // What one's AI agents ask one to change (Proposals, mcp.md §5.2): one's own only, listed for the
        // home screen; "done" once the screen's own way changed it, "dismiss" to set it aside. Neither
        // changes the site, and neither is a key's (no tool asks them): the press is a person's.
        ['GET', '#^/api/agent-proposals$#D', 'admin'],
        ['POST', '#^/api/agent-proposals/\d{1,9}/(?:done|dismiss)$#D', 'admin'],
        // WebGenEngine's own updates (Updates.php, updates.md §9): seen and looked for by admins;
        // switching to a version and back asks the admin to confirm who they are, as §10.6.
        ['GET', '#^/api/updates$#D', 'admin'],
        ['POST', '#^/api/updates/(?:check|apply|rollback|keep)$#D', 'admin'],
    ];

    /**
     * The ways an AI agent's tools ask (Mcp::tools(), mcp.md §5), and no other (asKey): a key reaches
     * these alone, whatever its scope and its owner's role, so that a way of the table its scope would
     * let through but no tool asks (a form's messages, a link that shows a draft, an image deleted,
     * who else has a page open) is never a key's, nor one added to the table later until a tool asks it
     * and is put here (the review's information a; one guard more beside the table's and the scope's).
     * [method, the path after the editor's folder]; a page's id as PAGE.
     */
    private const MCP_WAYS = [
        ['GET', '#^/api/(?:ping|pages|deleted-pages|media|terms|schedules|reviews|unpublished)$#D'],
        ['GET', '#^/api/year-check/\d{4}$#D'],
        ['GET', '#^/api/pages/' . self::PAGE . '/(?:draft|versions(?:/\d{1,9})?|impact)$#D'],
        ['POST', '#^/api/pages/' . self::PAGE . '/(?:load|draft|meta|terms|request|withdraw|reject|publish|undo-publish|schedule|unschedule|delete|restore)$#D'],
        // Making a category or tag, and changing one; deleting one (…/delete) is the screen's.
        ['POST', '#^/api/terms(?:/\d{1,9})?$#D'],
    ];

    /**
     * The ways only a key that reads the admins' screens reaches ("manage", mcp.md §2.2), all of them GET:
     * the site's settings, its editions, its people (names and roles), the forms' messages and rules,
     * the plugins, the backups' list, the old addresses, the server's state. Not here, so no key's: a
     * backup's or the source's zip, a link that shows a draft, someone's keys and passkeys.
     */
    private const MCP_MANAGE_WAYS = [
        '#^/api/(?:settings|theme|types)(?:/history)?$#D',
        '#^/api/(?:design|editions|users|rules|plugins|backups|redirects|import|security|updates|cron|limits)$#D',
        '#^/api/editions/' . self::EDITION . '/(?:settings|theme|types)(?:/history)?$#D',
        '#^/api/inquiries(?:/\d{1,12}|/notify)?$#D',
        '#^/api/notices/mail$#D',
    ];

    /**
     * On every answer. PHP's answers are never kept by a cache in front (requirements R6); only the
     * editor's code, the same for everyone, is kept by the browser and asked again (EditorFiles,
     * standalone.md §7.2). None is
     * put in a frame, not even by a page of the editor's own origin: where the site shares it (§8.1
     * B), a published page's Embed could otherwise show the editor, signed in, inside the page
     * (rendering.md §7.2). The editor's own previews are srcdoc frames, which these do not stop.
     *
     * The editor's pages run this server's scripts alone (standalone.md §7.1): packages/editor/ has no
     * script inline, no handler in an attribute, no javascript: and no eval (editor-csp.test.mjs). The
     * previews are srcdoc frames, which take this policy: their stylesheet is inline, with a few style
     * attributes, so styles may be inline. Stylesheets and fonts from elsewhere are the theme's fonts
     * only (Google Fonts, the operator's font.stylesheet): handle() puts their hosts in (policy()); this
     * one, without them, is what an answer would carry without it. Pictures as pages show them (this
     * server's, https addresses) and blob: for one chosen before it is uploaded. Nothing else is
     * fetched, framed, posted to or embedded.
     */
    private const POLICY = EditorFiles::POLICY;
    private const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => self::POLICY,
        'Referrer-Policy' => 'same-origin',
    ];
    /** Google Fonts: the design screen's stylesheets (source/fonts.json's google.css) and the fonts they name. */
    private const GOOGLE_STYLES = 'https://fonts.googleapis.com';
    private const GOOGLE_FONTS = 'https://fonts.gstatic.com';

    /**
     * What the editor shows for a refusal, as the key of its words (words/<language>/auth.json): the
     * editor shows "message" as it is, beside sentences of its own, so each one ends a sentence
     * (wording.md §3.6). Written in the request's language (messageFor; admin-english.md §5).
     */
    private const MESSAGES = [
        'unauthenticated' => 'auth.unauthenticated',
        // One of the root's ways asked from an edition's editor (inEdition()).
        'not-in-edition' => 'auth.not-in-edition',
        // A write under /e/<id>/ of an editor's page opened before the edition was renamed, or before
        // another edition took that id (edition-rename.md §3.3, §3.4).
        'edition-renamed' => 'auth.edition-renamed',
        'edition-changed' => 'auth.edition-changed',
        'edit' => 'auth.edit',
        'publish' => 'auth.publish',
        'admin' => 'auth.admin',
        'login-failed' => 'auth.login-failed',
        'throttled' => 'auth.throttled',
        'wrong-password' => 'auth.wrong-password',
        'invalid-name' => 'auth.invalid-name',
        'invalid-role' => 'auth.invalid-role',
        'exists' => 'auth.exists',
        'no-user' => 'auth.no-user',
        'last-admin' => 'auth.last-admin',
        'self' => 'auth.self',
        'password-short' => 'auth.password-short',
        'password-long' => 'auth.password-long',
        'password-chars' => 'auth.password-chars',
        'bad-request' => 'auth.bad-request',
        'same-origin' => 'auth.same-origin',
        'done' => 'auth.done',
        'no-passphrase' => 'auth.no-passphrase',
        'passphrase-short' => 'auth.passphrase-short',
        'wrong-passphrase' => 'auth.wrong-passphrase',
        'code-needed' => 'auth.code-needed',
        'code-failed' => 'auth.code-failed',
        'enroll' => 'auth.enroll',
        'no-pending' => 'auth.no-pending',
        'no-second-factor' => 'auth.no-second-factor',
        'second-factor-required' => 'auth.second-factor-required',
        'no-session' => 'auth.no-session',
        'current-session' => 'auth.current-session',
        'code-locked' => 'auth.code-locked',
        'reauth' => 'auth.reauth',
        'current-code-failed' => 'auth.current-code-failed',
        // Signing in with another provider's account (external-login.md).
        'external-account' => 'auth.external-account',
        'not-external' => 'auth.not-external',
        'provider' => 'auth.provider',
        // One's access keys (mcp.md §3.1): none of that id of one's own (another's is never said to be
        // there), too many, a name that cannot be one; and a key whose scope a tool's way is beyond (§4.3).
        'no-key' => 'auth.no-key',
        // An admin's own key asked for by the way for others' (§3.2).
        'key-self' => 'auth.key-self',
        'too-many-keys' => 'auth.too-many-keys',
        'invalid-label' => 'auth.invalid-label',
        'key-scope' => 'auth.key-scope',
    ];
    /** The values the words of MESSAGES put in (AccessKeys::MAX and MAX_LABEL written out: the table of words is read without AccessKeys.php). */
    private const MESSAGE_VALUES = ['passphrase-short' => ['min' => self::MIN_PASSPHRASE], 'too-many-keys' => ['max' => 20], 'invalid-label' => ['length' => 40]];
    private const STATUS = ['no-user' => 404, 'exists' => 409, 'last-admin' => 409, 'self' => 409, 'wrong-password' => 409, 'throttled' => 429, 'same-origin' => 409, 'done' => 409, 'no-passphrase' => 409, 'passphrase-short' => 409, 'wrong-passphrase' => 401, 'code-needed' => 401, 'code-failed' => 401, 'enroll' => 403, 'no-pending' => 409, 'no-second-factor' => 409, 'second-factor-required' => 409, 'no-session' => 404, 'current-session' => 409, 'code-locked' => 423, 'current-code-failed' => 409, 'reauth' => 403, 'external-account' => 409, 'not-external' => 409, 'provider' => 502, 'no-key' => 404, 'key-self' => 409, 'too-many-keys' => 409, 'invalid-label' => 400];

    /** The passphrase for the first admin: a file the operator writes, at least this many characters. */
    public const MIN_PASSPHRASE = 20;
    public const PASSPHRASE_FILE = 'first-admin.txt';
    /** Under this key the passphrase's tries are limited; no name can be it. */
    private const SETUP_KEY = '#setup';

    /**
     * The way another provider sends people back to (self::EXTERNAL_CALLBACK, the same; written out so
     * that every request is answered without ExternalLogin.php, which only a server that has one reads).
     */
    public const EXTERNAL_CALLBACK = '/api/login/external/callback';

    /**
     * The ways under /e/<id>/ (standalone-editions.md §2.3): the editor's and the source's files, an
     * edition's images, and its own pages, images, terms, requests, schedules and design, and the list's
     * reads of its pages (the drafts to publish together, a year's check: 2026-12-16). Signing in,
     * the accounts, the forms, the server's ways and the site's settings are the root's only (the
     * settings of an edition come with the editions' own ways). Who else has a page open is the root's
     * only, its beat under pages/ refused as the root's ways are (inEdition).
     */
    private const IN_EDITION = '#^/(?:editor/(?!plugin-ui/)[A-Za-z0-9._/-]*|source/[A-Za-z0-9._/-]*|media/[0-9a-f]{16}\\.(?:jpg|png|gif|webp)'
        . '|api/(?:ping|pages(?:/[A-Za-z0-9._/-]*)?|deleted-pages|unpublished|year-check/[0-9]{4}|media(?:/[A-Za-z0-9._/-]*)?|terms(?:/[0-9/a-z]*)?|reviews|schedules|design(?:/[a-z-]*)?))$#D';

    private const NOT_FOUND = [404, ['Content-Type' => 'text/plain; charset=utf-8'] + self::HEADERS, "not found\n"];

    /** @var list<string> */
    private readonly array $origins;
    /** Whether /e/<id>/ gives the editor's code (the constructor's $editionCode). */
    private readonly bool $editionCode;
    /** @var list<string> */
    private readonly array $hosts;
    private readonly bool $secure;
    private readonly string $cookie;
    /** @var \Closure(): int */
    private \Closure $now;
    /** Who the change being answered is recorded under; null records nothing. */
    private ?string $actor = null;
    /** Whether page_presence is made, this request (editor-ux.md §6.1). */
    private bool $presenceReady = false;
    /** What a request adds to its line of the audit (a plugin's zip taken into the site: what went in; a version
     *  of the theme or the types put back: which); written once, then gone. */
    private ?array $auditMore = null;
    /** The answer the way of the plugins' screens gave in this request (handle() gives it as it is), or null. */
    private ?array $pluginUiReply = null;
    /** Whether the one asking is signed in but must set up the second step before anything else (§10.3). */
    private bool $enroll = false;
    /** The words of this request's answers, in its language (admin-english.md §4.3): never a right. */
    private ?Words $words = null;
    /** The editor's Content-Security-Policy, with the hosts of the themes' fonts (policy()): on every answer. */
    private readonly string $policy;
    /** What an edition's copy of this one is made with (forEdition()): read once by __clone, then gone. */
    private ?array $cloneWith = null;
    /** Before the paths of the record of changes: "/e/<id>" in an edition's copy, so the record says which. */
    private string $auditPrefix = '';
    /**
     * In an edition's copy, what tells that edition from any other (Editions::keyOf, edition-rename.md
     * §3.4): its ping says it; the root's, the one of here (the live one's). Null: none said.
     */
    private ?string $editionKey = null;
    /**
     * What publishing does beyond the pages, kept apart from the ways that share a part with it
     * (standalone-editions.md §2.4, 2026-12-17): the site's .htaccess block (siteBlock: its folder, how
     * the operator set it, the security status's record of it), and the contact forms' check of a page
     * before it is published and their answer pages after. At the root, the root's own. In an edition's
     * copy none (forEdition), but in the live one's (the site at the root) the root's, so that
     * publishing at its address does what publishing at the root does. Never a way: an edition's copy
     * answers only IN_EDITION's (inEdition), and the forms', settings' and security's ways keep their
     * own fields, null there.
     */
    private readonly string $blockDir;
    private readonly bool|string $blockMode;
    private readonly ?Security $blockSecurity;
    private readonly ?Forms $formPages;

    public function __construct(
        private readonly Accounts $accounts,
        private readonly Api $api,
        /** The pages' database, read only to tell whether a page is published */
        private readonly \PDO $db,
        private readonly string $packages,
        private readonly string $siteDir,
        /** @var list<string> where people open the editor, as origins() gives them */
        array $origins,
        /** One JSON line per change (time, actor, path, status), as Front.php; null keeps none */
        private readonly ?string $auditFile = null,
        ?\Closure $now = null,
        /** The editor's sample images beside published pages (not for a blog or a site) */
        private readonly bool $copySamples = true,
        /** The site's theme, which the editor's preview reads as source/theme.json; null is the default one */
        private readonly ?array $theme = null,
        /** The folder the editor is in on its host, such as "/cms" ("" for the root; base()) */
        private readonly string $base = '',
        /**
         * Whether plugins whose scripts run in the visitors' browsers may be turned on: only when the
         * published site is on an origin of its own, or the operator said so in the settings (§8.3)
         */
        private readonly bool $viewerScripts = false,
        /** The operator's passphrase for the first admin (PASSPHRASE_FILE); null: none from the screen */
        private readonly ?string $passphraseFile = null,
        /**
         * Addresses (paths on this host) the setup page fetches to see that WebGenEngine's own files
         * are refused, when they are inside the public folder (requirements R7); shown only to whoever
         * has the passphrase, since they name the folder
         *
         * @var list<string>
         */
        private readonly array $probes = [],
        /** The site's .htaccess block: "auto" (only over no scripts), true (always), false (never). §8.2 */
        private readonly bool|string $siteHtaccess = 'auto',
        /**
         * Folders not looked into for a site's own scripts: the editor's public folder and
         * WebGenEngine's, which may be inside the site's
         *
         * @var list<string>
         */
        private readonly array $siteHtaccessSkip = [],
        /** The site's contact forms (forms.md); null where none can be sent (no site address) */
        private readonly ?Forms $forms = null,
        /**
         * Whether everyone must sign in with a second step (§10): someone without it may only set it
         * up. The entry makes it so unless the operator says otherwise (requirements R6)
         */
        private readonly bool $secondFactorRequired = false,
        /** The operator's file of names whose second step is taken off (§10.6); null: none */
        private readonly ?string $secondFactorResetFile = null,
        /** The site's settings, theme and data types from the screen (site-settings.md); null: those ways are not here */
        private readonly ?SiteAdmin $siteAdmin = null,
        /**
         * The site's plugins, the same Api has (plugins.md §9): those that are WGE's own (their bytes
         * checked) are turned on where the site shares the editor's origin too (§8.3); null: none
         */
        private readonly ?Plugins $plugins = null,
        /** The site's source as a zip, taken out and put back (site-export.md); null: those ways are not here */
        private readonly ?SiteSource $siteSource = null,
        /** Taking a WordPress export in (wp-import.md); null: those ways answer 404 */
        private readonly ?WpImport $wpImport = null,
        /** The security status (security-status.md); null: those ways answer 404 */
        private readonly ?Security $security = null,
        /** E-mail to the people who sign in here: their addresses, a sign-in from a new browser, requests to publish (mail.md §12); null: none */
        private readonly ?Notices $notices = null,
        /** Signing in with a passkey, and one's own (passkey.md); null: those ways are not here */
        private readonly ?Passkeys $passkeys = null,
        /** WebGenEngine's own updates (updates.md); null: those ways answer 404 */
        private readonly ?Updates $updates = null,
        /** The forms' rules (rules.md), with the forms; null: those ways answer 404 */
        private readonly ?FormRules $rules = null,
        /** A block theme's header and footer made the site's drafts (theme-import.md §11); null: that way answers 404 */
        private readonly ?WpThemeParts $themeParts = null,
        /** A plugin as a zip, taken out and added from the screen (nocode-plugins.md §4.3, §4.4); null: those ways answer 404 */
        private readonly ?PluginFiles $pluginFiles = null,
        /** Signing in with another provider's account (external-login.md); null: those ways answer 404 */
        private readonly ?ExternalLogin $externalLogin = null,
        /** Why the contact forms are off when they are ('no-site-url': no site's address set); their ways' 404 says it */
        private readonly ?string $formsOff = null,
        /** A plugin's zip taken into the site (nocode-plugins.md §4.9); null: no such way (404) */
        private readonly ?PluginAdopt $pluginAdopt = null,
        /**
         * More themes whose fonts the editor's screens load, beside $theme: theme.json's own while a
         * design is live (the design screen shows its fonts, design.md). Their font.stylesheet's hosts
         * are let in by the editor's policy (policy())
         *
         * @var list<array<string, mixed>|null>
         */
        array $fontThemes = [],
        /** The public site's address (siteUrl): an http:// one's origin is let in for pictures (policy()) */
        ?string $siteUrl = null,
        /**
         * The installer's record of the time limit (Limits; installer.md §16.1): where it could not be
         * extended and is short, a backup's ticket says a large one may be cut off. Null: nothing said.
         */
        private readonly ?Limits $limits = null,
        /**
         * The editions (standalone-editions.md §2): the one /e/<id>/ names, opened when asked, as
         * ['api', 'db', 'siteDir', 'theme', 'copySamples', 'state', 'folder', 'private', 'key' (what tells
         * it from any other, edition-rename.md §3.4), and the live one's 'forms'] (forEdition); a string
         * says why it cannot be
         * opened; null: no such edition. Null here: no /e/ at all (a server without editions, as before).
         *
         * @var (\Closure(string): (array<string, mixed>|string|null))|null
         */
        private readonly ?\Closure $edition = null,
        /**
         * The ways of the editions themselves (GET and POST /api/editions…, standalone-editions.md §3):
         * [status, body], or null where the way is not here (404). Null: none of them.
         *
         * @var (\Closure(string, string, string, array<string, string>): (array{0: int, 1: array<string, mixed>}|null))|null
         */
        private readonly ?\Closure $editions = null,
        /** The edition this one answers for, said by ping (id, label, state, key: edition-rename.md §3.4); null: none said, as before. */
        private readonly ?array $here = null,
        /**
         * The database of the people and their sessions, where it is not $db: after a switch of editions
         * the site at the root is the live edition's own, the people stay in the first's
         * (standalone-editions.md §2.4). Who has a page open is kept there. Null: $db, as before.
         */
        private readonly ?\PDO $people = null,
        /**
         * A private edition's pages, for whoever is signed in (standalone-editions.md §3): given the id,
         * the rest of the way after /view/<id>/, the way's base and the method, the file's answer, or null
         * where no edition by that id is private (404). Null: no /view/ at all.
         *
         * @var (\Closure(string, string, string, string): (array{0: int, 1: array<string, string>, 2: string}|null))|null
         */
        private readonly ?\Closure $view = null,
        /**
         * Where the site the screens edit is an edition seen at an address of its own (editions.md
         * §14.11, standalone-editions.md §0.6, §0.7): its folder, that host's root. The site's folder is
         * then the site's top, another host's root, and its block says nothing of the edition's page
         * for addresses not found nor of its old addresses (Api says them from that host's "/"): the
         * edition's 301 lines go to the block of its own folder's .htaccess. Null: as before.
         */
        private readonly ?string $siteAwayDir = null,
        /**
         * The old ids of the editions renamed (edition-rename.md §3.3): given one that no edition has,
         * the id now of the edition it is sent on to, or null (none: 404 as before). Null: none at all.
         *
         * @var (\Closure(string): ?string)|null
         */
        private readonly ?\Closure $renamed = null,
        /**
         * Whether /e/<id>/ gives the editor's code (EditorFiles, standalone.md §7.2): the entry says it
         * as it did before reading the database (EditorFiles::editionsAt), so that the two answer alike.
         * Null: where there are editions ($edition).
         */
        ?bool $editionCode = null,
        /**
         * The access keys people give their AI agents, in the people's database (mcp.md): their ways
         * under /api/account/access-keys and the way in at /api/mcp (Mcp.php). Null: those answer 404.
         */
        private readonly ?AccessKeys $accessKeys = null,
        /** What AI agents ask an admin to change (mcp.md §5.2), beside the access keys. Null: no such tools, and 404. */
        private readonly ?Proposals $proposals = null,
    ) {
        $this->editionCode = $editionCode ?? $edition !== null;
        if ($origins === [] || self::origins(implode(',', $origins)) !== $origins) {
            throw new \InvalidArgumentException('origins must be as Standalone::origins() gives them');
        }
        if (self::base($base) !== $base) {
            throw new \InvalidArgumentException('base must be as Standalone::base() gives it');
        }
        $this->origins = $origins;
        $this->hosts = array_map(self::hostOf(...), $origins);
        $this->secure = str_starts_with($origins[0], 'https://');
        // __Host-: kept only from https, for this host and path "/" (no other host can set it). In a
        // folder the path is the folder's, which __Host- does not allow: __Secure- keeps the rest.
        $this->cookie = !$this->secure ? 'wge-session' : ($base === '' ? '__Host-wge-session' : '__Secure-wge-session');
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->policy = self::policy([$theme, ...$fontThemes], $siteUrl);
        $this->blockDir = $siteDir;
        $this->blockMode = $siteHtaccess;
        $this->blockSecurity = $security;
        $this->formPages = $forms;
    }

    /**
     * The editor's Content-Security-Policy (standalone.md §7.1) for the themes whose fonts its screens
     * load: POLICY, with stylesheets from Google Fonts and the hosts of each font.stylesheet (a string or
     * a list), and fonts from Google's. Only an https origin is taken from an address (never its path,
     * which may hold ";"); anything else is passed over (the renderer refuses such a theme anyway). With
     * a stylesheet not Google's, fonts from any https address: a stylesheet names its fonts' hosts itself.
     *
     * @param list<mixed> $themes
     */
    public static function policy(array $themes, ?string $siteUrl = null): string
    {
        // The public site's origin where it is http:// (an https one is in "https:" already): the
        // security screen's check of the public folder loads pictures from it (security.mjs). That one
        // origin only, and only in its plain form (the night's e2e, e2e-checks.md §1.4 の 3).
        $site = $siteUrl === null ? null : self::originOf($siteUrl);
        $images = $site !== null && preg_match('#^http://[a-z0-9.-]+(?::[0-9]{1,5})?$#D', $site) === 1 ? " {$site}" : '';
        $styles = [self::GOOGLE_STYLES];
        foreach ($themes as $theme) {
            $sheets = is_array($theme) && is_array($theme['font'] ?? null) ? ($theme['font']['stylesheet'] ?? []) : [];
            foreach (is_array($sheets) ? $sheets : [$sheets] as $href) {
                if (is_string($href) && preg_match('#^(https://[a-z0-9.-]+(?::[0-9]+)?)/#D', $href, $m) === 1 && !in_array($m[1], $styles, true)) {
                    $styles[] = $m[1];
                }
            }
        }
        $fonts = count($styles) > 1 ? 'https:' : self::GOOGLE_FONTS;
        return str_replace(["style-src 'self' 'unsafe-inline';", "font-src 'self';", "img-src 'self' blob: https:;"], ["style-src 'self' 'unsafe-inline' " . implode(' ', $styles) . ';', "font-src 'self' {$fonts};", "img-src 'self' blob: https:{$images};"], self::POLICY);
    }

    /**
     * The folder from a setting such as "/cms/" or "cms": "/cms", or "" for the root. Null when it is
     * not plain names (letters, digits, ".", "_", "-") separated by "/", or when it ends as an edition's
     * way does (e/<id>): the editor would take its own pages for an edition's, and ask the root's ways
     * (who one is again, with the password) above the folder (edition-rename.md §9.4).
     */
    public static function base(string $setting): ?string
    {
        return EditorPlace::base($setting);
    }

    /**
     * Where the editor is, from its address such as "https://example.com/cms/": [origin, base].
     * Null when it is not an address origins() and base() accept (no query, no fragment).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function editorAt(string $url): ?array
    {
        return EditorPlace::editorAt($url);
    }

    /** The origin of an address (such as the published site's) as browsers write it, or null. */
    public static function originOf(string $url): ?string
    {
        if (preg_match('#^(https?)://([a-z0-9.-]+|\[[0-9a-f:.]+\])(?::(\d{1,5}))?(?:[/?\#]|$)#i', trim($url), $m) !== 1) {
            return null;
        }
        $scheme = strtolower($m[1]);
        $port = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;
        return $scheme . '://' . strtolower($m[2]) . ($port !== null && $port !== ($scheme === 'https' ? 443 : 80) ? ':' . $port : '');
    }

    /**
     * The contact forms' ways (their messages, notices and rules) when the forms are off: 404, with why
     * when it is known, so that a screen can say it (classic-theme-import.md §3.12, 5).
     *
     * @return array<string, mixed>
     */
    private function formsOffReply(): array
    {
        if ($this->formsOff === 'no-site-url') {
            return ['ok' => false, 'reason' => 'no-site-url', 'message' => Words::say('site.no-url')];
        }
        return ['ok' => false, 'reason' => 'not-found'];
    }

    /**
     * Whether the published site is on an origin apart from all of the editor's: only then do
     * scripts on its pages stay out of the editor (foundation.md §1). No site address: not apart.
     * The safe side (2026-12-09, standalone.md §8.3): an address that differs only in http or https,
     * a "www." in front or a "." at the end of the host, is taken as the same, since one host often
     * serves both alike, and the site's pages would then run on the editor's origin too.
     *
     * @param list<string> $origins the editor's
     */
    public static function siteApart(?string $siteUrl, array $origins): bool
    {
        $site = $siteUrl === null ? null : self::originOf($siteUrl);
        if ($site === null) {
            return false;
        }
        foreach ($origins as $origin) {
            $editor = self::originOf($origin);
            if ($editor === null || self::looseOrigin($editor) === self::looseOrigin($site)) {
                return false;
            }
        }
        return true;
    }

    /** An origin without its scheme, a "www." in front and a "." at the end of the host: example.com:8080 for http://www.example.com.:8080. */
    private static function looseOrigin(string $origin): string
    {
        return (string) preg_replace(['#^https?://#', '#^www\.#', '#\.(?=:\d+$|$)#D'], '', $origin);
    }

    /**
     * The request's headers with lower-case names, from getallheaders() where the server has it and
     * from $_SERVER where it has not (CGI and FastCGI on some servers): HTTP_X_WGE_REQUEST becomes
     * x-wge-request, and the body's type, which has no HTTP_, content-type.
     *
     * @param array<string, mixed> $server
     * @param array<string, string>|false|null $all
     * @return array<string, string>
     */
    public static function headersFrom(array $server, array|false|null $all): array
    {
        return EditorPlace::headersFrom($server, $all);
    }

    /**
     * Where people open the editor, from a setting such as "https://cms.example.com" (several are
     * separated by commas), each as the browser sends it in Origin: lower case, no default port.
     * http:// is for this machine only (127.0.0.1, localhost, [::1]): elsewhere a password would
     * travel unencrypted. Null when the setting is not that.
     *
     * @return list<string>|null
     */
    public static function origins(string $setting): ?array
    {
        return EditorPlace::origins($setting);
    }

    /** The Host header a browser sends for an origin. */
    public static function hostOf(string $origin): string
    {
        return EditorPlace::hostOf($origin);
    }

    /** @return list<string> */
    public function hosts(): array
    {
        return $this->hosts;
    }

    /**
     * The answer, with the editor's policy for the site's fonts (policy()): the one place it is put on
     * every answer (the rest of HEADERS is there already).
     *
     * @param string $target the request target as received (path and query, not decoded)
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string|\Closure(): void} the body, or what writes it (the CSV of the messages)
     */
    public function handle(string $method, string $target, #[\SensitiveParameter] string $body, array $headers): array
    {
        $this->pluginUiReply = null;
        // Its header, else its cookie, else the browser's, each only when it is ja or en: it picks
        // the words of "message" and nothing else (admin-english.md §3.3, §4.3).
        $this->words = Words::forRequest($headers);
        $before = Words::speak($this->words);
        try {
            $reply = $this->respond($method, $target, $body, $headers);
        } finally {
            Words::speak($before);
        }
        // The editor's code (EditorFiles): as the entry answers it before reading anything, with the
        // policy without the theme's fonts (standalone.md §7.2).
        if (($reply[1]['Cache-Control'] ?? null) === EditorFiles::CACHE) {
            return $reply;
        }
        // Under the way of the plugins' screens (plugin-admin-ui.md §1.3, §1.5), judged on the target as
        // received (the folder's base, a query, escapes), in any case of its letters (a server whose
        // files' names take any case would give /editor/Plugin-UI/… as the editor's files): the way's own
        // answer, or its 404, with the way's headers alone. Never the editor's (its CSP would undo the
        // sandbox), never a 3xx.
        $raw = strtolower($target);
        $base = strtolower($this->base);
        if (str_starts_with($raw, $base . '/editor/plugin-ui/')) {
            return $this->pluginUiReply ?? PluginUi::notFound($this->requestOrigin($headers));
        }
        // A draft shown by a link (editor-ux.md §3.15): its own headers (Api::PREVIEW_HEADERS, a sandbox
        // without scripts), never the editor's policy, which would let its scripts and frames run. An
        // answer refused before it (another host) has the editor's headers, which allow no less.
        if (str_starts_with($raw, $base . '/preview/')) {
            return $reply;
        }
        // A private edition's page (standalone-editions.md §3): on the editor's origin, with its cookie,
        // so it runs no script at all, sends no form and is framed by nothing; its pictures, styles and
        // fonts load as on the site.
        if ($this->view !== null && preg_match('#^' . preg_quote($base, '#') . '/view/#', $raw) === 1) {
            $reply[1]['Content-Security-Policy'] = self::VIEW_POLICY;
            return $reply;
        }
        $reply[1]['Content-Security-Policy'] = $this->policy;
        // The page that frames a screen (§1.2, §9.1): its frames go to the way only, never elsewhere on
        // this origin. Failing to narrow it fails the page, never the guard.
        if (explode('?', $raw, 2)[0] === $base . '/editor/plugin-ui.html') {
            $reply[1]['Content-Security-Policy'] = PluginUi::pagePolicy($this->policy, $this->requestOrigin($headers), $this->base)
                ?? throw new \LogicException('the editor\'s policy has no single frame-src \'self\' to narrow');
        }
        return $reply;
    }

    /** The editor's origin a request came to (by its Host; the first where it is none of them). */
    private function requestOrigin(array $headers): string
    {
        return $this->origins[(int) array_search(strtolower($headers['host'] ?? ''), $this->hosts, true)];
    }

    /**
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function respond(string $method, string $target, #[\SensitiveParameter] string $body, array $headers): array
    {
        $this->actor = null;
        $this->enroll = false;
        // The operator's file, for someone who lost both their phone and their recovery codes (§10.6).
        if ($this->secondFactorResetFile !== null) {
            foreach ($this->accounts->resetFromFile($this->secondFactorResetFile) as $name) {
                $this->notices?->forgetDevices($name);
                $this->record('#operator', '/api/users/' . $name . '/second-factor', 200);
            }
        }
        // Only the names it is set up for: another name pointed at this server (DNS rebinding) is refused.
        if (!in_array(strtolower($headers['host'] ?? ''), $this->hosts, true)) {
            return $this->refused($target, 403, 'forbidden');
        }
        // In a folder ("/cms"), only what is under it is the editor's; the table reads the rest of the path.
        if ($this->base !== '') {
            if ($target === $this->base) {
                return [302, ['Location' => $this->base . '/editor/'] + self::HEADERS, ''];
            }
            if (!str_starts_with($target, $this->base . '/')) {
                return self::NOT_FOUND;
            }
            $target = substr($target, strlen($this->base));
        }
        // The provider's answer comes back with a query (external-login.md §3): the one way that has one,
        // answered here, before the plain paths' check, with no session's cookie read (none comes).
        if ($method === 'GET' && ($target === self::EXTERNAL_CALLBACK || str_starts_with($target, self::EXTERNAL_CALLBACK . '?'))) {
            return $this->externalCallback((string) substr($target, strlen(self::EXTERNAL_CALLBACK) + 1), $headers);
        }
        // Plain paths only, as Front.php: no query, no escapes, no dot segments.
        if (preg_match('#^/[A-Za-z0-9._/-]*$#D', $target) !== 1 || str_contains($target, '..') || str_contains($target, '//')) {
            return self::NOT_FOUND;
        }
        // The editor's code, the same for everyone (standalone.md §7.2): as the entry gives it before it
        // reads anything else, so with no cookie read, no session touched and none forgotten. Under
        // /e/<id>/ too, whatever the id: an edition's editor reads its modules there (standalone-editions.md
        // §2.3). A file not there goes on as before.
        $code = EditorFiles::answer($this->packages, $method, $target, $headers, $this->editionCode);
        if ($code !== null) {
            return $code;
        }
        // A private edition's pages (standalone-editions.md §3): to whoever is signed in, whatever their role.
        if ($this->view !== null && preg_match('#^/view/(' . self::EDITION . ')(/.*)?$#D', $target, $v) === 1) {
            return $this->viewed($v[1], $v[2] ?? '', $method, $headers);
        }
        // An edition's own ways (standalone-editions.md §2.3): only where the server keeps editions.
        if ($this->edition !== null && preg_match('#^/e/(' . self::EDITION . ')(/.*)$#D', $target, $e) === 1) {
            return $this->inEdition($e[1], $e[2], $method, $body, $headers);
        }
        $route = self::routeOf($method, $target);
        if ($route === null) {
            return $this->refused($target, 403, 'forbidden');
        }
        // A contact form (FORM_POST): before the editor's own checks, and with no cookie (forms.md §3).
        if ($method === 'POST' && preg_match(self::FORM_POST, $target, $m) === 1) {
            return $this->forms === null ? $this->refused($target, 403, 'forbidden')
                : [303, ['Location' => $this->forms->receive($m[1], $m[2], $body, $headers), 'Content-Type' => 'text/plain; charset=utf-8'] + self::HEADERS, ''];
        }
        // An AI agent's way in (mcp.md §4), every method of it: as the forms', before the editor's own
        // checks (its header and JSON, fromHere) and before any cookie is read. Who it is comes with its
        // access key alone: a cookie is never read nor set there, so that a browser's session never
        // stands for an agent, nor a page elsewhere for the session (§2: CSRF).
        if ($target === '/api/mcp') {
            return $this->mcp($method, $body, $headers);
        }
        // A change must come from the editor's own pages (server.md §2.2, standalone.md §4).
        if ($method === 'POST' && !$this->fromHere($headers)) {
            return $this->refused($target, 403, 'forbidden');
        }
        $token = self::cookieOf($headers['cookie'] ?? '', $this->cookie);
        // The editor's beat and the list's reading every minute (editor-ux.md §6.1): read without
        // counting the session as used (a screen left open never keeps it from its two hours left
        // alone); the beat kept out of the record of changes (a line every 30 s), as it changes
        // nothing of the site.
        $beat = $method === 'POST' && preg_match(self::PRESENCE, $target) === 1;
        // Nor by a page of the editor's opened or read again, nor what it reads beside its code (the
        // theme): a screen left open keeps its session by its pings and its API's (standalone.md §7.2).
        // One that is over is still forgotten (below).
        $quiet = $beat || ($method === 'GET' && ($target === '/api/presence' || preg_match('#^/(?:editor|source)/#', $target) === 1));
        $account = $token === null ? null : $this->accounts->session($token, !$quiet);
        $reply = $this->gated($method, $target, $body, $headers, $route, $token, $account, !$beat);
        // A session that is over is forgotten by the browser too.
        if ($token !== null && $account === null && !isset($reply[1]['Set-Cookie'])) {
            $reply[1]['Set-Cookie'] = $this->cookieFor('');
        }
        // The saves that write every published page again (the entry lifts the time limit for them):
        // where it could not be lifted and is short, the answer says the rewrite may stop halfway on a
        // large site (installer.md §16.1, 2026-12-13). The screens show it after their own words.
        if ($method === 'POST' && $reply[0] === 200 && preg_match('#^/api/' . self::LONG_WRITES . '$#D', $target) === 1 && ($short = $this->limits?->cutShort()) !== null) {
            $said = is_string($reply[2]) ? json_decode($reply[2], true) : null;
            if (is_array($said) && ($said['ok'] ?? null) === true) {
                $reply[2] = json_encode($said + ['timeLimit' => ['seconds' => $short, 'note' => Words::say('site.time-limit.rewrite', ['seconds' => $short])]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
        }
        return $reply;
    }

    /**
     * The one gate past the table (mcp.md §4.3): what the way's row needs (a published page's, its
     * fourth value), the second step to set up first, the role, then answer() and its after-work, and
     * the record of changes. The editor's requests come here with their session (respond()), an AI
     * agent's tools' with its access key's owner and the key ($key, asKey()), so that a tool's request
     * is answered and refused exactly as the same request from the editor would be, and a key adds
     * nothing: what it passes is both its scope's (AccessKeys::lets) and the owner's role's.
     *
     * @param array<string, string> $headers lower-case names
     * @param array{0: string, 1: string, 2: string, 3?: string} $route the row of ROUTES
     * @param bool $recorded whether a POST is written to the record of changes (not the editor's beat)
     * @param array{id: string, scope: string}|null $key the access key the request came with; null: a session's
     * @return array{0: int, 1: array<string, string>, 2: string|\Closure(): void}
     */
    private function gated(string $method, string $target, #[\SensitiveParameter] string $body, array $headers, array $route, #[\SensitiveParameter] ?string $token, ?array $account, bool $recorded, ?array $key = null): array
    {
        $need = isset($route[3]) && $this->isLive($target) ? $route[3] : $route[2];
        if ($method === 'POST' && $account !== null && $recorded) {
            $this->actor = $account['name'];
        }
        // Another provider's account passed that provider's second step instead (external-login.md §6.1).
        $this->enroll = $account !== null && $this->mustEnroll($account);
        if ($need !== 'open' && $account === null) {
            $reply = $this->refused($target, 401, 'unauthenticated');
        } elseif ($this->enroll && $need !== 'open' && $need !== 'signed-in') {
            // Signed in with the password only, where the second step is required: nothing but setting it up.
            $reply = self::json(403, ['ok' => false, 'reason' => 'enroll', 'enroll' => true] + $this->messageFor('enroll'));
        } elseif ($need !== 'open' && $need !== 'signed-in' && !in_array($need, $account['can'], true)) {
            $reply = self::json(403, ['ok' => false, 'reason' => 'forbidden', 'need' => $need] + $this->messageFor($need));
        } elseif ($key !== null && !AccessKeys::lets($key['scope'], $method, $need, $key['manage'] ?? false)) {
            // The owner may, the key may not (its scope; one's account and the admins' ways never by a key).
            $reply = self::json(403, ['ok' => false, 'reason' => 'forbidden', 'need' => $need, 'scope' => $key['scope']] + $this->messageFor('key-scope'));
        } else {
            try {
                $reply = $this->answer($method, $target, $body, $headers, $token, $account);
            } catch (BodyTooLarge) {
                // A body input() does not decode (it would take far more than its bytes): as the save API says one.
                $reply = $this->failed('too-large', 413);
            }
        }
        if ($method === 'POST' && $this->actor !== null) {
            if ($key !== null) {
                // A change an AI agent made with an access key (mcp.md §2): whose key it was is the actor,
                // which key the record says, so that what one did is told from its owner's own.
                $this->auditMore = ($this->auditMore ?? []) + ['via' => 'mcp:' . $key['id']];
            } elseif (preg_match('/^plugin:(' . Plugins::ID . ')$/D', $headers['x-wge-via'] ?? '', $via) === 1) {
                // A change a plugin's screen asked for (plugin-admin-ui.md §2.3): the editor's code says so, and
                // the record says it. A mark, not a guard: any code of the editor's origin could send it. A
                // plugin's id only (Plugins::ID); anything else is not written.
                $this->auditMore = ($this->auditMore ?? []) + ['via' => 'plugin:' . $via[1]];
            }
            $this->record($this->actor, $target, $reply[0]);
        }
        return $reply;
    }

    /**
     * POST /api/mcp (Mcp.php, mcp.md §4), and its GET and DELETE: 405 (no stream, no session). Its
     * answers carry this server's headers (no-store, never framed) and never a cookie; JSON-RPC's own,
     * never the save API's form ("wge").
     *
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function mcp(string $method, #[\SensitiveParameter] string $body, array $headers): array
    {
        if ($method !== 'POST') {
            return [405, ['Allow' => 'POST', 'Content-Type' => 'text/plain; charset=utf-8'] + self::HEADERS, ''];
        }
        if ($this->accessKeys === null) {
            return [404, ['Content-Type' => 'application/json; charset=utf-8'] + self::HEADERS, '{"jsonrpc":"2.0","error":{"code":-32000,"message":"not-found","data":{"reason":"not-found"}}}'];
        }
        require_once __DIR__ . '/Mcp.php';
        $host = strtolower($headers['host'] ?? '');
        $mcp = new Mcp(
            $this->accessKeys,
            $this->origins,
            // The words of its refusals before the key's owner is known: by the request's header or its
            // Accept-Language, never a cookie (none is read here, not even the language's).
            Words::forRequest(array_diff_key($headers, ['cookie' => true])),
            mustEnroll: fn (array $account): bool => $this->mustEnroll($account),
            call: fn (array $account, array $key, string $method, string $path, ?array $input): array => $this->asKey($account, $key, $host, $method, $path, $input),
            packages: $this->packages,
            theme: $this->theme,
            version: class_exists(Updates::class, false) ? Updates::VERSION : '',
            proposals: $this->proposals === null ? null : $this->proposalOf(...),
        );
        [$status, $more, $out] = $mcp->handle($body, $headers);
        return [$status, $more + ($out === '' ? [] : ['Content-Type' => 'application/json; charset=utf-8']) + self::HEADERS, $out];
    }

    /**
     * One request of an AI agent's tool (mcp.md §4.3): $method $path with $input as its JSON body, as
     * $account (the key's owner, their role read now) with $key, through gated() as the editor's own
     * requests go. No cookie goes with it; its headers are only the Host checked for this request, the
     * editor's mark and type (the save API asks them of every write), and the owner's language where
     * they chose one (none, Japanese: admin-english.md §4.1). [status, the answer's JSON (an object)].
     *
     * @param array{name: string, role: string, can: list<string>} $account
     * @param array{id: string, scope: string} $key
     * @return array{0: int, 1: string}
     */
    private function asKey(array $account, array $key, string $host, string $method, string $path, ?array $input): array
    {
        // Only a plain way of the table, as respond() asks of every request (Mcp builds them from ids it
        // checked), and only one the tools ask (MCP_WAYS).
        $route = self::routeOf($method, $path);
        $listed = false;
        foreach (self::MCP_WAYS as [$wayMethod, $way]) {
            $listed = $listed || ($wayMethod === $method && preg_match($way, $path) === 1);
        }
        // The admins' screens, read by a key made to (mcp.md §2.2), and by no other.
        foreach ($method === 'GET' && ($key['manage'] ?? false) === true ? self::MCP_MANAGE_WAYS : [] as $way) {
            $listed = $listed || preg_match($way, $path) === 1;
        }
        if ($route === null || !$listed || preg_match('#^/api/[A-Za-z0-9._/-]*$#D', $path) !== 1 || str_contains($path, '..') || str_contains($path, '//')) {
            return [403, '{"ok":false,"reason":"forbidden"}'];
        }
        $lang = $this->accounts->langOf($account['name']);
        $headers = ['host' => $host, 'x-wge-request' => '1', 'content-type' => 'application/json'] + ($lang === 'auto' ? [] : [Words::HEADER => $lang]);
        $this->words = Words::forRequest($headers);
        // (Named in $headers where they chose one: Api says its words in it. handle() puts back what was.)
        Words::speak($this->words);
        // Each request on its own, as respond() begins one: a tool may make two (create_page, unpublish_page).
        $this->actor = null;
        $this->auditMore = null;
        $this->enroll = false;
        $reply = $this->gated($method, $path, $input === null ? '' : json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $headers, $route, null, $account, true, $key);
        // Every way a tool asks answers JSON; anything else (a file, a stream) is never handed on.
        return [$reply[0], is_string($reply[2]) && str_starts_with($reply[1]['Content-Type'] ?? '', 'application/json') ? $reply[2] : '{"ok":false,"reason":"not-json"}'];
    }

    /**
     * What Mcp's tools do with an admin's waiting changes (Proposals, mcp.md §5.2): "add" ($input: kind,
     * wanted, note), "list", "drop" ($input: id). Only for an admin's key that reads the admins' screens
     * (its tools are listed to no other; asked again here). Nothing of the site changes; what was put
     * there or taken back is in the record of changes, with the key.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function proposalOf(string $do, array $account, array $key, array $input = []): array
    {
        if (!in_array('admin', $account['can'], true) || ($key['manage'] ?? false) !== true || ($do !== 'list' && $key['scope'] === 'read')) {
            return [403, ['ok' => false, 'reason' => 'forbidden']];
        }
        if ($do === 'list') {
            return [200, ['ok' => true, 'proposals' => $this->proposals->list($account['name'])]];
        }
        if ($do === 'drop') {
            $gone = $this->proposals->drop($account['name'], $input['id']);
            $this->auditMore = ['via' => 'mcp:' . $key['id']];
            $this->record($account['name'], "/api/agent-proposals/{$input['id']}/withdraw", $gone ? 200 : 404);
            return $gone ? [200, ['ok' => true]] : [404, ['ok' => false, 'reason' => 'not-found', 'message' => 'No such change is waiting: list_proposals lists them.']];
        }
        $added = $this->proposals->add($account['name'], $key['id'], $input['kind'], $input['wanted'], $input['note']);
        $this->auditMore = ['via' => 'mcp:' . $key['id'], 'kind' => $input['kind']];
        $this->record($account['name'], '/api/agent-proposals', is_array($added) ? 200 : 409);
        return is_array($added) ? [200, ['ok' => true, 'proposal' => $added]] : [409, ['ok' => false, 'reason' => $added, 'message' => match ($added) {
            'same' => 'The same change is waiting already (list_proposals).',
            'too-many' => 'Too many changes are waiting (' . Proposals::MAX . '): the owner presses or sets some aside first, or withdraw_proposal takes back one.',
            default => 'The change is too large.',
        }]];
    }

    /**
     * One's own access keys (mcp.md §3.1): GET lists them, with the scopes one may choose and where an
     * agent connects; POST makes one, its key in the answer this once; …/{id}/delete takes one of one's
     * own away (another's: 404, as one not there).
     *
     * @param array<string, string> $headers lower-case names
     */
    private function accessKeysWay(string $method, string $target, #[\SensitiveParameter] string $body, array $headers, #[\SensitiveParameter] string $token, array $account): array
    {
        if ($this->accessKeys === null) {
            return self::json(404, ['ok' => false, 'reason' => 'not-found']);
        }
        $name = $account['name'];
        if ($method === 'GET') {
            // Where the agent connects: the editor's origin this request came to, its folder and the way.
            return self::json(200, ['ok' => true, 'keys' => $this->accessKeys->list($name), 'scopes' => AccessKeys::scopesFor($account['can']), 'mayManage' => AccessKeys::mayManage($account['can']), 'endpoint' => $this->requestOrigin($headers) . $this->base . '/api/mcp', 'max' => AccessKeys::MAX]);
        }
        if (preg_match('#^/api/account/access-keys/(' . AccessKeys::ID . ')/delete$#D', $target, $m) === 1) {
            return $this->accessKeys->delete($name, $m[1]) ? self::json(200, ['ok' => true]) : $this->failed('no-key', 404);
        }
        if ($target !== '/api/account/access-keys') {
            return self::NOT_FOUND;
        }
        // A key passes the password and the second step: not made by one who must set the second step
        // up first (§10.3), nor from a screen left open (who one is confirmed again within ten minutes,
        // §10.6; another provider's account confirms it there, external-login.md §7). Its fields are
        // looked at first, so that a mistyped name is said before the password is asked again.
        if ($this->mustEnroll($account)) {
            return self::json(403, ['ok' => false, 'reason' => 'enroll', 'enroll' => true] + $this->messageFor('enroll'));
        }
        $input = self::input($body);
        $problem = $input === null ? 'bad-request' : AccessKeys::problemWith($account['can'], $input['label'] ?? null, $input['scope'] ?? null, $input['days'] ?? null, $input['manage'] ?? false);
        if ($problem !== null) {
            return $this->failed($problem, 400);
        }
        if (!$this->accounts->identityConfirmed($token)) {
            return $this->failed('reauth', 403);
        }
        // What the notice below needs is read before the key is made: once it is, nothing may fail before the
        // answer (the key would be there, never shown, and not in the record of changes).
        $external = $this->notices !== null && $this->accounts->isExternal($name);
        // The session and who one is are read again in the key's write lock (AccessKeys::issue): what
        // ended them since (a new password, disabled) is never outlived by a key made after it.
        $made = $this->accessKeys->issue($name, $account['can'], $input['label'], $input['scope'], $input['days'], $token, $input['manage'] ?? false);
        if (!$made['ok']) {
            return $this->failed($made['reason'], $made['reason'] === 'unauthenticated' ? 401 : 400);
        }
        // The record's line says which key, of what scope, for how long (never the key: the review's low 3).
        $this->auditMore = ['key' => $made['key']['id'], 'scope' => $made['key']['scope'], 'days' => $input['days']] + ($made['key']['manage'] ? ['manage' => true] : []);
        // Its owner is told by e-mail, as of a passkey added: whoever held the session may have made it
        // (mail.md §14.1). Never the key; sent once the answer is out, and never throws.
        $this->notices?->accessKeyIssued($name, $made['key'], $external);
        return self::json(200, $made);
    }

    /**
     * Someone's access keys, by an admin (mcp.md §3.2): GET lists them (their names, scopes and times:
     * never a key, its hash or its first characters), …/{id}/delete takes one away, which is no key from
     * the next request. Deleting is weighty as taking someone's passkeys off is: who one is is confirmed
     * again within ten minutes (§10.6). One's own are deleted on the account's screen, where they are made.
     */
    private function keysOf(string $name, ?string $id, array $account, #[\SensitiveParameter] string $token): array
    {
        if ($this->accessKeys === null) {
            return self::json(404, ['ok' => false, 'reason' => 'not-found']);
        }
        if ($id !== null && $name === $account['name']) {
            return $this->failed('key-self', 409);
        }
        if ($id !== null && !$this->accounts->identityConfirmed($token)) {
            return $this->failed('reauth', 403);
        }
        if (!in_array($name, array_column($this->accounts->users(), 'name'), true)) {
            return $this->failed('no-user', 404);
        }
        if ($id === null) {
            return self::json(200, ['ok' => true, 'keys' => $this->accessKeys->listForAdmin($name)]);
        }
        if (!$this->accessKeys->delete($name, $id)) {
            return $this->failed('no-key', 404);
        }
        // Whose key and which, in the words its making was recorded with ("key"), to find both lines by.
        $this->auditMore = ['user' => $name, 'key' => $id];
        return self::json(200, ['ok' => true]);
    }

    private function answer(string $method, string $target, #[\SensitiveParameter] string $body, array $headers, #[\SensitiveParameter] ?string $token, ?array $account): array
    {
        // A plugin's screen in the admin (plugin-admin-ui.md §1.3): everything under its way is answered
        // here, never as the editor's files (handle() gives what this kept, or the way's 404).
        if (str_starts_with($target, '/editor/plugin-ui/')) {
            return $this->pluginUi($target, $headers, $account);
        }
        if ($target === '/api/plugin-ui') {
            // The screens this person may open (§2.6): none where there are no plugins (as /api/plugins).
            return $this->plugins === null ? self::json(404, ['ok' => false, 'reason' => 'not-found'])
                : self::json(200, ['ok' => true, 'screens' => $this->pluginScreens()->screensFor($account['can'] ?? [])]);
        }
        // A page's draft by a link (editor-ux.md §3.15), to anyone who has it: Api answers it as it is.
        if ($method === 'GET' && preg_match('#^/preview/(' . self::PREVIEW_TOKEN . ')(?:/(.*))?$#D', $target, $m) === 1) {
            return isset($m[2]) ? $this->api->preview($m[1], $m[2]) : [302, ['Location' => $m[1] . '/', 'Content-Type' => 'text/plain; charset=utf-8'] + Api::PREVIEW_HEADERS, ''];
        }
        // Api is told who asks (review.md §4): the name signed in, never what the browser sent.
        $headers = ['x-svc-actor' => $account['name'] ?? ''] + $headers;
        if ($target === '/') {
            return [302, ['Location' => $this->base . '/editor/'] + self::HEADERS, ''];
        }
        if ($target === '/api/setup' || $target === '/api/setup/check') {
            return $this->setup($method, $target, $body);
        }
        // Who else has a page open (editor-ux.md §6.1): answered here, never by Api (nothing of the site).
        if ($method === 'POST' && $account !== null && $token !== null && preg_match(self::PRESENCE, $target, $m) === 1) {
            return $this->presenceBeat($m[1], $body, $token, $account['name']);
        }
        if ($method === 'GET' && $target === '/api/presence' && $account !== null) {
            return $this->presenceList($account['name']);
        }
        // Scripts in the visitors' browsers run with the editor's rights when the site shares its
        // origin, so they are turned on only where the site is apart, or the operator allowed it (§8.3),
        // or they are WGE's own, its bytes as WGE ships them (the owner's decision of 2026-12-09).
        // Turning one on sends exactly the rights it declares (Plugins::enable), so the request says.
        if (!$this->viewerScripts && preg_match('#^/api/plugins/([^/]+)/enable$#D', $target, $m) === 1) {
            $rights = self::input($body)['permissions'] ?? null;
            if (is_array($rights) && in_array('viewer-script', $rights, true) && !($this->plugins?->isBundled($m[1]) ?? false)) {
                return $this->failed('same-origin', 409);
            }
        }
        if ($target === '/api/ping') {
            if ($account === null) {
                // Nothing of the site before signing in: only that this server signs people in.
                // The button's words: the operator's own as written; WGE's own in the request's language.
                $label = $this->externalLogin?->label();
                return self::json(401, ['ok' => false, 'reason' => 'unauthenticated', 'login' => true] + $this->messageFor('unauthenticated') + ($label === null ? [] : ['external' => $label === ExternalLogin::DEFAULT_LABEL ? $this->words()->t('auth.external-label') : $label]));
            }
            if ($this->enroll) {
                // Nor before the second step is set up where it is required: who, and that it is needed.
                // The language chosen goes with the account here too, the screens following it (admin-english.md §2.6).
                return self::json(403, ['ok' => false, 'reason' => 'enroll', 'enroll' => true, 'account' => $account + $this->chosenLang($account['name'])] + $this->messageFor('enroll'));
            }
            [$status, $reply] = $this->api->handle('GET', '/api/ping', '', $headers);
            // The live edition at the root, where the server keeps editions: ping says which (the
            // editor's line and its menu of editions read it, editions.md §6). Its Api is as before.
            if ($status === 200 && $this->here !== null && !isset($reply['edition'])) {
                $reply['edition'] = $this->here;
            }
            // And what tells it from any other, which the editor sends back with its writes under /e/<id>/
            // (edition-rename.md §3.4): an edition's copy's own, else here's for the one here names.
            if ($status === 200 && is_array($reply['edition'] ?? null)) {
                $key = $this->editionKey ?? (($reply['edition']['id'] ?? null) === ($this->here['id'] ?? null) ? ($this->here['key'] ?? null) : null);
                if (is_string($key)) {
                    $reply['edition']['key'] = $key;
                }
            }
            // While cron is not running, opening the editor tells the admins by e-mail what turned bad or
            // good again (security-status.md §13): sent once the answer is out, the answer unchanged.
            if ($status === 200) {
                $this->security?->tell($this->notices, opening: true);
            }
            // Where the second step is each one's choice (optional), one who has not set it up is told
            // it is advised: the screens show a link to it (standalone.md §10.3).
            $external = $this->externalOf($account);
            $suggest = $external === [] && !$this->secondFactorRequired && !$this->accounts->hasSecondFactor($account['name']);
            // And the language they chose, for the screens to follow (admin-english.md §2.6); none while it is auto.
            // Where the server has WebGenEngine's own updates (a rental server's kit), the admins are
            // told so: their page asks for them only then (updates.md §9; no 404 elsewhere).
            $updates = $this->updates !== null && ($account['role'] ?? null) === 'admin' ? ['updates' => true] : [];
            return self::json($status, $reply + ($status === 200 ? ['account' => $account + $external + ($suggest ? ['secondFactor' => 'suggested'] : []) + $this->chosenLang($account['name'])] + $updates : []));
        }
        // The editions, listed, made and switched (standalone-editions.md §3): where the entry gives no way, not here.
        if ($target === '/api/editions' || str_starts_with($target, '/api/editions/')) {
            if ($this->editions === null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-found']);
            }
            // The switch and its undo change the whole published site: who one is, confirmed again
            // (§2.3, standalone.md §10.6); and where PHP's time cannot be lifted and is short, run from
            // the command line instead, as cron is (§2.5). Their looks first change nothing.
            $input = self::input($body);
            $weighty = $method === 'POST' && (preg_match('#^/api/editions/' . self::EDITION . '/switch$#D', $target) === 1
                || (in_array($target, ['/api/editions/undo-switch', '/api/editions/folders'], true) && ($input['dryRun'] ?? false) !== true));
            // A rename that moves its public folder, or takes away the pages its old one keeps to send on
            // (edition-rename.md §4.1, §4.3): who one is, confirmed again, as for a switch; the folder's
            // move run from the command line where PHP's time is short. Its look (dryRun) neither.
            [$renaming, $renameId] = [preg_match('#^/api/editions/(' . self::EDITION . ')/rename$#D', $target, $m) === 1, $m[1] ?? ''];
            $moving = $method === 'POST' && $renaming && self::movesFolder($input);
            $dropping = $method === 'POST' && $renaming && is_array($input) && array_key_exists('dropFolderRedirect', $input);
            if (($weighty || $moving || $dropping) && ($token === null || !$this->accounts->identityConfirmed($token))) {
                return $this->failed('reauth', 403);
            }
            if (($weighty || $moving) && ($short = $this->limits?->cutShort()) !== null) {
                return self::json(409, ['ok' => false, 'reason' => 'edition-time-limit', 'seconds' => $short,
                    'message' => match (true) {
                        $moving => Words::say('site.time-limit.edition-rename', ['seconds' => $short, 'id' => $renameId]),
                        $target === '/api/editions/folders' => Words::say('site.time-limit.edition-folders', ['seconds' => $short]),
                        default => Words::say('site.time-limit.edition-switch', ['seconds' => $short]),
                    }]);
            }
            $said = ($this->editions)($method, $target, $body, $headers);
            return $said === null ? self::json(404, ['ok' => false, 'reason' => 'not-found']) : self::json($said[0], $said[1]);
        }
        if ($target === '/api/login') {
            return $this->login($body, $token, $headers);
        }
        // Another provider's account (external-login.md §3, §7): signing in begun, and who one is confirmed there again.
        if ($target === '/api/login/external/begin' || $target === '/api/account/reauth/external') {
            return $this->externalBegin($target, $body, $headers, $token, $account);
        }
        // What another provider's account does not have here: a password, a second step, passkeys (§6).
        if ($account !== null && $method === 'POST' && preg_match('#^/api/account/(?:password|reauth|second-factor/(?:begin|confirm|recovery-codes)|passkeys(?:/begin)?)$#D', $target) === 1 && $this->accounts->isExternal($account['name'])) {
            return $this->failed('external-account', 409);
        }
        // Passkeys, before the other ways under /api/account/ (passkey.md). The rows say which paths.
        if (str_starts_with($target, '/api/login/passkey') || str_starts_with($target, '/api/account/passkeys') || preg_match('#^/api/users/[^/]+/passkeys$#D', $target) === 1) {
            return $this->passkeys === null ? self::json(404, ['ok' => false, 'reason' => 'not-found']) : $this->passkey($method, $target, $body, $headers, $token, $account);
        }
        if ($target === '/api/logout') {
            if ($token !== null) {
                $this->accounts->signOut($token);
            }
            return self::json(200, ['ok' => true], ['Set-Cookie' => $this->cookieFor('')]);
        }
        if ($target === '/api/account/password') {
            return $this->changePassword($body, $account, $headers, $token);
        }
        // One's own access keys for AI agents (mcp.md §3.1), before the other ways under /api/account/.
        if ($target === '/api/account/access-keys' || str_starts_with($target, '/api/account/access-keys/')) {
            return $this->accessKeysWay($method, $target, $body, $headers, (string) $token, $account);
        }
        // What one's AI agents ask one to change (mcp.md §5.2).
        if ($target === '/api/agent-proposals' || str_starts_with($target, '/api/agent-proposals/')) {
            if ($this->proposals === null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-found']);
            }
            if ($method === 'GET') {
                return self::json(200, ['ok' => true, 'proposals' => $this->proposals->list($account['name'])]);
            }
            return preg_match('#^/api/agent-proposals/(\d{1,9})/(?:done|dismiss)$#D', $target, $m) === 1 && $this->proposals->drop($account['name'], (int) $m[1])
                ? self::json(200, ['ok' => true]) : self::json(404, ['ok' => false, 'reason' => 'not-found']);
        }
        if ($target === '/api/account' || str_starts_with($target, '/api/account/')) {
            return $this->own($target, $body, $headers, (string) $token, $account);
        }
        if (preg_match('#^/api/users/(' . Accounts::NAME . ')/second-factor$#D', $target, $m) === 1) {
            return $this->resetFor($m[1], $body, $account, (string) $token);
        }
        if (preg_match('#^/api/users/(' . Accounts::NAME . ')/access-keys(?:/([0-9a-f]{16})/delete)?$#D', $target, $m) === 1) {
            return $this->keysOf($m[1], $m[2] ?? null, $account, (string) $token);
        }
        if ($target === '/api/users' || str_starts_with($target, '/api/users/')) {
            return $this->manage($method, $target, $body, $account, (string) $token);
        }
        // One's own e-mail address and notices, and for admins how this server sends (mail.md §12).
        if ($target === '/api/notices' || str_starts_with($target, '/api/notices/')) {
            if ($this->notices === null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-found']);
            }
            [$status, $reply, $device] = $this->notices->manage($method, $target, self::input($body), $account, $this->accounts->identityConfirmed((string) $token), $this->deviceOf($headers), (string) ($headers['user-agent'] ?? ''));
            return self::json($status, $reply, $device === null ? [] : ['Set-Cookie' => $this->deviceCookieFor($device)]);
        }
        if ($target === '/api/inquiries' || str_starts_with($target, '/api/inquiries/')) {
            if ($this->forms === null) {
                return self::json(404, $this->formsOffReply());
            }
            [$status, $reply] = $this->forms->manage($method, $target, self::input($body));
            // The CSV of them all is sent as the file it is (forms.md §7.2), from its temporary file as
            // it is read: never held as one string (it may weigh some 80 MB).
            if ($status === 200 && isset($reply['file'])) {
                [$file, $path] = [$reply['file'], $reply['path']];
                $send = static function () use ($file, $path): void {
                    try {
                        Forms::sendCsv($file);
                    } finally {
                        Forms::csvDone($file, $path);
                    }
                };
                return [200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="' . $reply['filename'] . '"', 'Content-Length' => (string) $reply['length'], 'X-WGE-Count' => (string) $reply['count']] + self::HEADERS, $send];
            }
            return self::json($status, $reply);
        }
        // The forms' rules (rules.md): what they name is checked against the forms published now.
        if ($target === '/api/rules' || $target === '/api/rules/test' || $target === '/api/rules/plugin') {
            if ($this->rules === null || $this->forms === null) {
                return self::json(404, $this->formsOffReply());
            }
            [$status, $reply] = $this->rules->manage($method, $target, $body, $this->forms->publishedForms());
            return self::json($status, $reply);
        }
        // A page whose forms could not be told apart, or with a form in the header, is not published
        // (forms.md §2), nor set to be published at a time: the version set then is the one that goes
        // out, and cron publishes it without coming through here (operations.md §2). Under the live
        // edition's address too (formPages).
        if ($this->formPages !== null && preg_match('#^/api/pages/(' . self::PAGE . ')/(?:publish|schedule)$#D', $target, $m) === 1) {
            $problem = $this->formPages->publishProblem($m[1], self::input($body)['revision'] ?? null);
            if ($problem !== null) {
                return self::json(422, ['ok' => false] + $problem);
            }
        }
        // A block theme's header and footer: checked, or made the site's drafts (theme-import.md §11).
        if ($target === '/api/import/theme-parts') {
            if ($this->themeParts === null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-found']);
            }
            [$status, $reply] = $this->themeParts->handle($method, $body, $headers);
            return self::json($status, $reply);
        }
        // A WordPress export: checked, or taken in as drafts (wp-import.md §6); block markup of the
        // migration plugin's export made components, nothing written (§12.3).
        if ($target === '/api/import' || str_starts_with($target, '/api/import/')) {
            if ($this->wpImport === null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-found']);
            }
            [$status, $reply] = $this->wpImport->handle($method, $target, $body, $account['name'] ?? '');
            // Its old addresses may lead to pages published already: their 301 lines (redirects.md §4).
            // Taken in at once, or by the last request of an import in steps (§13): the answer with its run.
            if ($status === 200 && $method === 'POST' && ($target === '/api/import' || str_starts_with($target, '/api/import/steps/')) && isset($reply['run']) && !($reply['dryRun'] ?? false) && ($this->api->redirects()?->exists() ?? false)) {
                $this->siteBlock();
            }
            return self::json($status, $reply);
        }
        // The site's settings, theme and data types (site-settings.md): written, and every published page again.
        // The theme's, the data types' and the settings' versions before, and one put back (site-settings.md
        // §6, §6.2.6), as the theme, the types and the settings; one put back says in the audit's line which
        // version it was (§6.2.5).
        if ($this->siteAdmin !== null && preg_match('#^/api/(settings|theme|types|settings/history|settings/restore|theme/history|theme/restore|types/history|types/restore)$#D', $target, $m) === 1) {
            [$status, $reply] = $this->siteAdmin->handle($method, $m[1], $body);
            if ($status === 200 && isset($reply['restored']) && is_string($reply['restored'])) {
                $this->auditMore = ['restored' => $reply['restored']];
            }
            return self::json($status, $reply);
        }
        // The site's source (site-export.md §6): the zip taken out is sent as the file it is.
        if ($this->siteSource !== null && preg_match('#^/api/site-source(?:/(export|check|import))?$#D', $target, $m) === 1) {
            // Each file put back is in the record of changes as a save from the editor would be, written
            // as soon as it is (so it is there however the put back ends).
            $actor = $this->actor;
            $record = $actor === null ? null : function (string $api, int $status) use ($actor): void {
                $this->record($actor, $api, $status);
            };
            try {
                [$status, $reply] = $this->siteSource->handle($method, $m[1] ?? '', $body, $headers, $record);
            } catch (\Throwable $e) {
                // Whatever went wrong is the log's, never the answer's (it names files and lines).
                error_log('wge: the site\'s source: ' . get_class($e) . ': ' . $e->getMessage());
                return self::json(500, ['ok' => false, 'reason' => 'failed']);
            }
            if ($status === 200 && isset($reply['zip'])) {
                return [200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="' . $reply['filename'] . '"', 'X-WGE-Skipped' => (string) ($reply['skipped'] ?? 0)] + self::HEADERS, $reply['zip']];
            }
            return self::json($status, $reply);
        }
        // A plugin's zip taken into the site (nocode-plugins.md §4.9): its parts, types and rules the site's own.
        if ($target === '/api/plugin-files/adopt') {
            if ($this->pluginAdopt === null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-found']);
            }
            if ($method !== 'POST') {
                return self::json(405, ['ok' => false, 'reason' => 'method']);
            }
            try {
                [$status, $reply] = $this->pluginAdopt->handle($body, $headers);
            } catch (\Throwable $e) {
                error_log('wge: a plugin\'s zip taken into the site: ' . get_class($e) . ': ' . $e->getMessage());
                return self::json(500, ['ok' => false, 'reason' => 'failed']);
            }
            // Taken in: the audit's line says what went in, by name (the review of #233).
            if (isset($reply['went'])) {
                $this->auditMore = ['plugin' => (string) ($reply['plugin']['id'] ?? ''), 'went' => $reply['went']];
            }
            return self::json($status, $reply);
        }
        // A plugin as a zip (nocode-plugins.md §4.3, §4.4): the one taken out is sent as the file it is.
        if (preg_match('#^/api/plugin-files(?:/(export|check|import)|/(' . Plugins::ID . ')/delete)?$#D', $target, $m) === 1) {
            if ($this->pluginFiles === null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-found']);
            }
            try {
                [$status, $reply] = $this->pluginFiles->handle($method, $m[1] ?? '', ($m[2] ?? '') === '' ? null : $m[2], $body, $headers);
            } catch (\Throwable $e) {
                // Whatever went wrong is the log's, never the answer's (it names files and lines).
                error_log('wge: a plugin\'s zip: ' . get_class($e) . ': ' . $e->getMessage());
                return self::json(500, ['ok' => false, 'reason' => 'failed']);
            }
            if ($status === 200 && isset($reply['zip'])) {
                return [200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="' . $reply['filename'] . '"'] + self::HEADERS, $reply['zip']];
            }
            return self::json($status, $reply);
        }
        // The security status (security-status.md): moving a file aside or back, and accepting the lines
        // outside a .htaccess's block, are weighty (§10.6).
        if ($target === '/api/security' || str_starts_with($target, '/api/security/')) {
            if ($this->security === null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-found']);
            }
            // (The look at the site's scripts is not weighty: its own harmless files, put and taken away.
            // Only these two ways, by their whole address: a way added later under the same name is
            // weighty unless added here on purpose.)
            if ($method === 'POST' && !in_array($target, ['/api/security/site-probe', '/api/security/site-probe/done'], true) && !$this->accounts->identityConfirmed((string) $token)) {
                return $this->failed('reauth', 403);
            }
            [$status, $reply] = $this->security->handle($method, $target, $body, (string) $account['name']);
            return self::json($status, $reply);
        }
        // WebGenEngine's own updates (updates.md §9): switching to a version, back, or keeping one
        // that failed its trial are weighty (§10.6).
        if ($target === '/api/updates' || str_starts_with($target, '/api/updates/')) {
            if ($this->updates === null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-found']);
            }
            if (in_array($target, ['/api/updates/apply', '/api/updates/rollback', '/api/updates/keep'], true) && !$this->accounts->identityConfirmed((string) $token)) {
                return $this->failed('reauth', 403);
            }
            try {
                [$status, $reply] = $this->updates->handle($method, $target, $body, (string) $account['name']);
            } catch (\Throwable $e) {
                error_log('wge: updates: ' . get_class($e) . ': ' . $e->getMessage());
                return self::json(500, ['ok' => false, 'reason' => 'failed']);
            }
            return self::json($status, $reply);
        }
        // A backup taken out (operations.md §3.3): a ticket first (admins, having confirmed who they are
        // again, as for the weighty changes, §10.6), then the zip with it: for the session that asked,
        // once, within a minute (Backups::DOWNLOAD_MS), sent as it is written (Zip::stream: the
        // request's memory stays small however large the backup) under the backups' lock. Said in the
        // record of changes, and told by e-mail to every admin.
        if (str_starts_with($target, '/api/backups/') && (str_ends_with($target, '/download') || str_starts_with($target, '/api/backups/download/'))) {
            return $this->backupTakenOut($method, $target, $headers, $token, $account);
        }
        // The limits of time and memory of the PHP answering (installer.md §16.1, 2026-12-13): its record,
        // and measuring it again after the server's settings changed (the installer measured them once).
        // The web's PHP's record alone: the command line's is measured there (--measure-limits).
        if ($target === '/api/limits' || $target === '/api/limits/measure') {
            if ($this->limits === null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-found']);
            }
            if ($method === 'POST' && $this->limits->measureAgain(($this->now)()) === null) {
                return self::json(500, ['ok' => false, 'reason' => 'not-saved']);
            }
            return self::json(200, ['ok' => true, 'sapi' => PHP_SAPI, 'record' => $this->limits->record()]);
        }
        if (str_starts_with($target, '/api/')) {
            // A request to publish, its answer, and a publishing that answers one, told by e-mail (mail.md §14).
            $open = $this->notices?->openRequest($target, self::input($body));
            [$status, $reply] = $this->api->handle($method, $target, $body, $headers);
            $this->notices?->afterApi($target, $status, $reply, $open, $account['name'] ?? '', $this->api->entryTitle(...));
            if ($status === 200 && preg_match('#^/api/pages/([a-z0-9-]+)/(publish|undo-publish)$#D', $target, $m) === 1) {
                if ($this->copySamples) {
                    $this->copySampleImages();
                }
                // However the admin was made, the site's folder has its block once something is published
                // (§8.2), with the page for addresses not found while it is published (site.md §11).
                $htaccess = $this->siteBlock();
                // That page's own answer says whether the site shows it, for the editor to say so: the
                // state only, never the names of the scripts found in the site's folder (an editor may
                // publish it, and those are the operator's to see, standalone.md §8.2).
                if ($m[1] === Site::NOT_FOUND) {
                    $reply['htaccess'] = array_intersect_key($htaccess, ['state' => true, 'notFound' => true]);
                }
                // The pages a form answers with, once a page has one (forms.md §5).
                $this->formPages?->writePages();
            }
            // Pages put back from a backup may have published the page for addresses not found, or not.
            if ($status === 200 && preg_match('#^/api/backups/[^/]+/restore$#D', $target) === 1) {
                $this->siteBlock();
            }
            // A category's or tag's page written or taken away, or old addresses deleted: the 301 lines
            // follow (redirects.md §4). Only where old addresses are kept: else as before.
            if ($status === 200 && $method === 'POST' && ($this->api->redirects()?->exists() ?? false) && preg_match('#^/api/(?:terms(?:/\d+(?:/delete)?)?|pages/[a-z0-9-]+/terms|redirects/delete)$#D', $target) === 1) {
                $this->siteBlock();
            }
            // A page given a path an old address had: that address's line goes before the page is published
            // there. Only where old addresses are kept: else nothing of the block changes here, as before.
            if ($status === 200 && ($this->api->redirects()?->exists() ?? false) && preg_match('#^/api/pages/[a-z0-9-]+/(load|meta)$#D', $target, $m) === 1) {
                try {
                    $input = self::input($body);
                } catch (BodyTooLarge) {
                    // Saved already (the save API decoded the same body): not refused here; the block written as for a path.
                    $input = ['path' => '', 'meta' => ['path' => '']];
                }
                if (is_string($m[1] === 'meta' ? ($input['path'] ?? null) : ($input['meta']['path'] ?? null))) {
                    $this->siteBlock();
                }
            }
            // Whether the site's folder has the block those lines are in: the screen says so (redirects.md §5).
            // Seen at an address of its own, its own folder's (standalone-editions.md §0.7).
            if ($status === 200 && $method === 'GET' && $target === '/api/redirects') {
                $blockDir = $this->siteAwayDir ?? $this->siteDir;
                $reply['siteBlock'] = $this->siteHtaccess === false ? 'off' : (Htaccess::blockAt(is_file($blockDir . '/.htaccess') ? (string) @file_get_contents($blockDir . '/.htaccess') : '')[0] !== null ? 'on' : 'none');
            }
            // A new design writes the pages a form answers with again too, in the new fonts (design.md §5).
            if ($status === 200 && preg_match('#^/api/design/(?:publish|undo-publish)$#D', $target) === 1) {
                $this->formPages?->writePages();
            }
            return self::json($status, $reply);
        }
        return $this->file($target);
    }

    // ------------------------------------------------------------ signing in

    // With the second step set up, the password first answers "code-needed", and the page sends the
    // name and password again with the code (§10.2): nothing of a half-done sign-in is kept here.
    private function login(#[\SensitiveParameter] string $body, #[\SensitiveParameter] ?string $token, array $headers): array
    {
        // Recorded only once the password is checked: refusals before that (the limit) are not.
        $this->actor = null;
        $input = self::input($body);
        $code = $input['code'] ?? null;
        if (!is_string($input['name'] ?? null) || !is_string($input['password'] ?? null) || ($code !== null && (!is_string($code) || strlen($code) > 64))) {
            return $this->failed('bad-request', 400);
        }
        $result = $this->accounts->signIn(strtolower(trim($input['name'])), $input['password'], $code, (string) ($headers['user-agent'] ?? ''));
        if (!$result['ok']) {
            // A failure that was checked is recorded, without the name typed (it may be a password).
            // Past the password (asked for the code, or a wrong code) the name is someone's: it is
            // kept, since a right password tried without the code is what to look for after a leak.
            if ($result['reason'] === 'login-failed') {
                $this->actor = '';
            } elseif (in_array($result['reason'], ['code-needed', 'code-failed', 'code-locked'], true)) {
                $this->actor = strtolower(trim($input['name']));
            }
            return $this->failed($result['reason'], 401);
        }
        // A new session every time: one the browser brought ends here.
        if ($token !== null) {
            $this->accounts->signOut($token);
        }
        $this->actor = $result['account']['name'];
        $enroll = $this->secondFactorRequired && !$this->accounts->hasSecondFactor($result['account']['name']);
        $session = $this->cookieFor($result['token']);
        // A browser not seen before is told of by e-mail, to whoever asked for it (mail.md §13), once
        // the answer is out; known from then only while this session stands (§22.4).
        $device = $this->notices?->signedIn($result['account']['name'], $this->deviceOf($headers), (string) ($headers['user-agent'] ?? ''), fn (): bool => $this->accounts->session($result['token']) !== null, hash('sha256', $result['token']));
        // Passkeys added lately are told of at every sign-in for a while (passkey.md §2.8); none, no key.
        $recent = $this->passkeys?->recentFor($result['account']['name']) ?? [];
        // The language the sign-in page was in, kept for the mail sent while theirs is auto (after the
        // notice, which is in the one used before; §35.2); the one they chose said, for the screens to
        // follow (admin-english.md §4.1, §4.4).
        $this->accounts->noteLang($result['account']['name'], $this->words?->lang() ?? '');
        $result['account'] += $this->chosenLang($result['account']['name']);
        return self::json(200, ['ok' => true, 'account' => $result['account']] + ($enroll ? ['enroll' => true] : []) + ($recent === [] ? [] : ['newPasskeys' => $recent]), ['Set-Cookie' => $device === null ? $session : [$session, $this->deviceCookieFor($device)]]);
    }

    private function changePassword(#[\SensitiveParameter] string $body, array $account, array $headers, #[\SensitiveParameter] ?string $token): array
    {
        $input = self::input($body);
        $code = $input['code'] ?? null;
        if (!is_string($input['current'] ?? null) || !is_string($input['password'] ?? null) || ($code !== null && (!is_string($code) || strlen($code) > 64))) {
            return $this->failed('bad-request', 400);
        }
        $result = $this->accounts->changePassword($account['name'], $input['current'], $input['password'], (string) ($headers['user-agent'] ?? ''), (string) $token, $code);
        if (!$result['ok']) {
            return $this->failed($result['reason'], 422);
        }
        // The browsers known for the sign-in notices, but this one, are new again (mail.md §13.1).
        $this->notices?->forgetDevices($account['name'], $this->deviceOf($headers));
        // One's passkeys go too, unless kept in so many words ("keepPasskeys": true), as when moving the
        // second step to another phone: a page opened before one was added sends nothing (passkey.md §2.8,
        // the re-review's N2).
        $removed = ($input['keepPasskeys'] ?? null) !== true ? ($this->passkeys?->removeAll($account['name']) ?? 0) : 0;
        return self::json(200, ['ok' => true, 'account' => $result['account']] + ($removed > 0 ? ['passkeysRemoved' => $removed] : []), ['Set-Cookie' => $this->cookieFor($result['token'])]);
    }

    // Passkeys answers (passkey.md); here, its cookies: the session's once someone signed in with a
    // passkey (the one the browser brought ends, as at signing in), or the one a sign-in's challenge is
    // bound to, named and kept as the session's is; every value of that name is handed on, since a
    // sibling subdomain may have planted one in front (passkey.md §2.5). Its origin is the one this
    // request's Host is for.
    private function passkey(string $method, string $target, #[\SensitiveParameter] string $body, array $headers, #[\SensitiveParameter] ?string $token, ?array $account): array
    {
        $bound = str_replace('-session', '-passkey', $this->cookie);
        $bindings = [];
        foreach (explode(';', $headers['cookie'] ?? '') as $part) {
            $pair = explode('=', trim($part), 2);
            if ($pair[0] === $bound && ($pair[1] ?? '') !== '' && count($bindings) < Passkeys::BINDINGS) {
                $bindings[] = $pair[1];
            }
        }
        $origin = $this->origins[(int) array_search(strtolower($headers['host'] ?? ''), $this->hosts, true)];
        $r = $this->passkeys->answer($method, $target, $body, $account, $token, $origin, $bindings, (string) ($headers['user-agent'] ?? ''));
        if (array_key_exists('actor', $r)) {
            $this->actor = $r['actor'];
        }
        // The words of a refusal (and of the list's "not here" with its reason), in the request's language.
        $reason = $r['body']['reason'] ?? '';
        $reply = $r['body'] + ($reason !== '' && (($r['body']['ok'] ?? false) === false || isset(Passkeys::MESSAGES[$reason])) ? $this->messageFor($reason) : []);
        $cookie = [];
        if (isset($r['session'])) {
            // Signed in: the language chosen said (as signing in with the password).
            $signedIn = (string) $r['body']['account']['name'];
            $reply['account'] += $this->chosenLang($signedIn);
            if ($token !== null) {
                $this->accounts->signOut($token);
            }
            $session = $this->cookieFor($r['session']);
            // Signed in with a passkey: a browser not seen before is told of by e-mail, and gets its
            // mark, as at signing in with the password (mail.md §13, §21; passkey.md §6); known once
            // told, only while this session stands (mail.md §22.4).
            $passkeySession = (string) $r['session'];
            $device = $this->notices?->signedIn((string) $r['body']['account']['name'], $this->deviceOf($headers), (string) ($headers['user-agent'] ?? ''), fn (): bool => $this->accounts->session($passkeySession) !== null, hash('sha256', $passkeySession));
            $cookie = ['Set-Cookie' => $device === null ? $session : [$session, $this->deviceCookieFor($device)]];
            // The language the screen was in, noted after: told of in the one used before this sign-in,
            // whoever it was (mail in an unknown visitor's language would not be read; admin-english.md §35.2).
            $this->accounts->noteLang($signedIn, $this->words?->lang() ?? '');
        } elseif (isset($r['binding'])) {
            $cookie = ['Set-Cookie' => $bound . '=' . $r['binding'] . '; Path=' . $this->base . '/; HttpOnly; SameSite=Strict' . ($this->secure ? '; Secure' : '') . '; Max-Age=' . intdiv(Passkeys::CHALLENGE_MS, 1000)];
        }
        if ($r['status'] === 200 && $method === 'POST') {
            // A passkey deleted ends one's other sessions, as a new password does: the browsers known
            // for the sign-in notices, but this one, are new again. An admin taking someone's passkeys
            // off forgets all of theirs, as an admin's new password does (mail.md §13.1; passkey.md §6).
            if (preg_match('#^/api/account/passkeys/\d{1,9}/delete$#D', $target) === 1) {
                $this->notices?->forgetDevices((string) $account['name'], $this->deviceOf($headers));
            } elseif (preg_match('#^/api/users/(' . Accounts::NAME . ')/passkeys$#D', $target, $m) === 1) {
                $this->notices?->forgetDevices($m[1]);
            }
        }
        return self::json($r['status'], $reply, $cookie);
    }

    // ------------------------------------------------------------ another provider's account (external-login.md)

    /** What an account of another provider adds to its account's answer: external, and its display name. */
    private function externalOf(array $account): array
    {
        $external = $this->accounts->externalOf($account['name']);
        return $external === null ? [] : ['external' => true] + ($external['display'] !== '' ? ['display' => $external['display']] : []);
    }

    /**
     * A sign-in at the provider begun (§4): its address to go to, and the binding's cookie. For
     * /api/account/reauth/external, confirming who one is again (§7), only for another provider's account.
     */
    private function externalBegin(string $target, #[\SensitiveParameter] string $body, array $headers, #[\SensitiveParameter] ?string $token, ?array $account): array
    {
        if ($this->externalLogin === null) {
            return self::json(404, ['ok' => false, 'reason' => 'not-found']);
        }
        $input = self::input($body);
        if ($input === null) {
            return $this->failed('bad-request', 400);
        }
        $reauth = $target === '/api/account/reauth/external';
        if ($reauth && ($account === null || !$this->accounts->isExternal($account['name']))) {
            return $this->failed('not-external', 409);
        }
        $origin = $this->origins[(int) array_search(strtolower($headers['host'] ?? ''), $this->hosts, true)];
        // Begun by a link (external-login.md §8.1): the page says so, and it is counted apart.
        $link = $input['link'] ?? false;
        if (!is_bool($link) || ($link && $reauth)) {
            return $this->failed('bad-request', 400);
        }
        $begun = $this->externalLogin->begin($reauth ? 'reauth' : 'login', $origin, $this->base, ExternalLogin::page($input['next'] ?? null), $this->accounts->source(), $reauth ? hash('sha256', (string) $token) : null, $this->deviceOf($headers), $link);
        if (($begun['reason'] ?? '') === 'link-limit') {
            return self::json(429, ['ok' => false, 'reason' => 'link-limit']);
        }
        if (!$begun['ok']) {
            // Its own words for too many begun: not the password's limit (15 minutes) but the provider's (10).
            return $begun['reason'] === 'throttled'
                ? self::json(429, ['ok' => false, 'reason' => 'throttled', 'message' => $this->words()->t('auth.external-throttled')])
                : $this->failed($begun['reason'], self::STATUS[$begun['reason']] ?? 400);
        }
        return self::json(200, ['ok' => true, 'url' => $begun['url']], ['Set-Cookie' => $this->bindingCookie($begun['binding'])]);
    }

    /**
     * The provider's answer (§3–§6): a session opened, or who one is confirmed (§7), and back to the
     * editor's page with 303; refused, to the sign-in page (or the page, for confirming) with why in
     * its fragment. The binding's cookie goes either way.
     */
    private function externalCallback(#[\SensitiveParameter] string $query, array $headers): array
    {
        if ($this->externalLogin === null) {
            return self::NOT_FOUND;
        }
        $name = self::bindingName($this->secure);
        $bindings = [];
        foreach (explode(';', $headers['cookie'] ?? '') as $part) {
            $pair = explode('=', trim($part), 2);
            if ($pair[0] === $name && ($pair[1] ?? '') !== '' && count($bindings) < ExternalLogin::BINDINGS) {
                $bindings[] = $pair[1];
            }
        }
        $done = $this->externalLogin->finish($query, $bindings);
        $flow = $done['flow'] ?? null;
        $cookies = [$this->bindingCookie('')];
        $back = fn (string $page, array $more = []): array => [303, ['Location' => $this->base . '/editor/' . $page, 'Content-Type' => 'text/plain; charset=utf-8', 'Set-Cookie' => [...$cookies, ...$more]] + self::HEADERS, ''];
        // The page to come back to, without its own fragment, for confirming who one is.
        $page = $flow === null ? 'home.html' : (string) strstr(ExternalLogin::page($flow['next']) . '#', '#', true);
        $issuer = $this->externalLogin->issuer();
        if (!$done['ok']) {
            $reason = (string) $done['reason'];
            // Only answers to a sign-in begun here are recorded (anyone could send the others).
            if ($flow !== null) {
                $ended = null;
                // The role taken away at the provider: their sessions here end (§10, 2).
                if (in_array($reason, ['no-role', 'role-ambiguous'], true) && isset($done['subject'])) {
                    $ended = $this->accounts->endExternal($issuer, (string) $done['subject']);
                }
                $this->record($ended ?? '', self::EXTERNAL_CALLBACK, 401);
            }
            return $back(($flow['purpose'] ?? 'login') === 'reauth' ? $page . '#reauth=' . $reason : 'login.html#external=' . $reason);
        }
        $identity = $done['identity'];
        $agent = (string) ($headers['user-agent'] ?? '');
        if ($flow['purpose'] === 'reauth') {
            $confirmed = $this->accounts->confirmExternal((string) $flow['sessionHash'], $issuer, $identity['sub']);
            $this->record($confirmed['name'] ?? '', '/api/account/reauth/external', $confirmed['ok'] ? 200 : 401);
            return $back($page . '#reauth=' . ($confirmed['ok'] ? 'done' : $confirmed['reason']));
        }
        $opened = $this->accounts->openExternal($issuer, $identity, $agent);
        if (!$opened['ok']) {
            $this->record('', self::EXTERNAL_CALLBACK, 401);
            return $back('login.html#external=' . $opened['reason']);
        }
        $user = (string) $opened['account']['name'];
        $this->record($user, self::EXTERNAL_CALLBACK, 200);
        $session = (string) $opened['token'];
        // A browser not seen before is told of by e-mail, as at the other ways of signing in (mail.md §13):
        // its marks as begin's request brought them (the way back from another site brings no Strict cookie).
        $device = $this->notices?->signedIn($user, $flow['device'] ?? $this->deviceOf($headers), $agent, fn (): bool => $this->accounts->session($session) !== null, hash('sha256', $session));
        // The language their screens are in, noted after it as at the other ways: this request comes from
        // the provider's site with no header of WGE's, but with the screens' cookie (words.mjs, Lax).
        $this->accounts->noteLang($user, $this->words?->lang() ?? '');
        return $back(ExternalLogin::page($flow['next']), $device === null ? [$this->cookieFor($session)] : [$this->cookieFor($session), $this->deviceCookieFor($device)]);
    }

    // The cookie a sign-in at the provider is bound to (§4): named and scoped as the session's, but
    // SameSite=Lax, since the provider sends the browser back from another site (a Strict cookie would
    // not come), and kept FLOW_MS. An empty value removes it.
    // Always __Host- (Path=/) over https, the editor in a folder too: a sibling subdomain could plant a
    // __Secure- one of its own value, and sign someone in as the planter (the review's low 2). The way
    // back is under the folder, which Path=/ covers.
    private function bindingCookie(#[\SensitiveParameter] string $value): string
    {
        return self::bindingName($this->secure) . '=' . $value . '; Path=/; HttpOnly; SameSite=Lax' . ($this->secure ? '; Secure' : '') . '; Max-Age=' . ($value === '' ? 0 : intdiv(ExternalLogin::FLOW_MS, 1000));
    }

    private static function bindingName(bool $secure): string
    {
        return $secure ? '__Host-wge-external' : 'wge-external';
    }

    // ------------------------------------------------------------ one's own second step and sessions (§10)

    private function own(string $target, #[\SensitiveParameter] string $body, array $headers, #[\SensitiveParameter] string $token, array $account): array
    {
        $name = $account['name'];
        if ($target === '/api/account') {
            return self::json(200, [
                'ok' => true,
                'account' => $account + $this->externalOf($account),
                'secondFactor' => $this->accounts->secondFactorState($name) + ['required' => $this->secondFactorRequired],
                'sessions' => $this->accounts->sessionsOf($name, $token),
                // The language of the admin screens they chose: auto (the browser's), ja or en (admin-english.md §4.1).
                'lang' => $this->accounts->langOf($name),
            ]);
        }
        // Their language: auto, ja or en, nothing else (admin-english.md §4.1). It is a choice of
        // words only: no confirming who one is, and nothing beside it is read.
        if ($target === '/api/account/lang') {
            $lang = self::input($body)['lang'] ?? null;
            if (!is_string($lang) || !$this->accounts->setLang($name, $lang)) {
                return $this->failed('bad-request', 400);
            }
            return self::json(200, ['ok' => true, 'lang' => $lang]);
        }
        if ($target === '/api/account/second-factor/begin') {
            $begun = $this->accounts->beginSecondFactor($name);
            if (!$begun['ok']) {
                return $this->failed($begun['reason'], 409);
            }
            return self::json(200, ['ok' => true, 'secret' => $begun['secret']] + self::otpauth($name, $begun['secret'], self::hostOf($this->origins[0])));
        }
        if ($target === '/api/account/sessions/end-others') {
            // Said in so many words, so a request sent without meaning it ends nothing.
            if ((self::input($body)['all'] ?? null) !== true) {
                return $this->failed('bad-request', 400);
            }
            // And the browsers known for the sign-in notices, but this one (mail.md §13.1): after the
            // sessions are ended, so a notice sent meanwhile does not make one known again (§22.4).
            $ended = $this->accounts->endOtherSessions($name, $token);
            $this->notices?->forgetDevices($name, $this->deviceOf($headers));
            return self::json(200, $ended);
        }
        if (preg_match('#^/api/account/sessions/(' . Accounts::SESSION_ID . ')/end$#D', $target, $m) === 1) {
            $ended = $this->accounts->endSession($name, $m[1], $token);
            // The browser that session was signed in from is new again (mail.md §13.1).
            if ($ended['ok']) {
                $this->notices?->sessionEnded($name, $m[1]);
            }
            return $ended['ok'] ? self::json(200, $ended) : $this->failed($ended['reason'], 409);
        }
        // The rest change one's second step: the password, and a code of the one in use if there is one.
        $input = self::input($body);
        $current = $input['current'] ?? null;
        if (!is_string($input['password'] ?? null) || ($current !== null && (!is_string($current) || strlen($current) > 64))) {
            return $this->failed('bad-request', 400);
        }
        if ($target === '/api/account/second-factor/confirm') {
            if (!is_string($input['code'] ?? null) || strlen($input['code']) > 64) {
                return $this->failed('bad-request', 400);
            }
            $had = $this->accounts->hasSecondFactor($name);
            $done = $this->accounts->confirmSecondFactor($name, $input['password'], $input['code'], (string) ($headers['user-agent'] ?? ''), $current);
            if (!$done['ok']) {
                return $this->failed($done['reason'], 422);
            }
            // Moved to another phone: the passkeys go too, unless kept in so many words (passkey.md §2.8).
            $removed = $had && ($input['keepPasskeys'] ?? null) !== true ? ($this->passkeys?->removeAll($name) ?? 0) : 0;
            // Every other session of theirs ended (opened without it); this page goes on with a new one.
            $this->notices?->forgetDevices($name, $this->deviceOf($headers));
            return self::json(200, ['ok' => true, 'account' => $done['account'], 'codes' => $done['codes']] + ($removed > 0 ? ['passkeysRemoved' => $removed] : []), ['Set-Cookie' => $this->cookieFor($done['token'])]);
        }
        if ($target === '/api/account/reauth') {
            $confirmed = $this->accounts->confirmIdentity($name, $token, $input['password'], $current);
            return $confirmed['ok'] ? self::json(200, $confirmed) : $this->failed($confirmed['reason'], 422);
        }
        if ($target === '/api/account/second-factor/recovery-codes') {
            $made = $this->accounts->newRecoveryCodes($name, $input['password'], $current);
            return $made['ok'] ? self::json(200, $made) : $this->failed($made['reason'], 422);
        }
        if ($target === '/api/account/second-factor/remove') {
            // One's own choice, only where the site does not require it.
            if ($this->secondFactorRequired) {
                return $this->failed('second-factor-required', 409);
            }
            $removed = $this->accounts->removeSecondFactor($name, $input['password'], $current);
            return $removed['ok'] ? self::json(200, $removed) : $this->failed($removed['reason'], 422);
        }
        // A way under /api/account/ given a row but not an answer here is answered with nothing.
        return self::NOT_FOUND;
    }

    /**
     * The address an authenticator app reads from the QR code: the app shows the issuer and the name.
     * The issuer names the editor's host, unless the address would then be too long for the QR code
     * the page makes (qr.mjs: 213 bytes); then it is "WebGenEngine" alone.
     *
     * @return array{uri: string, issuer: string}
     */
    public static function otpauth(string $name, #[\SensitiveParameter] string $secret, string $host): array
    {
        foreach (['WebGenEngine (' . $host . ')', 'WebGenEngine'] as $issuer) {
            $uri = 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($name) . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer);
            if (strlen($uri) <= 213) {
                break;
            }
        }
        return ['uri' => $uri, 'issuer' => $issuer];
    }

    // An admin takes someone's second step off (they lost their phone and their recovery codes).
    // One's own goes through one's own page, which needs the password.
    private function resetFor(string $name, #[\SensitiveParameter] string $body, array $account, #[\SensitiveParameter] string $token): array
    {
        if ((self::input($body)['reset'] ?? null) !== true) {
            return $this->failed('bad-request', 400);
        }
        if ($name === $account['name']) {
            return $this->failed('self', 409);
        }
        if (!$this->accounts->identityConfirmed($token)) {
            return $this->failed('reauth', 403);
        }
        // The sessions ended first, then the browsers forgotten (mail.md §22.4).
        $done = $this->accounts->resetSecondFactor($name);
        if ($done['ok']) {
            $this->notices?->forgetDevices($name);
        }
        return $this->result($done);
    }

    // ------------------------------------------------------------ the first admin (§8.4)

    // GET: whether one can be made here now. POST …/check: the passphrase alone, answered with the
    // addresses to try from the browser. POST: the passphrase with the admin's name and password.
    // The passphrase is a file the operator put on the server, so whoever finds the page first does
    // not get the site. Once anyone is there, nothing here makes anyone again.
    private function setup(string $method, string $target, #[\SensitiveParameter] string $body): array
    {
        $state = $this->setupState();
        if ($method === 'GET') {
            return self::json(200, ['ok' => true, 'open' => $state === null] + ($state === null ? [] : ['reason' => $state] + $this->messageFor($state)));
        }
        if ($state !== null) {
            return $this->failed($state, 409);
        }
        $input = self::input($body);
        $given = $input['passphrase'] ?? null;
        if (!is_string($given) || ($target === '/api/setup' && (!is_string($input['name'] ?? null) || !is_string($input['password'] ?? null)))) {
            return $this->failed('bad-request', 400);
        }
        // Guessing it is limited as signing in is, under a key no name can be.
        $attempt = $this->accounts->attempt(self::SETUP_KEY);
        if ($attempt === null) {
            return $this->failed('throttled', 429);
        }
        if (!hash_equals((string) $this->passphrase(), $given)) {
            $this->actor = '';
            return $this->failed('wrong-passphrase', 401);
        }
        $this->accounts->forgetAttempt($attempt);
        if ($target === '/api/setup/check') {
            return self::json(200, ['ok' => true, 'probes' => $this->probes]);
        }
        $made = $this->accounts->addFirstAdmin(strtolower(trim($input['name'])), $input['password']);
        if (!$made['ok']) {
            return $this->failed($made['reason'], 422);
        }
        $this->actor = $made['account']['name'];
        // The language the setup page was in, for the mail sent them before they choose (admin-english.md §4.4).
        $this->accounts->noteLang($made['account']['name'], $this->words?->lang() ?? '');
        // The passphrase is spent: no one is made here again whatever happens to the file (there is
        // someone now). The file goes too, and the operator is told when it could not.
        $removed = @unlink((string) $this->passphraseFile) || !is_file((string) $this->passphraseFile);
        // The published site's folder: files only, no script runs; not over a site's own scripts (§8.2).
        $site = $this->siteBlock();
        return self::json(200, [
            'ok' => true,
            'account' => $made['account'],
            'passphraseRemoved' => $removed,
            'siteHtaccess' => $site['state'],
        ] + ($this->secondFactorRequired ? ['enroll' => true] : []) + (isset($site['scripts']) ? ['siteScripts' => $site['scripts']] : []), ['Set-Cookie' => $this->cookieFor($made['token'])]);
    }

    /**
     * The site's .htaccess block as the site is now (§8.2): with the page for addresses not found while
     * it is published (site.md §11) and the old addresses' 301 lines (redirects.md §4), all from Api;
     * neither where the site is seen at an address of its own ($siteAwayDir): its 301 lines then go to
     * the block of its own folder's .htaccess, that host's root, and that block's state is said. Its
     * folder and setting are blockDir's and blockMode's: the root's, in the live edition's copy too
     * (an edition's other copies write none, blockMode false).
     *
     * @return array{state: string, scripts?: list<string>, notFound?: string}
     */
    private function siteBlock(): array
    {
        // Where the block was once and is gone, written again whatever scripts are there; written, it is
        // kept at once as seen (security-status.md §4.8).
        $written = Htaccess::ensureSite($this->blockDir, $this->blockMode, $this->siteHtaccessSkip, $this->siteAwayDir !== null ? null : $this->api->notFoundAddress(), $this->siteAwayDir !== null ? [] : $this->api->redirectLines(), hadBlock: $this->blockSecurity?->siteHadBlock() ?? false);
        $this->blockSecurity?->siteBlockWritten($written);
        // No page for addresses not found there (standalone-editions.md §0.7: the same files are at
        // <top>/<folder>/ too, where "/404.html" would be the top's).
        if ($this->siteAwayDir !== null && is_dir($this->siteAwayDir)) {
            return Htaccess::ensureSite($this->siteAwayDir, $this->blockMode, $this->siteHtaccessSkip, null, $this->api->redirectLines());
        }
        return $written;
    }

    // Why no first admin can be made from the screen now, or null when one can.
    private function setupState(): ?string
    {
        if ($this->accounts->hasUsers()) {
            return 'done';
        }
        $passphrase = $this->passphrase();
        if ($passphrase === null) {
            return 'no-passphrase';
        }
        return mb_strlen($passphrase) < self::MIN_PASSPHRASE ? 'passphrase-short' : null;
    }

    // The passphrase as the operator wrote it, without a BOM, a line end or spaces around it (an
    // editor such as Notepad adds them). Null when there is no file (or it is too big to be one).
    private function passphrase(): ?string
    {
        $file = $this->passphraseFile;
        if ($file === null || !is_file($file) || !is_readable($file) || filesize($file) > 1024) {
            return null;
        }
        $text = (string) file_get_contents($file);
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        $text = trim($text);
        return $text === '' || !mb_check_encoding($text, 'UTF-8') ? null : $text;
    }

    // ------------------------------------------------------------ the users (admins only)

    // Making someone, making someone an admin and setting someone's password are weighty: whoever
    // does them could keep the site (they would know that password). They need the admin to have
    // confirmed who they are within REAUTH_MS (reauth), not just a screen left open (§10.6).
    private function manage(string $method, string $target, #[\SensitiveParameter] string $body, array $account, #[\SensitiveParameter] string $token): array
    {
        if ($method === 'GET') {
            // How many passkeys each has, for those who have any (passkey.md §2.8): the others' rows are as they were.
            // And how many access keys (mcp.md §3.2), the same.
            $counts = $this->passkeys?->counts() ?? [];
            $keys = $this->accessKeys?->counts() ?? [];
            return self::json(200, ['ok' => true, 'users' => array_map(static fn (array $u): array => $u
                + (isset($counts[$u['name']]) ? ['passkeys' => $counts[$u['name']]] : [])
                + (isset($keys[$u['name']]) ? ['accessKeys' => $keys[$u['name']]] : []), $this->accounts->users())]);
        }
        $input = self::input($body);
        if ($input === null) {
            return $this->failed('bad-request', 400);
        }
        if ($target === '/api/users') {
            if (!is_string($input['name'] ?? null) || !is_string($input['role'] ?? null) || !is_string($input['password'] ?? null)) {
                return $this->failed('bad-request', 400);
            }
            if (!$this->accounts->identityConfirmed($token)) {
                return $this->failed('reauth', 403);
            }
            $made = $this->accounts->addUser(strtolower(trim($input['name'])), $input['role'], $input['password']);
            // The admin's language as the last used, for the mail sent before they first sign in (admin-english.md §4.1).
            if ($made['ok']) {
                $this->accounts->noteLang($made['user']['name'], $this->words?->lang() ?? '');
            }
            return $this->result($made);
        }
        preg_match('#^/api/users/(' . Accounts::NAME . ')/(role|password|disabled)$#D', $target, $m);
        [, $name, $what] = $m;
        // One's own password needs the one in use (account/password), and no admin disables themselves.
        if ($name === $account['name'] && $what !== 'role') {
            return $this->failed('self', 409);
        }
        $value = $input[$what] ?? null;
        if ($what === 'disabled' ? !is_bool($value) : !is_string($value)) {
            return $this->failed('bad-request', 400);
        }
        if (($what === 'password' || ($what === 'role' && $value === 'admin')) && !$this->accounts->identityConfirmed($token)) {
            return $this->failed('reauth', 403);
        }
        $done = match ($what) {
            'role' => $this->accounts->setRole($name, $value),
            'password' => $this->accounts->setPassword($name, $value),
            'disabled' => $this->accounts->setDisabled($name, $value),
        };
        // A password set by an admin, or an account disabled: its browsers known are all new again (mail.md §13.1).
        if ($done['ok'] && ($what === 'password' || $value === true)) {
            $this->notices?->forgetDevices($name);
        }
        // And they take the person's passkeys too: one added by whoever had the account must not
        // outlive this clean-up (passkey.md §2.8).
        $removed = $done['ok'] && ($what === 'password' || ($what === 'disabled' && $value === true)) ? ($this->passkeys?->removeAll($name) ?? 0) : 0;
        return $this->result($done + ($removed > 0 ? ['passkeysRemoved' => $removed] : []));
    }

    // ------------------------------------------------------------ helpers

    /** The row of ROUTES for this request, or null. */
    public static function routeOf(string $method, string $path): ?array
    {
        foreach (self::ROUTES as $route) {
            if ($route[0] === $method && preg_match($route[1], $path) === 1) {
                return $route;
            }
        }
        return null;
    }

    // The custom header and the JSON type need a CORS preflight from another origin, which is never
    // answered (server.md §2.2). Browsers also say where a request comes from; when they do, it
    // must be one of the editor's origins.
    private function fromHere(array $headers): bool
    {
        if (($headers['x-wge-request'] ?? '') !== '1' || !str_starts_with($headers['content-type'] ?? '', 'application/json')) {
            return false;
        }
        if (isset($headers['origin']) && !in_array(strtolower($headers['origin']), $this->origins, true)) {
            return false;
        }
        return !isset($headers['sec-fetch-site']) || $headers['sec-fetch-site'] === 'same-origin';
    }

    // ------------------------------------------------------------ who else has a page open (editor-ux.md §6.1)

    /**
     * POST /api/pages/{id}/presence: the editor's beat ({tab}, a mark its tab made in memory; {leave:
     * true} when it closes). Answers the others who have the page open, by name (each once), and
     * whether one has it open in another tab too. Never another's session or tab. The server's clock
     * only: a beat counts for PRESENCE_MS, and one more than that ahead of the clock is a wrong
     * clock's (let go). A page that is not there: 404; its read failing (another's lock): thrown (500).
     */
    private function presenceBeat(string $page, #[\SensitiveParameter] string $body, #[\SensitiveParameter] string $token, string $name): array
    {
        $input = self::input($body);
        $tab = $input['tab'] ?? null;
        if (!is_string($tab) || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $tab) !== 1 || (array_key_exists('leave', $input) && $input['leave'] !== true)) {
            return $this->failed('bad-request', 400);
        }
        // A read that fails (another's lock, most of all) is not "no such page", so it is not caught:
        // a 404 would stop the tab's beats until the page is opened again (presence-core.mjs
        // presenceStep); thrown, it is a 500, as any write's, and the next beat comes back.
        $pages = $this->db->prepare('SELECT 1 FROM pages WHERE id = ?');
        $pages->execute([$page]);
        $there = $pages->fetchColumn() !== false;
        // Closed before the writes below: with the read still open, SQLite answers "locked" at
        // once while another holds the write lock, instead of waiting (operations.md §8.2).
        $pages->closeCursor();
        if (!$there) {
            return self::json(404, ['ok' => false, 'reason' => 'not-found']);
        }
        $this->presenceTable();
        $now = ($this->now)();
        $session = hash('sha256', $token);
        $id = hash('sha256', $page . "\n" . $session . "\n" . $tab);
        $this->peopleDb()->prepare('DELETE FROM page_presence WHERE seen_at <= ? OR seen_at > ?')->execute([$now - self::PRESENCE_MS, $now + self::PRESENCE_MS]);
        if (($input['leave'] ?? false) === true) {
            $this->peopleDb()->prepare('DELETE FROM page_presence WHERE id = ?')->execute([$id]);
            return self::json(200, ['ok' => true, 'others' => [], 'elsewhere' => false]);
        }
        $this->peopleDb()->prepare('INSERT INTO page_presence (id, page, session, user, seen_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT(id) DO UPDATE SET seen_at = excluded.seen_at')->execute([$id, $page, $session, $name, $now]);
        // A session's rows beyond PRESENCE_ROWS, the oldest, go (tabs and pages it left without saying).
        $mine = $this->peopleDb()->prepare('SELECT id FROM page_presence WHERE session = ? ORDER BY seen_at DESC, id');
        $mine->execute([$session]);
        $old = array_slice($mine->fetchAll(\PDO::FETCH_COLUMN), self::PRESENCE_ROWS);
        foreach ($old as $gone) {
            $this->peopleDb()->prepare('DELETE FROM page_presence WHERE id = ?')->execute([$gone]);
        }
        // Those with the page open now: sessions still there, people not disabled.
        $q = $this->peopleDb()->prepare('SELECT p.id, p.user FROM page_presence p JOIN sessions s ON s.token_hash = p.session JOIN users u ON u.name = p.user AND u.disabled = 0 WHERE p.page = ? AND p.id <> ?');
        $q->execute([$page, $id]);
        $others = [];
        $elsewhere = false;
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if ($row['user'] === $name) {
                $elsewhere = true;
            } else {
                $others[(string) $row['user']] = true;
            }
        }
        $others = array_keys($others);
        sort($others, SORT_STRING);
        return self::json(200, ['ok' => true, 'others' => $others, 'elsewhere' => $elsewhere]);
    }

    /** GET /api/presence: who has which page open, by name (each once, never oneself), for the list's marks. */
    private function presenceList(string $name): array
    {
        $this->presenceTable();
        $now = ($this->now)();
        $this->peopleDb()->prepare('DELETE FROM page_presence WHERE seen_at <= ? OR seen_at > ?')->execute([$now - self::PRESENCE_MS, $now + self::PRESENCE_MS]);
        $q = $this->peopleDb()->prepare('SELECT DISTINCT p.page, p.user FROM page_presence p JOIN sessions s ON s.token_hash = p.session JOIN users u ON u.name = p.user AND u.disabled = 0 WHERE p.user <> ? ORDER BY p.page, p.user');
        $q->execute([$name]);
        $pages = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $pages[(string) $row['page']][] = (string) $row['user'];
        }
        return self::json(200, ['ok' => true, 'pages' => (object) $pages]);
    }

    /** Where the people and their sessions are (and who has a page open). */
    private function peopleDb(): \PDO
    {
        return $this->people ?? $this->db;
    }

    // The beats' rows: one a page, session (its token's hash, as sessions keeps it) and tab. Not backed
    // up (Backups::NOT_COPIED), kept as they are by a restore, never exported.
    private function presenceTable(): void
    {
        if ($this->presenceReady) {
            return;
        }
        $this->peopleDb()->exec('CREATE TABLE IF NOT EXISTS page_presence (
            id TEXT PRIMARY KEY,
            page TEXT NOT NULL,
            session TEXT NOT NULL,
            user TEXT NOT NULL,
            seen_at INTEGER NOT NULL
        )');
        $this->peopleDb()->exec('CREATE INDEX IF NOT EXISTS page_presence_page ON page_presence (page, seen_at)');
        // The cleaning goes by seen_at, the count of a session's rows by session (the review of #261,
        // information 2): neither is served by the one above.
        $this->peopleDb()->exec('CREATE INDEX IF NOT EXISTS page_presence_seen ON page_presence (seen_at)');
        $this->peopleDb()->exec('CREATE INDEX IF NOT EXISTS page_presence_session ON page_presence (session)');
        $this->presenceReady = true;
    }

    /** A private edition's pages: nothing of the editor's runs there (standalone-editions.md §3). */
    public const VIEW_POLICY = "default-src 'self' https: data:; style-src 'self' https: 'unsafe-inline'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    /** Whether one signed in must set up the second step before anything else (§10.3; another provider's account passed its own, external-login.md §6.1). */
    private function mustEnroll(array $account): bool
    {
        return $this->secondFactorRequired && !$this->accounts->hasSecondFactor($account['name']) && !$this->accounts->isExternal($account['name']);
    }

    /**
     * What $account is refused at the way $inner (an edition's: the table's row) as respond() refuses it,
     * before anything of an edition is opened: the second step to set up first (403 enroll; an editor's
     * page, which respond() gives, then reads its ping, which refuses it), or a role short of the row's
     * need (403); null where it would go on. The row's need at the least: one for a published page (its
     * fourth value) is respond()'s to say, at the edition.
     *
     * @return array{0: int, 1: array<string, string>, 2: string}|null
     */
    private function refusalAt(string $method, string $inner, array $account): ?array
    {
        // (Its ping, a way open to all, refuses it too, saying who: §10.3, as answer()'s.)
        if ($this->mustEnroll($account)) {
            return self::json(403, ['ok' => false, 'reason' => 'enroll', 'enroll' => true] + ($inner === '/api/ping' ? ['account' => $account + $this->chosenLang($account['name'])] : []) + $this->messageFor('enroll'));
        }
        $need = self::routeOf($method, $inner)[2] ?? 'admin';
        return $need === 'open' || $need === 'signed-in' || in_array($need, $account['can'], true) ? null
            : self::json(403, ['ok' => false, 'reason' => 'forbidden', 'need' => $need] + $this->messageFor($need));
    }

    /**
     * A private edition's page, /view/<id>/… (standalone-editions.md §3): only to someone signed in
     * (any role; signed out, or their account stopped, from then on not); the sign-in page otherwise.
     *
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function viewed(string $id, string $rest, string $method, array $headers): array
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            return [405, ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain; charset=utf-8'] + self::HEADERS, ''];
        }
        $token = self::cookieOf($headers['cookie'] ?? '', $this->cookie);
        $account = $token === null ? null : $this->accounts->session($token, false);
        // One who must set up the second step first (§10.3) may do nothing else: as one not signed in,
        // whose sign-in page sends them on to set it up. Nor told an old id's new one (the review of #367).
        if ($account === null || $this->mustEnroll($account)) {
            return [302, ['Location' => $this->base . '/editor/login.html', 'Cache-Control' => 'no-store'] + self::HEADERS, ''];
        }
        $base = $this->base . '/view/' . $id . '/';
        if ($rest === '') {
            return [301, ['Location' => $base, 'Cache-Control' => 'no-store'] + self::HEADERS, ''];
        }
        $reply = ($this->view)($id, substr($rest, 1), $base, $method);
        // An old id sent on to the edition renamed (edition-rename.md §3.3): the same page at its id now
        // (302, as under /e/<id>/). Whether it is private there is that way's to say.
        if ($reply === null && $this->renamed !== null && ($to = ($this->renamed)($id)) !== null && preg_match('#^' . self::EDITION . '$#D', $to) === 1) {
            return [302, ['Location' => $this->base . '/view/' . $to . $rest] + self::HEADERS, ''];
        }
        return $reply ?? self::NOT_FOUND;
    }

    /**
     * A request under /e/<id>/ (standalone-editions.md §2.3): one of the edition's own ways, asked by
     * someone signed in, answered by this server's copy for that edition (forEdition()). Nothing of the
     * edition is opened before the session is known; signing in is at the root.
     *
     * The root's own ways asked here (one of the site's screens opened in an edition's editor) answer
     * 404 in JSON with why ("not-in-edition"), never opening anything, so that the screen says so and
     * does not take the answer for a WAF's page; signing out is the root's, answered as there, since
     * the session is one for every edition (2026-12-16).
     *
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function inEdition(string $id, string $inner, string $method, #[\SensitiveParameter] string $body, array $headers): array
    {
        if ($method === 'POST' && $inner === '/api/logout') {
            return $this->respond($method, $this->base . $inner, $body, $headers);
        }
        // Who has a page open is the root's (its list is no edition's way either): an edition's beat is
        // refused as the root's ways are, not answered with an edition's database for the people's
        // (2026-12-17; one being prepared answered 500). The screens beat at the root from the live one.
        $rootOnly = preg_match(self::PRESENCE, $inner) === 1;
        if ($rootOnly || preg_match(self::IN_EDITION, $inner) !== 1 || str_contains($inner, '..') || str_contains($inner, '//') || self::routeOf($method, $inner) === null) {
            if (str_starts_with($inner, '/api/') && !str_contains($inner, '..') && !str_contains($inner, '//') && self::routeOf($method, $inner) !== null) {
                return self::json(404, ['ok' => false, 'reason' => 'not-in-edition'] + $this->messageFor('not-in-edition'));
            }
            return self::NOT_FOUND;
        }
        // A change must come from the editor's own pages, as at the root (server.md §2.2).
        if ($method === 'POST' && !$this->fromHere($headers)) {
            return $this->refused('/e/' . $id . $inner, 403, 'forbidden');
        }
        $token = self::cookieOf($headers['cookie'] ?? '', $this->cookie);
        $account = $token === null ? null : $this->accounts->session($token, false);
        if ($account === null) {
            // The editor's pages go to the sign-in page at the root; ping says to sign in, as there.
            if ($method === 'GET' && str_starts_with($inner, '/editor/')) {
                return [302, ['Location' => $this->base . '/editor/login.html'] + self::HEADERS, ''];
            }
            $reply = $inner === '/api/ping'
                ? self::json(401, ['ok' => false, 'reason' => 'unauthenticated', 'login' => true] + $this->messageFor('unauthenticated'))
                : $this->refused('/e/' . $id . $inner, 401, 'unauthenticated');
            if ($token !== null) {
                $reply[1]['Set-Cookie'] = $this->cookieFor('');
            }
            return $reply;
        }
        $opened = ($this->edition)($id);
        if ($opened === null) {
            // An old id sent on to the edition renamed (edition-rename.md §3.3), asked by one signed in:
            // its editor's pages (and their files, the source's and its images, all read only) are sent to
            // the same at its id now (302, never 301, which a browser would keep: the old id may be another's
            // later); a request of its API is refused, never sent on, so that a tab left open never saves
            // where it did not ask to.
            // Told only to one the way at the new id would let in: one who must set up the second step
            // first, or whose role the way needs more of, is refused as there, never told the new id (the
            // review of #367); an editor's page for the first, as for one not signed in.
            $to = $this->renamed === null ? null : ($this->renamed)($id);
            if ($to !== null && preg_match('#^' . self::EDITION . '$#D', $to) === 1) {
                $api = str_starts_with($inner, '/api/');
                $refused = $this->refusalAt($method, $inner, $account);
                if ($refused !== null) {
                    return $api ? $refused : [302, ['Location' => $this->base . '/editor/login.html'] + self::HEADERS, ''];
                }
                if ($method === 'GET' && !$api) {
                    return [302, ['Location' => $this->base . '/e/' . $to . $inner] + self::HEADERS, ''];
                }
                return self::json(409, ['ok' => false, 'reason' => 'edition-renamed', 'id' => $to] + $this->messageFor('edition-renamed'));
            }
            return self::json(404, ['ok' => false, 'reason' => 'edition-unknown']);
        }
        if (is_string($opened)) {
            // Why is the operator's to read on the server (a missing database, its site.json): not said here.
            return self::json(503, ['ok' => false, 'reason' => 'edition-unavailable']);
        }
        // What tells the edition the editor's page was opened for from any other (edition-rename.md
        // §3.4), sent with its writes: another edition has the id now (renamed, another made with it),
        // and nothing is done. Never sent (the command line, a screen before it), as before. It only
        // refuses: a request without it is let in as it always was.
        $claimed = $headers['x-wge-edition-key'] ?? null;
        if ($claimed !== null && $claimed !== ($opened['key'] ?? null)) {
            return self::json(409, ['ok' => false, 'reason' => 'edition-changed'] + $this->messageFor('edition-changed'));
        }
        // A past edition is seen, never changed (editions.md §9); but one kept in its own folder, whose
        // addresses never move, is written as a live one (§14.3).
        if ($method === 'POST' && ($opened['state'] ?? null) === 'past' && ($opened['folder'] ?? null) === null && str_starts_with($inner, '/api/')) {
            return self::json(409, ['ok' => false, 'reason' => 'edition-past']);
        }
        return $this->forEdition($id, $opened)->respond($method, $this->base . $inner, $body, $headers);
    }

    /**
     * This server's copy for an edition: its Api, database, folder and theme, the rest as here. What is
     * the site's at the root (its forms, settings, plugins, import, source, .htaccess) is not in it, so
     * its ways answer 404 there; nor are the editions' ways, so an edition is never opened from another.
     * The live one, the one the root's ping names, is named by its ping here as there (2026-12-17): the
     * root's list, editor and home go to its address (standalone-editions.md §2.4). Not stopped
     * (private), it is the site at the root: publishing there does what publishing at the root does
     * (the site's block, its forms' check and answer pages: blockMode, blockSecurity, formPages), its
     * ways still only IN_EDITION's. Whether it is stopped is the entry's to say ("private"); unsaid, it
     * is taken to be, and none of that runs (as before).
     *
     * @param array<string, mixed> $opened
     */
    private function forEdition(string $id, array $opened): self
    {
        // The live one by what tells it apart, which a rename never changes (edition-rename.md §3.4): renamed
        // between the start of this request and now, it is still the one here names (the review of #367).
        $hereKey = $this->here['key'] ?? null;
        $live = ($opened['state'] ?? null) === 'live' && (is_string($hereKey) && is_string($opened['key'] ?? null) ? $hereKey === $opened['key'] : ($this->here['id'] ?? null) === $id);
        // And opened as the root's own (the entry hands on the Api it gave the root): not one opened anew
        // because a switch or a change of the way ended between the entry's reads and its lock, whose
        // pages are elsewhere than the root's block (siteAwayDir, blockDir) says (the review of #366).
        $theSite = $live && ($opened['private'] ?? true) === false && ($opened['api'] ?? null) === $this->api;
        $this->cloneWith = [
            'api' => $opened['api'], 'db' => $opened['db'], 'siteDir' => $opened['siteDir'],
            'theme' => $opened['theme'] ?? null, 'copySamples' => (bool) ($opened['copySamples'] ?? false),
            'forms' => null, 'formsOff' => null, 'rules' => null, 'siteAdmin' => null, 'plugins' => null, 'siteSource' => null,
            'wpImport' => null, 'themeParts' => null, 'pluginFiles' => null, 'pluginAdopt' => null, 'security' => null,
            'siteHtaccess' => false, 'secondFactorResetFile' => null, 'edition' => null, 'editions' => null,
            // (Named by its id now, and its name tag, where the request opened it with them.)
            'here' => $live ? ['id' => $id] + (is_string($opened['label'] ?? null) ? ['label' => $opened['label']] : []) + $this->here : null,
            'blockMode' => $theSite ? $this->blockMode : false,
            'blockSecurity' => $theSite ? $this->blockSecurity : null,
            'formPages' => $theSite && ($opened['forms'] ?? null) instanceof Forms ? $opened['forms'] : null,
        ];
        try {
            $copy = clone $this;
        } finally {
            $this->cloneWith = null;
        }
        $copy->auditPrefix = '/e/' . $id;
        $copy->editionKey = is_string($opened['key'] ?? null) ? $opened['key'] : null;
        return $copy;
    }

    public function __clone()
    {
        // Readonly properties may be set again only here (PHP 8.3); forEdition() says with what.
        foreach ($this->cloneWith ?? [] as $name => $value) {
            $this->{$name} = $value;
        }
        $this->cloneWith = null;
    }

    private function isLive(string $target): bool
    {
        if (preg_match('#^/api/pages/(' . self::PAGE . ')/#', $target, $m) !== 1) {
            return false;
        }
        try {
            // A page waiting for its time goes out with the title and date it has then, so changing
            // them is publishing too (operations.md §2.2).
            return (new PageStore($this->db, $m[1]))->publishedSource() !== null || $this->api->isScheduled($m[1]);
        } catch (PageNotLoaded) {
            return false;
        }
    }

    /** The plugins' screens (PluginUi): those of the plugins that are on, read when asked; none without plugins. */
    private function pluginScreens(): PluginUi
    {
        $plugins = $this->plugins;
        return new PluginUi($this->db, static fn (): array => $plugins === null ? [] : $plugins->resolve()['screens'], $this->accounts, $this->packages, $this->now, $this->secondFactorRequired);
    }

    /**
     * Under the way of the plugins' screens (plugin-admin-ui.md §1.3): the shell (respond() checked the
     * sign-in and the second step), a plugin's file by its mark, or WGE's two files; kept for handle(),
     * which gives it as it is. Anything else is the way's 404 (handle()).
     *
     * @param array<string, string> $headers lower-case names
     */
    private function pluginUi(string $target, array $headers, ?array $account): array
    {
        $origin = $this->requestOrigin($headers);
        $screens = $this->pluginScreens();
        if (preg_match(PluginUi::SHELL, $target, $m) === 1) {
            $this->pluginUiReply = $account === null ? null : $screens->shell($m[1], $account, $headers, $origin, $this->base, $this->words()->lang());
        } elseif (preg_match(PluginUi::WGE, $target, $m) === 1) {
            $this->pluginUiReply = $screens->wgeFile($m[1], $headers, $origin);
        } elseif (preg_match(PluginUi::FILE, $target, $m) === 1) {
            $this->pluginUiReply = $screens->file($m[1], $m[2], $m[3], $headers, $origin);
        }
        return $this->pluginUiReply ?? PluginUi::notFound($origin);
    }

    private function file(string $target): array
    {
        if (preg_match('#^/media/([0-9a-f]{16}\.(?:jpg|png|gif|webp))$#D', $target, $m) === 1) {
            $file = StaticFiles::read($this->siteDir . '/media', $m[1]);
        } elseif ($target === '/source/theme.json') {
            $theme = $this->theme ?? json_decode((string) file_get_contents($this->packages . '/source/theme.default.json'), true, 512, JSON_THROW_ON_ERROR);
            $file = ['application/json; charset=utf-8', json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
        } elseif (preg_match('#^/(editor|source)/(.*)$#D', $target, $m) === 1) {
            $file = StaticFiles::read($this->packages . '/' . $m[1], $m[2]);
        } else {
            $file = null;
        }
        return $file === null ? self::NOT_FOUND : [200, ['Content-Type' => $file[0]] + self::HEADERS, $file[1]];
    }

    private static function cookieOf(#[\SensitiveParameter] string $header, string $name): ?string
    {
        foreach (explode(';', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if ($pair[0] === $name && ($pair[1] ?? '') !== '') {
                return $pair[1];
            }
        }
        return null;
    }

    // HttpOnly: scripts never read it. SameSite=Strict: no other site's page sends it, and nothing is
    // lost by it, since the pages are served without it and only their own requests carry it
    // (standalone.md §4). No Max-Age: it goes when the browser closes; the session ends on its own
    // after its time anyway. An empty value removes it. In a folder, the path is the folder's: the
    // browser then sends it to nothing else on the host (a convenience, not a guard, §8.3).
    private function cookieFor(#[\SensitiveParameter] string $token): string
    {
        return $this->cookie . '=' . $token . '; Path=' . $this->base . '/; HttpOnly; SameSite=Strict' . ($this->secure ? '; Secure' : '') . ($token === '' ? '; Max-Age=0' : '');
    }

    // The mark of a browser someone signed in from before (mail.md §13): named and scoped as the
    // session's cookie, but kept 400 days. Only for those who take sign-in notices.
    private function deviceCookieFor(#[\SensitiveParameter] string $mark): string
    {
        return str_replace('wge-session', 'wge-device', $this->cookie) . '=' . $mark . '; Path=' . $this->base . '/; HttpOnly; SameSite=Strict' . ($this->secure ? '; Secure' : '') . '; Max-Age=' . Notices::DEVICE_SECONDS;
    }

    // Every cookie of the mark's name the browser sent (a folder's and the root's may both come),
    // joined: Notices takes only marks it gave this person, whichever comes first (review B).
    private function deviceOf(array $headers): ?string
    {
        $name = str_replace('wge-session', 'wge-device', $this->cookie);
        $values = [];
        foreach (explode(';', $headers['cookie'] ?? '') as $part) {
            $pair = explode('=', trim($part), 2);
            if ($pair[0] === $name && ($pair[1] ?? '') !== '') {
                $values[] = $pair[1];
            }
        }
        return $values === [] ? null : implode('.', $values);
    }

    /**
     * Whether a body of POST /api/editions/<id>/rename (as JSON decodes it) renames the public folder
     * (edition-rename.md §4.1): folder named, whatever its value, and no look (dryRun true) asked. Who
     * one is is confirmed again and the time is looked at by it, and the entry runs it to its end with
     * the folders' blocks taken out first by it: one predicate for both, so neither lets through what
     * the other runs.
     */
    public static function movesFolder(mixed $input): bool
    {
        return is_array($input) && array_key_exists('folder', $input) && ($input['dryRun'] ?? false) !== true;
    }

    /**
     * The body as JSON, or null. One that would decode to far more than its bytes (some 60 times them,
     * within post_max_size; Api::jsonFits) is not decoded: BodyTooLarge, handle() answers 413.
     */
    private static function input(#[\SensitiveParameter] string $body): ?array
    {
        if (!Api::jsonFits($body)) {
            throw new BodyTooLarge();
        }
        $input = json_decode($body, true);
        return is_array($input) ? $input : null;
    }

    private function result(array $result): array
    {
        return $result['ok'] ? self::json(200, $result) : $this->failed($result['reason'], 422);
    }

    private function failed(string $reason, int $status): array
    {
        return self::json(self::STATUS[$reason] ?? $status, ['ok' => false, 'reason' => $reason] + $this->messageFor($reason));
    }

    // The save API's form for its own ways, plain text for the others.
    private function refused(string $target, int $status, string $reason): array
    {
        if (str_starts_with($target, '/api/')) {
            return self::json($status, ['ok' => false, 'reason' => $reason] + $this->messageFor($reason));
        }
        return [$status, ['Content-Type' => 'text/plain; charset=utf-8'] + self::HEADERS, $reason . "\n"];
    }

    /**
     * ["message" => the words for a refusal, in the request's language] for a reason the screens
     * show as it is (MESSAGES, and the passkeys' own); [] for any other.
     *
     * @return array{message?: string}
     */
    private function messageFor(string $reason): array
    {
        $words = $this->words();
        if (isset(self::MESSAGES[$reason])) {
            return ['message' => $words->t(self::MESSAGES[$reason], self::MESSAGE_VALUES[$reason] ?? [])];
        }
        if (class_exists(Passkeys::class, false) && isset(Passkeys::MESSAGES[$reason])) {
            return ['message' => $words->t(Passkeys::MESSAGES[$reason], Passkeys::MESSAGE_VALUES[$reason] ?? [])];
        }
        return [];
    }

    /** This request's words (Japanese outside a request). */
    private function words(): Words
    {
        return $this->words ??= new Words('ja');
    }

    /** ["lang" => ja or en] where the person chose one; [] while it is auto (the browser's): ping's and the sign-in's account. */
    private function chosenLang(string $name): array
    {
        $lang = $this->accounts->langOf($name);
        return $lang === 'auto' ? [] : ['lang' => $lang];
    }

    private static function json(int $status, array $body, array $headers = []): array
    {
        return [$status, $headers + ['Content-Type' => 'application/json; charset=utf-8'] + self::HEADERS, json_encode(['wge' => 1] + $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    }

    /**
     * POST /api/backups/{id}/download: the ticket. GET /api/backups/download/{ticket}: the zip (its
     * body a function that sends it, the entry calling it in place of printing a string).
     */
    private function backupTakenOut(string $method, string $target, array $headers, #[\SensitiveParameter] ?string $token, array $account): array
    {
        $backups = $this->api->backups();
        if ($backups === null || $token === null) {
            return self::json(404, ['ok' => false, 'reason' => 'not-found']);
        }
        if ($method === 'POST' && preg_match('#^/api/backups/(' . self::BACKUP . ')/download$#D', $target, $m) === 1) {
            if (($headers['x-wge-request'] ?? '') !== '1') {
                return self::json(403, ['ok' => false, 'reason' => 'forbidden']);
            }
            if (!$this->accounts->identityConfirmed($token)) {
                return $this->failed('reauth', 403);
            }
            try {
                $ticket = $backups->downloadTicket($m[1], (string) $account['name'], $token);
            } catch (\Throwable $e) {
                // (Its file cannot be written: a full disk, or a link there.)
                error_log('wge: a backup taken out: ' . get_class($e) . ': ' . Db::errorShown($e));
                return self::json(500, ['ok' => false, 'reason' => 'failed']);
            }
            if ($ticket === null) {
                return self::json(409, ['ok' => false, 'reason' => 'not-complete']);
            }
            // Where the time cannot be extended (set_time_limit(0) refused), a large zip may be cut off
            // before its end: said before it starts (installer.md §16.1, 2026-12-13).
            $short = $this->limits?->cutShort();
            return self::json(200, ['ok' => true, 'ticket' => $ticket, 'seconds' => intdiv(Backups::DOWNLOAD_MS, 1000)]
                + ($short === null ? [] : ['timeLimit' => ['seconds' => $short, 'note' => Words::say('site.time-limit.download', ['seconds' => $short])]]));
        }
        if ($method !== 'GET' || preg_match('#^/api/backups/download/([0-9a-f]{64})$#D', $target, $t) !== 1) {
            return self::json(404, ['ok' => false, 'reason' => 'not-found']);
        }
        // The lock first: while another takes or puts one back, nothing is used up.
        $lock = $backups->lock();
        if ($lock === null) {
            return self::json(409, ['ok' => false, 'reason' => 'busy']);
        }
        // No time limit from here: the copy without the secrets and the zip's first reading of every
        // file (Zip::stream) come before the first byte, and may take long on a large backup. A
        // ticket used up by a request cut off is taken again by asking again (a new one each time).
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        try {
            $taken = $backups->useDownloadTicket($t[1], $token);
            $entries = $taken === null ? null : $backups->downloadEntries($taken['id']);
            $zip = $entries === null ? null : Zip::stream($entries, intdiv(($this->now)(), 1000));
        } catch (\Throwable $e) {
            $backups->downloadDone();
            $backups->unlock($lock);
            error_log('wge: a backup taken out: ' . get_class($e) . ': ' . Db::errorShown($e));
            return self::json(500, ['ok' => false, 'reason' => 'failed']);
        }
        if ($taken === null || $zip === null) {
            $backups->downloadDone();
            $backups->unlock($lock);
            return self::json(404, ['ok' => false, 'reason' => 'not-found']);
        }
        $name = (string) $account['name'];
        // (The ticket's POST is in the record as every POST is; this, that the zip was sent.)
        $this->record($name, '/api/backups/' . $taken['id'] . '/downloaded', 200);
        // Every admin told (sent before the zip by the entry: told even if its sending is cut off).
        if ($this->notices !== null) {
            foreach ($this->accounts->users() as $user) {
                if ($user['role'] === 'admin' && !$user['disabled']) {
                    $this->notices->backupDownloaded((string) $user['name'], $name, (string) $taken['id']);
                }
            }
        }
        $send = static function () use ($zip, $backups, $lock): void {
            try {
                // (Again: the entry may have counted the notices' time in between.)
                if (function_exists('set_time_limit')) {
                    @set_time_limit(0);
                }
                ($zip['send'])(static function (string $piece): void {
                    echo $piece;
                    flush();
                });
            } finally {
                $backups->downloadDone();
                $backups->unlock($lock);
            }
        };
        return [200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="wge-backup-' . $taken['id'] . '.zip"', 'Content-Length' => (string) $zip['length']] + self::HEADERS, $send];
    }

    // Who changed what, kept beside the data (not in the server's log, which others may read).
    private function record(string $actor, string $path, int $status): void
    {
        if ($this->auditFile === null) {
            return;
        }
        $more = $this->auditMore ?? [];
        $this->auditMore = null;
        $line = json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z', intdiv(($this->now)(), 1000)), 'actor' => $actor, 'path' => $this->auditPrefix . $path, 'status' => $status] + $more, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($this->auditFile, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    // Until there is a media library, the sample page's images come from the editor's sample folder
    // (as Front.php: the site is served elsewhere, so they are copied beside it).
    private function copySampleImages(): void
    {
        $dir = $this->siteDir . '/sample';
        foreach (glob($this->packages . '/editor/sample/*.svg') ?: [] as $image) {
            $copy = $dir . '/' . basename($image);
            if (!is_file($copy)) {
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                copy($image, $copy);
            }
        }
    }
}

/** A body Standalone::input does not decode (Api::jsonFits): answered 413 "too-large" by handle(). */
final class BodyTooLarge extends \RuntimeException
{
}
