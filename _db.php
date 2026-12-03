<?php
/**
 * IWW Proposals — database bootstrap
 * SQLite via PDO; creates all tables on first run.
 */

define('DB_PATH',      __DIR__ . '/data/proposals.db');
define('UPLOADS_DIR',  __DIR__ . '/data/uploads/');
define('UPLOADS_URL',  '/proposals/data/uploads/');
define('SITE_URL',     rtrim(getenv('IWW_SITE_URL') ?: 'https://dev.industrialwebworks.net', '/'));
define('PROPOSALS_URL', SITE_URL . '/proposals');

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    // Fresh checkout: make sure runtime directories exist
    foreach ([__DIR__ . '/data', UPLOADS_DIR, __DIR__ . '/data/cache'] as $dir) {
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
    }
    if (!is_file(__DIR__ . '/data/.htaccess')) @file_put_contents(__DIR__ . '/data/.htaccess', "Deny from all\n");
    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON;');
    _migrate($pdo);
    return $pdo;
}

function _migrate(PDO $db): void {
    $db->exec("
    CREATE TABLE IF NOT EXISTS proposals (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        slug         TEXT    UNIQUE NOT NULL,
        title        TEXT    NOT NULL,
        subtitle     TEXT    DEFAULT '',
        client_name  TEXT    DEFAULT '',
        client_co    TEXT    DEFAULT '',
        client_email TEXT    DEFAULT '',
        status       TEXT    DEFAULT 'draft',
        theme        TEXT    DEFAULT 'ocean',
        password     TEXT    DEFAULT '',
        iww_name     TEXT    DEFAULT 'Industrial Web Works',
        iww_email    TEXT    DEFAULT 'sites@industrialwebworks.net',
        iww_phone    TEXT    DEFAULT '727-631-0249',
        created_at   TEXT    DEFAULT (datetime('now')),
        updated_at   TEXT    DEFAULT (datetime('now'))
    );

    CREATE TABLE IF NOT EXISTS sections (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        proposal_id INTEGER NOT NULL REFERENCES proposals(id) ON DELETE CASCADE,
        type        TEXT    NOT NULL,
        sort_order  INTEGER DEFAULT 0,
        heading     TEXT    DEFAULT '',
        body        TEXT    DEFAULT '',
        data        TEXT    DEFAULT '{}'
    );

    CREATE TABLE IF NOT EXISTS pricing_items (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        proposal_id  INTEGER NOT NULL REFERENCES proposals(id) ON DELETE CASCADE,
        name         TEXT    NOT NULL,
        description  TEXT    DEFAULT '',
        qty          REAL    DEFAULT 1,
        unit_price   REAL    NOT NULL DEFAULT 0,
        recur        TEXT    DEFAULT 'once',
        sort_order   INTEGER DEFAULT 0
    );

    CREATE TABLE IF NOT EXISTS images (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        proposal_id INTEGER REFERENCES proposals(id) ON DELETE SET NULL,
        filename    TEXT    NOT NULL,
        orig_name   TEXT    DEFAULT '',
        caption     TEXT    DEFAULT '',
        created_at  TEXT    DEFAULT (datetime('now'))
    );

    CREATE TABLE IF NOT EXISTS views (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        proposal_id INTEGER NOT NULL REFERENCES proposals(id) ON DELETE CASCADE,
        ip          TEXT    DEFAULT '',
        device      TEXT    DEFAULT 'Desktop',
        ua          TEXT    DEFAULT '',
        internal    INTEGER DEFAULT 0,
        viewed_at   TEXT    DEFAULT (datetime('now'))
    );

    CREATE TABLE IF NOT EXISTS signatures (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        proposal_id  INTEGER NOT NULL REFERENCES proposals(id) ON DELETE CASCADE,
        name         TEXT    NOT NULL,
        email        TEXT    NOT NULL,
        title        TEXT    DEFAULT '',
        company      TEXT    DEFAULT '',
        status       TEXT    DEFAULT 'pending',
        token        TEXT    UNIQUE NOT NULL,
        ip           TEXT    DEFAULT '',
        ua           TEXT    DEFAULT '',
        submitted_at TEXT    DEFAULT (datetime('now')),
        confirmed_at TEXT,
        confirmed_ip TEXT    DEFAULT ''
    );

    CREATE TABLE IF NOT EXISTS settings (
        key   TEXT PRIMARY KEY,
        value TEXT DEFAULT ''
    );

    CREATE TABLE IF NOT EXISTS users (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        name          TEXT    NOT NULL,
        email         TEXT    UNIQUE NOT NULL,
        password_hash TEXT    NOT NULL,
        role          TEXT    DEFAULT 'creator',
        phone         TEXT    DEFAULT '',
        active        INTEGER DEFAULT 1,
        created_at    TEXT    DEFAULT (datetime('now'))
    );

    CREATE TABLE IF NOT EXISTS clients (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        name       TEXT    DEFAULT '',
        company    TEXT    DEFAULT '',
        email      TEXT    DEFAULT '',
        phone      TEXT    DEFAULT '',
        website    TEXT    DEFAULT '',
        logo_file  TEXT    DEFAULT '',
        notes      TEXT    DEFAULT '',
        created_at TEXT    DEFAULT (datetime('now'))
    );

    CREATE TABLE IF NOT EXISTS llm_providers (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        provider      TEXT    NOT NULL,
        label         TEXT    DEFAULT '',
        api_key       TEXT    DEFAULT '',
        base_url      TEXT    DEFAULT '',
        default_model TEXT    DEFAULT '',
        is_default    INTEGER DEFAULT 0,
        active        INTEGER DEFAULT 1
    );

    CREATE TABLE IF NOT EXISTS library_items (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        type       TEXT    DEFAULT 'text',
        title      TEXT    NOT NULL,
        keywords   TEXT    DEFAULT '',
        category   TEXT    DEFAULT '',
        content    TEXT    DEFAULT '',
        filename   TEXT    DEFAULT '',
        created_by INTEGER,
        created_at TEXT    DEFAULT (datetime('now'))
    );

    CREATE TABLE IF NOT EXISTS catalog_items (
        id                  INTEGER PRIMARY KEY AUTOINCREMENT,
        name                TEXT    NOT NULL,
        description         TEXT    DEFAULT '',
        unit_price          REAL    DEFAULT 0,
        unit_label          TEXT    DEFAULT 'flat',
        default_qty         REAL    DEFAULT 1,
        recur               TEXT    DEFAULT 'once',
        is_optional_default INTEGER DEFAULT 0,
        category            TEXT    DEFAULT '',
        active              INTEGER DEFAULT 1
    );

    CREATE TABLE IF NOT EXISTS proposal_sends (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        proposal_id  INTEGER NOT NULL REFERENCES proposals(id) ON DELETE CASCADE,
        sent_by      INTEGER,
        to_email     TEXT    DEFAULT '',
        subject      TEXT    DEFAULT '',
        cover_letter TEXT    DEFAULT '',
        sent_at      TEXT    DEFAULT (datetime('now'))
    );

    CREATE TABLE IF NOT EXISTS proposal_decks (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        proposal_id INTEGER UNIQUE NOT NULL REFERENCES proposals(id) ON DELETE CASCADE,
        slides_json TEXT    DEFAULT '[]',
        updated_at  TEXT    DEFAULT (datetime('now'))
    );
    ");

    // ── Additive column migrations (safe to re-run) ──────────────────────
    _addColumn($db, 'proposals',     'created_by',          'INTEGER');
    _addColumn($db, 'proposals',     'client_id',           'INTEGER');
    _addColumn($db, 'proposals',     'client_logo',         "TEXT DEFAULT ''");
    _addColumn($db, 'proposals',     'is_template',         'INTEGER DEFAULT 0');
    _addColumn($db, 'proposals',     'payment_url',         "TEXT DEFAULT ''");
    _addColumn($db, 'proposals',     'webhook_url',         "TEXT DEFAULT ''");
    _addColumn($db, 'proposals',     'source_url',          "TEXT DEFAULT ''");
    _addColumn($db, 'sections',      'parent_id',           'INTEGER');
    _addColumn($db, 'pricing_items', 'catalog_item_id',     'INTEGER');
    _addColumn($db, 'pricing_items', 'unit_label',          "TEXT DEFAULT 'flat'");
    _addColumn($db, 'pricing_items', 'is_optional',         'INTEGER DEFAULT 0');
    _addColumn($db, 'pricing_items', 'is_selected_default', 'INTEGER DEFAULT 1');
    _addColumn($db, 'signatures',    'selected_items_json', "TEXT DEFAULT ''");
    _addColumn($db, 'signatures',    'final_once_total',    'REAL DEFAULT 0');
    _addColumn($db, 'signatures',    'final_recur_total',   'REAL DEFAULT 0');

    // ── Seed initial admin user if none exists ───────────────────────────
    $hasUsers = $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if (!$hasUsers) {
        $st = $db->prepare('INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,?)');
        // No hardcoded default password: use IWW_ADMIN_PASSWORD if set, otherwise generate one
        // and write it to data/INITIAL_ADMIN_PASSWORD.txt (delete the file after first login).
        $adminEmail = getenv('IWW_ADMIN_EMAIL') ?: 'sites@industrialwebworks.net';
        $adminPass  = getenv('IWW_ADMIN_PASSWORD');
        if (!$adminPass) {
            $adminPass = bin2hex(random_bytes(8));
            @file_put_contents(__DIR__ . '/data/INITIAL_ADMIN_PASSWORD.txt',
                "Email: $adminEmail\nPassword: $adminPass\n(Delete this file after first login.)\n");
        }
        $st->execute(['IWW Admin', $adminEmail, password_hash($adminPass, PASSWORD_DEFAULT), 'admin']);
    }
}

function _addColumn(PDO $db, string $table, string $col, string $def): void {
    $cols = $db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array($col, $cols)) {
        $db->exec("ALTER TABLE $table ADD COLUMN $col $def");
    }
}

