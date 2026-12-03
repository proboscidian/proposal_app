<?php
/**
 * IWW Proposals — runtime configuration
 * Settings are stored in the SQLite DB (table: settings).
 * Use config_get() / config_set() everywhere — never read this file directly.
 */
require_once __DIR__ . '/_db.php';

// Ensure settings table exists
db()->exec("
    CREATE TABLE IF NOT EXISTS settings (
        key   TEXT PRIMARY KEY,
        value TEXT DEFAULT ''
    );
");

function config_get(string $key, string $default = ''): string {
    $r = row('SELECT value FROM settings WHERE key=?', [$key]);
    return $r ? $r['value'] : $default;
}

function config_set(string $key, string $value): void {
    db()->exec("INSERT INTO settings(key,value) VALUES(" .
               db()->quote($key) . "," . db()->quote($value) . ")
               ON CONFLICT(key) DO UPDATE SET value=excluded.value");
}
