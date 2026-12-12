<?php
declare(strict_types=1);

$cfgFile = __DIR__ . '/config.php';
$GLOBALS['CFG'] = require (is_file($cfgFile) ? $cfgFile : __DIR__ . '/config.sample.php');
date_default_timezone_set(cfg('timezone'));

require __DIR__ . '/mailer.php';

/** True once outgoing email is set up (a real SMTP password, or log-only mode for testing). */
function mail_ready(): bool
{
    $m = cfg('mail');
    return !empty($m['log_only']) || (($m['smtp_pass'] ?? '') !== '' && $m['smtp_pass'] !== 'CHANGE-ME');
}

function cfg(string $key, $default = null)
{
    return $GLOBALS['CFG'][$key] ?? $default;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $path = cfg('db_path');
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0770, true);
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000;');
    // schema.sql only uses CREATE ... IF NOT EXISTS, so it is re-run whenever SCHEMA_VERSION goes up
    $schemaVersion = 2;
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < $schemaVersion) {
        $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));
        $pdo->exec('PRAGMA user_version = ' . $schemaVersion);
    }
    return $pdo;
}

function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

/* ---------- sessions ---------- */

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_name('craic');
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
    session_start();
}

function current_user(): ?array
{
    start_session();
    $id = $_SESSION['uid'] ?? null;
    if (!$id) return null;
    $u = q('SELECT id, name, email, verified_at, created_at FROM users WHERE id = ?', [$id])->fetch();
    return $u ?: null;
}

/* ---------- helpers ---------- */

function token(): string
{
    return bin2hex(random_bytes(32));
}

/** A craic night runs 6am to 6am (local time), so a 1am lock-in still counts as tonight. */
function craic_night(?int $ts = null): string
{
    return date('Y-m-d', ($ts ?? time()) - 6 * 3600);
}

function now(): int
{
    return time();
}

/** Simple limiter: at most $max hits per $windowSec for one key (e.g. "login:1.2.3.4"). */
function rate_limited(string $key, int $max, int $windowSec): bool
{
    $since = now() - $windowSec;
    q('DELETE FROM hits WHERE at < ?', [now() - 86400]);
    $n = (int)q('SELECT COUNT(*) FROM hits WHERE k = ? AND at >= ?', [$key, $since])->fetchColumn();
    if ($n >= $max) return true;
    q('INSERT INTO hits (k, at) VALUES (?, ?)', [$key, now()]);
    return false;
}

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}
