<?php
// The table catalog (docs/design/mysql.md §2.4, §6 3): every table WebGenEngine makes, with its
// indexes and the columns added to it later, as its class writes them (spaces made one).
//
// On SQLite it is not read: the code makes each table when it first needs it, as before. On MySQL
// and MariaDB, MysqlDb makes every table here, with its indexes and columns, when a database is first
// opened and when this catalog has changed (a version that adds a table, an index or a column),
// outside any transaction; the code's own CREATE TABLE then only notes the table in the ledger.
//
// A table, an index or a column added to a class: its statement here too, under its table, the same
// text as in the class. test-db.php (part 4) reads every CREATE TABLE, CREATE INDEX and ALTER TABLE …
// ADD COLUMN of packages/server/*.php and says what is missing here, and where. The statements are
// written here and not taken from the classes: some classes are not among a rental server's files
// (tools/build-rental.php), and MysqlDb reads the whole catalog when it opens a database.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class Schema
{
    /** By table (the file that makes it above): its CREATE TABLE, then its CREATE INDEXes and ADD COLUMNs. */
    public const TABLES = [
        // Accounts.php
        'users' => [
            "CREATE TABLE IF NOT EXISTS users ( name TEXT PRIMARY KEY, password_hash TEXT NOT NULL, role TEXT NOT NULL CHECK (role IN ('admin', 'editor', 'writer')), disabled INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL, password_at INTEGER NOT NULL )",
        ],
        'sessions' => [
            'CREATE TABLE IF NOT EXISTS sessions ( token_hash TEXT PRIMARY KEY, user TEXT NOT NULL REFERENCES users(name) ON DELETE CASCADE, created_at INTEGER NOT NULL, seen_at INTEGER NOT NULL )',
            'CREATE INDEX IF NOT EXISTS sessions_user ON sessions (user)',
        ],
        'login_attempts' => [
            "CREATE TABLE IF NOT EXISTS login_attempts ( id INTEGER PRIMARY KEY, name TEXT NOT NULL, at INTEGER NOT NULL, source TEXT NOT NULL DEFAULT '' )",
            'CREATE INDEX IF NOT EXISTS login_attempts_name ON login_attempts (name, at)',
            "ALTER TABLE login_attempts ADD COLUMN source TEXT NOT NULL DEFAULT ''",
        ],
        'second_factors' => [
            'CREATE TABLE IF NOT EXISTS second_factors ( user TEXT PRIMARY KEY REFERENCES users(name) ON DELETE CASCADE, secret TEXT, confirmed_at INTEGER, last_step INTEGER NOT NULL DEFAULT 0, failures INTEGER NOT NULL DEFAULT 0, missed INTEGER NOT NULL DEFAULT 0, pending TEXT, pending_at INTEGER )',
        ],
        'recovery_codes' => [
            'CREATE TABLE IF NOT EXISTS recovery_codes ( id INTEGER PRIMARY KEY, user TEXT NOT NULL REFERENCES users(name) ON DELETE CASCADE, code_hash TEXT NOT NULL, used_at INTEGER )',
            'CREATE INDEX IF NOT EXISTS recovery_codes_user ON recovery_codes (user)',
        ],
        'session_info' => [
            "CREATE TABLE IF NOT EXISTS session_info ( token_hash TEXT PRIMARY KEY, agent TEXT NOT NULL DEFAULT '', second INTEGER NOT NULL DEFAULT 0, confirmed_at INTEGER )",
        ],
        'account_prefs' => [
            "CREATE TABLE IF NOT EXISTS account_prefs ( name TEXT PRIMARY KEY REFERENCES users(name) ON DELETE CASCADE, lang TEXT NOT NULL DEFAULT 'auto', last_lang TEXT )",
        ],
        'external_accounts' => [
            "CREATE TABLE IF NOT EXISTS external_accounts ( issuer TEXT NOT NULL, subject TEXT NOT NULL, user TEXT NOT NULL UNIQUE REFERENCES users(name) ON DELETE CASCADE, display TEXT NOT NULL DEFAULT '', created_at INTEGER NOT NULL, seen_at INTEGER NOT NULL, PRIMARY KEY (issuer, subject) )",
        ],
        'operator_files' => [
            'CREATE TABLE IF NOT EXISTS operator_files ( name TEXT PRIMARY KEY, stamp TEXT NOT NULL, at INTEGER NOT NULL )',
        ],
        // (The access keys of AccessKeys.php: made by Accounts, beside the sessions; docs/design/mcp.md §7.)
        'access_keys' => [
            "CREATE TABLE IF NOT EXISTS access_keys ( id TEXT PRIMARY KEY, user TEXT NOT NULL REFERENCES users(name) ON DELETE CASCADE, label TEXT NOT NULL, scope TEXT NOT NULL CHECK (scope IN ('read', 'edit', 'publish')), key_hash TEXT NOT NULL UNIQUE, hint TEXT NOT NULL, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, last_used_at INTEGER, manage INTEGER NOT NULL DEFAULT 0 )",
            'CREATE INDEX IF NOT EXISTS access_keys_user ON access_keys (user)',
            'ALTER TABLE access_keys ADD COLUMN manage INTEGER NOT NULL DEFAULT 0',
        ],
        // Proposals.php (docs/design/mcp.md §5.2)
        'agent_proposals' => [
            "CREATE TABLE IF NOT EXISTS agent_proposals ( id INTEGER PRIMARY KEY, user TEXT NOT NULL REFERENCES users(name) ON DELETE CASCADE, key_id TEXT NOT NULL, kind TEXT NOT NULL, wanted TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', made_at INTEGER NOT NULL )",
            'CREATE INDEX IF NOT EXISTS agent_proposals_user ON agent_proposals (user)',
        ],
        // ExternalLogin.php
        'external_flows' => [
            "CREATE TABLE IF NOT EXISTS external_flows ( state_hash TEXT PRIMARY KEY, binding_hash TEXT NOT NULL, nonce TEXT NOT NULL, verifier TEXT NOT NULL, purpose TEXT NOT NULL CHECK (purpose IN ('login', 'reauth')), session_hash TEXT, origin TEXT NOT NULL, base TEXT NOT NULL, next TEXT NOT NULL, source TEXT NOT NULL DEFAULT '', device TEXT, created_at INTEGER NOT NULL )",
            'CREATE INDEX IF NOT EXISTS external_flows_created ON external_flows (created_at)',
        ],
        'external_begins' => [
            'CREATE TABLE IF NOT EXISTS external_begins ( id INTEGER PRIMARY KEY, source TEXT NOT NULL, at INTEGER NOT NULL )',
            'CREATE INDEX IF NOT EXISTS external_begins_source ON external_begins (source, at)',
            'CREATE INDEX IF NOT EXISTS external_begins_at ON external_begins (at)',
        ],
        // Api.php
        'page_lang' => [
            'CREATE TABLE IF NOT EXISTS page_lang ( id TEXT PRIMARY KEY REFERENCES pages(id), lang TEXT NOT NULL, "of" TEXT NOT NULL REFERENCES pages(id), based_on INTEGER )',
        ],
        'part_meta' => [
            'CREATE TABLE IF NOT EXISTS part_meta ( id TEXT PRIMARY KEY REFERENCES pages(id), label TEXT NOT NULL, slots TEXT NOT NULL )',
        ],
        'part_problems' => [
            'CREATE TABLE IF NOT EXISTS part_problems ( id TEXT PRIMARY KEY, problems TEXT NOT NULL, at INTEGER NOT NULL )',
        ],
        'part_used_slots' => [
            'CREATE TABLE IF NOT EXISTS part_used_slots ( id TEXT NOT NULL, slot TEXT NOT NULL, used_at INTEGER NOT NULL, PRIMARY KEY (id, slot) )',
        ],
        'raw_html' => [
            'CREATE TABLE IF NOT EXISTS raw_html ( page TEXT NOT NULL, hash TEXT NOT NULL, content TEXT NOT NULL, actor TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY (page, hash) )',
        ],
        'page_layout' => [
            'CREATE TABLE IF NOT EXISTS page_layout ( id TEXT PRIMARY KEY REFERENCES pages(id), layout TEXT NOT NULL )',
        ],
        'post_titles' => [
            'CREATE TABLE IF NOT EXISTS post_titles ( id TEXT PRIMARY KEY REFERENCES pages(id), version INTEGER NOT NULL, at INTEGER NOT NULL )',
        ],
        // Cron.php
        'cron_runs' => [
            "CREATE TABLE IF NOT EXISTS cron_runs ( started_at INTEGER NOT NULL, finished_at INTEGER, sapi TEXT NOT NULL, php TEXT NOT NULL, php_version TEXT NOT NULL, report TEXT NOT NULL DEFAULT '{}' )",
        ],
        // Design.php
        'design_draft' => [
            "CREATE TABLE IF NOT EXISTS design_draft ( id INTEGER PRIMARY KEY CHECK (id = 1), design TEXT NOT NULL, revision INTEGER NOT NULL, saved_at INTEGER NOT NULL, actor TEXT NOT NULL DEFAULT '' )",
        ],
        'design_versions' => [
            "CREATE TABLE IF NOT EXISTS design_versions ( n INTEGER PRIMARY KEY, design TEXT NOT NULL, published_at INTEGER NOT NULL, actor TEXT NOT NULL DEFAULT '', undone_at INTEGER )",
        ],
        // Editions.php (its columns since and written are added to an older table there, by names put together)
        'edition_visibility' => [
            "CREATE TABLE IF NOT EXISTS edition_visibility ( id TEXT PRIMARY KEY, visibility TEXT NOT NULL CHECK (visibility IN ('public', 'noindex', 'private')), since INTEGER, written TEXT )",
        ],
        'editions' => [
            "CREATE TABLE IF NOT EXISTS editions ( id TEXT PRIMARY KEY, label TEXT NOT NULL, state TEXT NOT NULL CHECK (state IN ('live', 'preparing', 'past')), dir TEXT NOT NULL UNIQUE, archive_path TEXT UNIQUE, created_at INTEGER NOT NULL, switched_at INTEGER )",
            "CREATE UNIQUE INDEX IF NOT EXISTS editions_one_live ON editions (state) WHERE state = 'live'",
        ],
        'edition_switches' => [
            'CREATE TABLE IF NOT EXISTS edition_switches ( n INTEGER PRIMARY KEY, at INTEGER NOT NULL, from_id TEXT NOT NULL, to_id TEXT NOT NULL, archive_path TEXT NOT NULL, record TEXT NOT NULL, undone_at INTEGER )',
        ],
        'edition_folders' => [
            'CREATE TABLE IF NOT EXISTS edition_folders ( id TEXT PRIMARY KEY, folder TEXT NOT NULL UNIQUE, since INTEGER NOT NULL )',
        ],
        'edition_renames' => [
            'CREATE TABLE IF NOT EXISTS edition_renames ( old_id TEXT PRIMARY KEY, new_id TEXT NOT NULL, at INTEGER NOT NULL )',
        ],
        'folder_renames' => [
            'CREATE TABLE IF NOT EXISTS folder_renames ( old_path TEXT PRIMARY KEY, new_path TEXT NOT NULL, at INTEGER NOT NULL )',
        ],
        // FormNotices.php
        'form_notify' => [
            'CREATE TABLE IF NOT EXISTS form_notify ( id INTEGER PRIMARY KEY CHECK (id = 1), enabled INTEGER NOT NULL, recipients TEXT NOT NULL, content INTEGER NOT NULL, since INTEGER NOT NULL, changed_at INTEGER NOT NULL )',
        ],
        'form_notices' => [
            'CREATE TABLE IF NOT EXISTS form_notices ( id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, test INTEGER NOT NULL, first INTEGER NOT NULL, last INTEGER NOT NULL, count INTEGER NOT NULL, ok INTEGER, error TEXT )',
        ],
        // FormRules.php
        'rule_runs' => [
            'CREATE TABLE IF NOT EXISTS rule_runs ( id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, message INTEGER NOT NULL, rule TEXT NOT NULL, action TEXT NOT NULL, state TEXT NOT NULL, reason TEXT, entry TEXT )',
            'CREATE INDEX IF NOT EXISTS rule_runs_at ON rule_runs (at)',
        ],
        'rule_entries' => [
            'CREATE TABLE IF NOT EXISTS rule_entries ( page TEXT PRIMARY KEY, rule TEXT NOT NULL, at INTEGER NOT NULL )',
            'CREATE INDEX IF NOT EXISTS rule_entries_at ON rule_entries (at)',
        ],
        // Forms.php
        'form_messages' => [
            'CREATE TABLE IF NOT EXISTS form_messages ( id INTEGER PRIMARY KEY AUTOINCREMENT, page TEXT NOT NULL, form TEXT NOT NULL, at INTEGER NOT NULL, fields TEXT NOT NULL, read_at INTEGER )',
            'CREATE INDEX IF NOT EXISTS form_messages_at ON form_messages (at)',
        ],
        // Integrity.php
        'integrity_state' => [
            'CREATE TABLE IF NOT EXISTS integrity_state (k TEXT PRIMARY KEY, v TEXT NOT NULL)',
        ],
        // Media.php
        'media' => [
            'CREATE TABLE IF NOT EXISTS media ( file TEXT PRIMARY KEY, name TEXT, bytes INTEGER NOT NULL, width INTEGER, height INTEGER, at INTEGER NOT NULL )',
        ],
        // MovedPages.php
        'moved_pages_hidden' => [
            'CREATE TABLE IF NOT EXISTS moved_pages_hidden ( path TEXT PRIMARY KEY, archive_path TEXT NOT NULL, switch_n INTEGER NOT NULL, sha256 TEXT NOT NULL, html TEXT NOT NULL )',
        ],
        'moved_pages' => [
            'CREATE TABLE IF NOT EXISTS moved_pages ( path TEXT PRIMARY KEY, archive_path TEXT NOT NULL, switch_n INTEGER NOT NULL, sha256 TEXT NOT NULL )',
        ],
        // Standalone.php
        'page_presence' => [
            'CREATE TABLE IF NOT EXISTS page_presence ( id TEXT PRIMARY KEY, page TEXT NOT NULL, session TEXT NOT NULL, user TEXT NOT NULL, seen_at INTEGER NOT NULL )',
            'CREATE INDEX IF NOT EXISTS page_presence_page ON page_presence (page, seen_at)',
            'CREATE INDEX IF NOT EXISTS page_presence_seen ON page_presence (seen_at)',
            'CREATE INDEX IF NOT EXISTS page_presence_session ON page_presence (session)',
        ],
        // Notices.php
        'login_devices' => [
            'CREATE TABLE IF NOT EXISTS login_devices ( token_hash TEXT NOT NULL, user TEXT NOT NULL, first_at INTEGER NOT NULL, last_at INTEGER NOT NULL, kind TEXT NOT NULL, session TEXT, PRIMARY KEY (token_hash, user) )',
            'ALTER TABLE login_devices ADD COLUMN session TEXT',
        ],
        'mail_notices' => [
            'CREATE TABLE IF NOT EXISTS mail_notices ( id INTEGER PRIMARY KEY, at INTEGER NOT NULL, kind TEXT NOT NULL, user TEXT NOT NULL, page TEXT, ok INTEGER, error TEXT )',
        ],
        'security_notices' => [
            'CREATE TABLE IF NOT EXISTS security_notices ( topic TEXT PRIMARY KEY, bad INTEGER NOT NULL, told INTEGER NOT NULL, tried INTEGER NOT NULL )',
        ],
        'user_mail' => [
            'CREATE TABLE IF NOT EXISTS user_mail ( user TEXT PRIMARY KEY REFERENCES users(name) ON DELETE CASCADE, address TEXT, confirmed_at INTEGER, pending TEXT, code_hash TEXT, pending_at INTEGER, tries INTEGER NOT NULL DEFAULT 0, login INTEGER NOT NULL DEFAULT 1, review INTEGER NOT NULL DEFAULT 1, changed_at INTEGER NOT NULL )',
        ],
        // PageStore.php
        'pages' => [
            'CREATE TABLE IF NOT EXISTS pages ( id TEXT PRIMARY KEY, draft_source TEXT NOT NULL, draft_revision INTEGER NOT NULL, draft_saved_at INTEGER, published INTEGER, next_id INTEGER NOT NULL )',
        ],
        'versions' => [
            'CREATE TABLE IF NOT EXISTS versions ( page TEXT NOT NULL REFERENCES pages(id), id INTEGER NOT NULL, kind TEXT NOT NULL, at INTEGER NOT NULL, revision INTEGER NOT NULL, source TEXT NOT NULL, previous INTEGER, PRIMARY KEY (page, id) )',
        ],
        'page_meta' => [
            "CREATE TABLE IF NOT EXISTS page_meta ( id TEXT PRIMARY KEY REFERENCES pages(id), title TEXT NOT NULL, date TEXT NOT NULL, description TEXT NOT NULL DEFAULT '' )",
            "ALTER TABLE page_meta ADD COLUMN description TEXT NOT NULL DEFAULT ''",
            'ALTER TABLE page_meta ADD COLUMN path TEXT',
            "ALTER TABLE page_meta ADD COLUMN featured TEXT NOT NULL DEFAULT ''",
            "ALTER TABLE page_meta ADD COLUMN seo_title TEXT NOT NULL DEFAULT ''",
            'ALTER TABLE page_meta ADD COLUMN noindex INTEGER NOT NULL DEFAULT 0',
        ],
        'site_files' => [
            'CREATE TABLE IF NOT EXISTS site_files ( path TEXT PRIMARY KEY, page TEXT NOT NULL )',
        ],
        'deleted_pages' => [
            'CREATE TABLE IF NOT EXISTS deleted_pages ( id TEXT PRIMARY KEY REFERENCES pages(id), at INTEGER NOT NULL )',
        ],
        'review_requests' => [
            'CREATE TABLE IF NOT EXISTS review_requests ( id INTEGER PRIMARY KEY, page TEXT NOT NULL REFERENCES pages(id), version INTEGER NOT NULL, note TEXT NOT NULL, requested_by TEXT NOT NULL, at INTEGER NOT NULL, state TEXT NOT NULL, decided_by TEXT, decided_at INTEGER, reason TEXT )',
            'CREATE INDEX IF NOT EXISTS review_requests_page ON review_requests (page, id)',
        ],
        // Passkeys.php
        'passkeys' => [
            "CREATE TABLE IF NOT EXISTS passkeys ( id INTEGER PRIMARY KEY AUTOINCREMENT, user TEXT NOT NULL REFERENCES second_factors(user) ON DELETE CASCADE, credential TEXT NOT NULL UNIQUE, user_handle TEXT NOT NULL, rp_id TEXT NOT NULL, public_key TEXT NOT NULL, alg INTEGER NOT NULL CHECK (alg IN (-7, -257)), sign_count INTEGER NOT NULL DEFAULT 0, name TEXT NOT NULL, transports TEXT NOT NULL DEFAULT '', synced INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL, used_at INTEGER, cose_alg INTEGER )",
            'CREATE INDEX IF NOT EXISTS passkeys_user ON passkeys (user)',
            'ALTER TABLE passkeys ADD COLUMN cose_alg INTEGER',
        ],
        'passkey_challenges' => [
            "CREATE TABLE IF NOT EXISTS passkey_challenges ( challenge_hash TEXT PRIMARY KEY, purpose TEXT NOT NULL CHECK (purpose IN ('register', 'used')), binding TEXT NOT NULL, user TEXT, user_handle TEXT, rp_id TEXT NOT NULL, created_at INTEGER NOT NULL )",
        ],
        'passkey_secrets' => [
            'CREATE TABLE IF NOT EXISTS passkey_secrets ( name TEXT PRIMARY KEY, value TEXT NOT NULL )',
        ],
        // PluginUi.php
        'plugin_ui_secrets' => [
            'CREATE TABLE IF NOT EXISTS plugin_ui_secrets ( name TEXT PRIMARY KEY, value TEXT NOT NULL )',
        ],
        // Plugins.php
        'plugin_state' => [
            'CREATE TABLE IF NOT EXISTS plugin_state ( id TEXT PRIMARY KEY, permissions TEXT NOT NULL, approved_at INTEGER NOT NULL, scripts INTEGER )',
            'ALTER TABLE plugin_state ADD COLUMN scripts INTEGER',
        ],
        'plugin_rule_offs' => [
            'CREATE TABLE IF NOT EXISTS plugin_rule_offs ( plugin TEXT NOT NULL, rule TEXT NOT NULL, off_at INTEGER NOT NULL, PRIMARY KEY (plugin, rule) )',
        ],
        'plugin_exports' => [
            'CREATE TABLE IF NOT EXISTS plugin_exports ( kind TEXT NOT NULL, name TEXT NOT NULL, sha256 TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY (kind, name, sha256) )',
        ],
        'plugin_styles' => [
            'CREATE TABLE IF NOT EXISTS plugin_styles ( hash TEXT PRIMARY KEY, result TEXT NOT NULL, at INTEGER NOT NULL )',
        ],
        // PreviewLinks.php
        'preview_links' => [
            'CREATE TABLE IF NOT EXISTS preview_links ( id INTEGER PRIMARY KEY, page TEXT NOT NULL, token_hash TEXT NOT NULL UNIQUE, made_by TEXT NOT NULL, made_at INTEGER NOT NULL, until INTEGER NOT NULL, revoked_at INTEGER )',
            'CREATE INDEX IF NOT EXISTS preview_links_page ON preview_links (page)',
        ],
        // PrivateView.php
        'view_tickets' => [
            'CREATE TABLE IF NOT EXISTS view_tickets (nonce TEXT PRIMARY KEY, until INTEGER NOT NULL)',
        ],
        // Redirects.php
        'redirects' => [
            'CREATE TABLE IF NOT EXISTS redirects ( from_path TEXT PRIMARY KEY, to_kind TEXT NOT NULL, to_id TEXT NOT NULL, origin TEXT NOT NULL, run INTEGER, at INTEGER NOT NULL, stub TEXT, stub_sha TEXT )',
        ],
        // Schedules.php
        'schedules' => [
            'CREATE TABLE IF NOT EXISTS schedules ( page TEXT PRIMARY KEY REFERENCES pages(id), at INTEGER NOT NULL, revision INTEGER NOT NULL, source TEXT NOT NULL, made_at INTEGER NOT NULL, failed TEXT )',
        ],
        // StoppedPages.php
        'stopped_pages' => [
            'CREATE TABLE IF NOT EXISTS stopped_pages (path TEXT PRIMARY KEY, sha256 TEXT NOT NULL)',
        ],
        // SvcAuth.php
        'svc_nonces' => [
            'CREATE TABLE IF NOT EXISTS svc_nonces (nonce TEXT PRIMARY KEY, at INTEGER NOT NULL)',
        ],
        // Taxonomy.php
        'terms' => [
            "CREATE TABLE IF NOT EXISTS terms ( id INTEGER PRIMARY KEY, kind TEXT NOT NULL, name TEXT NOT NULL, slug TEXT NOT NULL, parent INTEGER, description TEXT NOT NULL DEFAULT '', UNIQUE (kind, slug) )",
        ],
        'post_terms' => [
            'CREATE TABLE IF NOT EXISTS post_terms ( page TEXT NOT NULL, term INTEGER NOT NULL, PRIMARY KEY (page, term) )',
        ],
        // TopPage.php
        'top_page' => [
            "CREATE TABLE IF NOT EXISTS top_page ( path TEXT PRIMARY KEY, id TEXT NOT NULL, kind TEXT NOT NULL CHECK (kind IN ('redirect', 'stopped')), sha256 TEXT NOT NULL )",
        ],
        // WpImport.php
        'wp_import_items' => [
            "CREATE TABLE IF NOT EXISTS wp_import_items ( source TEXT PRIMARY KEY, page TEXT NOT NULL, run INTEGER NOT NULL, wp_id INTEGER NOT NULL, kind TEXT NOT NULL, terms TEXT NOT NULL DEFAULT '[]', sha256 TEXT NOT NULL DEFAULT '' )",
            "ALTER TABLE wp_import_items ADD COLUMN sha256 TEXT NOT NULL DEFAULT ''",
        ],
        'wp_imports' => [
            'CREATE TABLE IF NOT EXISTS wp_imports ( id INTEGER PRIMARY KEY, at INTEGER NOT NULL, actor TEXT NOT NULL, file TEXT NOT NULL, sha256 TEXT NOT NULL, created INTEGER NOT NULL, already INTEGER NOT NULL, report TEXT NOT NULL )',
        ],
        'wp_import_forms' => [
            "CREATE TABLE IF NOT EXISTS wp_import_forms ( site TEXT NOT NULL, cf7 INTEGER NOT NULL, hash TEXT NOT NULL DEFAULT '', name TEXT NOT NULL, pages TEXT NOT NULL DEFAULT '[]', run INTEGER NOT NULL, fields TEXT NOT NULL DEFAULT '', PRIMARY KEY (site, cf7, hash) )",
            "ALTER TABLE wp_import_forms ADD COLUMN fields TEXT NOT NULL DEFAULT ''",
        ],
    ];

    /** The catalog's version: MysqlDb makes what is missing when the one noted on a database is not this. */
    public static function digest(): string
    {
        return hash('sha256', json_encode(self::TABLES, JSON_THROW_ON_ERROR));
    }

    /** Whether $sql is a statement of the catalog (its spaces apart). */
    public static function has(string $sql): bool
    {
        static $all = null;
        $all ??= array_fill_keys(array_map(self::squash(...), array_merge(...array_values(self::TABLES))), true);
        return isset($all[self::squash($sql)]);
    }

    /** A statement with its spaces made one, as the catalog holds it. */
    public static function squash(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }
}