// ── Convenience query helpers ─────────────────────────────────────────────

function q(string $sql, array $params = []): PDOStatement {
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function row(string $sql, array $params = []): ?array {
    $r = q($sql, $params)->fetch();
    return $r ?: null;
}

function rows(string $sql, array $params = []): array {
    return q($sql, $params)->fetchAll();
}

function insertId(): int {
    return (int) db()->lastInsertId();
}

// ── Slug helpers ──────────────────────────────────────────────────────────

function makeSlug(string $text): string {
    $s = strtolower(trim($text));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim($s, '-');
    // ensure unique
    $base = $s;
    $n    = 2;
    while (row('SELECT id FROM proposals WHERE slug = ?', [$s])) {
        $s = $base . '-' . $n++;
    }
    return $s;
}

// ── Theme definitions ─────────────────────────────────────────────────────

function themes(): array {
    return [
        'ocean'      => ['label'=>'Ocean Teal',      'bg'=>'#091828','accent'=>'#06c4b0','cta'=>'#f97316'],
        'industrial' => ['label'=>'Industrial Dark',  'bg'=>'#0d0f14','accent'=>'#f97316','cta'=>'#f97316'],
        'hydraulic'  => ['label'=>'Hydraulic Blue',   'bg'=>'#070e1a','accent'=>'#3b82f6','cta'=>'#f97316'],
        'forest'     => ['label'=>'Forest Green',     'bg'=>'#091812','accent'=>'#22c55e','cta'=>'#f5c842'],
        'slate'      => ['label'=>'Slate & Coral',    'bg'=>'#0f1117','accent'=>'#e11d48','cta'=>'#f97316'],
    ];
}

// ── IP / device helpers ───────────────────────────────────────────────────

function clientIp(): string {
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'];
    return trim(explode(',', $ip)[0]);
}

function detectDevice(string $ua): string {
    if (preg_match('/iPad/i', $ua))              return 'Tablet';
    if (preg_match('/Mobile|Android|iPhone/i', $ua)) return 'Mobile';
    return 'Desktop';
}

function browserName(string $ua): string {
    if (str_contains($ua,'Edg'))     return 'Edge';
    if (str_contains($ua,'Chrome'))  return 'Chrome';
    if (str_contains($ua,'Firefox')) return 'Firefox';
    if (str_contains($ua,'Safari'))  return 'Safari';
    return 'Browser';
}
