<?php

declare(strict_types=1);

/**
 * Closes a query once its row has been read. A half-read query keeps an old view of the
 * database open, and the next write then fails at once with "database is locked" if
 * anything else has saved in the meantime. Use fetchAll() or foreach to read several rows.
 */
final class ScoutStatement extends PDOStatement
{
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        $this->closeCursor();
        return $row;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $value = parent::fetchColumn($column);
        $this->closeCursor();
        return $value;
    }
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $path = scout_config()['db_path'];
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0770, true);
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_STATEMENT_CLASS => [ScoutStatement::class],
    ]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    db_migrate($pdo);
    return $pdo;
}

function db_migrate(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS brands (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    shop_url TEXT,
    never_show INTEGER NOT NULL DEFAULT 0,
    source TEXT NOT NULL DEFAULT 'brief',
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS shops (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    brand_id INTEGER,
    name TEXT NOT NULL,
    url TEXT NOT NULL UNIQUE,
    platform TEXT,
    last_checked_at TEXT,
    last_status TEXT,
    check_cursor INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY (brand_id) REFERENCES brands(id)
);

CREATE TABLE IF NOT EXISTS products (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    shop_id INTEGER,
    external_id TEXT,
    url TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL,
    brand TEXT,
    product_type TEXT,
    colour TEXT,
    image_url TEXT,
    price REAL,
    compare_at_price REAL,
    currency TEXT,
    available INTEGER,
    on_sale INTEGER NOT NULL DEFAULT 0,
    first_seen_at TEXT NOT NULL,
    last_seen_at TEXT NOT NULL,
    FOREIGN KEY (shop_id) REFERENCES shops(id)
);

CREATE TABLE IF NOT EXISTS price_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id INTEGER NOT NULL,
    price REAL NOT NULL,
    seen_at TEXT NOT NULL,
    FOREIGN KEY (product_id) REFERENCES products(id)
);

CREATE TABLE IF NOT EXISTS suggestions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id INTEGER,
    url TEXT NOT NULL,
    title TEXT NOT NULL,
    brand TEXT,
    image_url TEXT,
    price REAL,
    compare_at_price REAL,
    on_sale INTEGER NOT NULL DEFAULT 0,
    reason TEXT,
    explore INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'pending',
    created_at TEXT NOT NULL,
    decided_at TEXT,
    FOREIGN KEY (product_id) REFERENCES products(id)
);

CREATE TABLE IF NOT EXISTS feedback (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    suggestion_id INTEGER,
    decision TEXT NOT NULL,
    reason TEXT,
    tags_json TEXT,
    created_at TEXT NOT NULL,
    FOREIGN KEY (suggestion_id) REFERENCES suggestions(id)
);

CREATE TABLE IF NOT EXISTS notes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    body TEXT NOT NULL,
    interpretation TEXT,
    effects_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS wardrobe (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    bought_on TEXT,
    brand TEXT,
    retailer TEXT,
    item TEXT NOT NULL,
    category TEXT,
    colour TEXT,
    size TEXT,
    price REAL,
    status TEXT NOT NULL DEFAULT 'kept'
);

CREATE TABLE IF NOT EXISTS claude_usage (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    at INTEGER NOT NULL,
    searches INTEGER NOT NULL DEFAULT 0,
    tokens INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS remember_tokens (
    token_hash TEXT PRIMARY KEY,
    password_mark TEXT NOT NULL,
    expires_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS api_tokens (
    token_hash TEXT PRIMARY KEY,
    password_mark TEXT NOT NULL,
    expires_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS tweaks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind TEXT NOT NULL,
    title TEXT NOT NULL,
    why TEXT NOT NULL DEFAULT '',
    payload_json TEXT NOT NULL DEFAULT '{}',
    status TEXT NOT NULL DEFAULT 'open',
    created_at TEXT NOT NULL,
    decided_at TEXT
);

CREATE TABLE IF NOT EXISTS preference_scores (
    tag TEXT PRIMARY KEY,
    score REAL NOT NULL,
    updated_at TEXT NOT NULL
);
SQL);

    db_add_column($pdo, 'products', 'description', 'TEXT');
    db_add_column($pdo, 'products', 'retailer', 'TEXT');
    db_add_column($pdo, 'products', 'source', "TEXT NOT NULL DEFAULT 'shop'");
    db_add_column($pdo, 'suggestions', 'retailer', 'TEXT');
    db_add_column($pdo, 'suggestions', 'currency', 'TEXT');
    db_add_column($pdo, 'suggestions', 'saved_price', 'REAL');
    db_add_column($pdo, 'suggestions', 'seen_price', 'REAL');
    db_add_column($pdo, 'suggestions', 'alerted_price', 'REAL');
    db_add_column($pdo, 'products', 'sizes_json', 'TEXT');
    db_add_column($pdo, 'products', 'stock_checked_at', 'TEXT');
    db_add_column($pdo, 'products', 'check_status', "TEXT NOT NULL DEFAULT ''");
    db_add_column($pdo, 'products', 'check_tried_at', 'TEXT');
    db_add_column($pdo, 'products', 'category', 'TEXT');
    db_add_column($pdo, 'products', 'bobble', 'INTEGER');
    db_add_column($pdo, 'feedback', 'product_url', 'TEXT');
    db_add_column($pdo, 'feedback', 'product_title', 'TEXT');
    db_add_column($pdo, 'feedback', 'interpretation', 'TEXT');
    db_add_column($pdo, 'feedback', 'weights_json', 'TEXT');
    preferences_merge_aliases();
}

function db_add_column(PDO $pdo, string $table, string $column, string $definition): void
{
    $columns = array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(), 'name');
    if (!in_array($column, $columns, true)) {
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }
}

function setting_get(string $key, ?string $default = null): ?string
{
    $stmt = db()->prepare('SELECT value FROM settings WHERE key = ?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? $default : (string) $value;
}

function setting_set(string $key, string $value): void
{
    $stmt = db()->prepare('INSERT INTO settings(key, value) VALUES(?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    $stmt->execute([$key, $value]);
}

function now_iso(): string
{
    return gmdate('c');
}
