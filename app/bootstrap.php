<?php
declare(strict_types=1);

$cfgFile = __DIR__ . '/config.php';
$GLOBALS['CFG'] = require (is_file($cfgFile) ? $cfgFile : __DIR__ . '/config.sample.php');
date_default_timezone_set(cfg('timezone'));

// Mail settings saved from the one-time /setup-mail/ page (see the mail-setup API) sit in data/mail.json,
// because config.php isn't writable by the web server. They take over from config.php's mail block.
$mailFile = dirname(cfg('db_path')) . '/mail.json';
if (is_file($mailFile) && is_array($saved = json_decode((string)file_get_contents($mailFile), true))) {
    $GLOBALS['CFG']['mail'] = array_merge($GLOBALS['CFG']['mail'], $saved);
}

// Stripe keys saved from the admin's /setup-payments/ page, kept beside the database and never sent to a browser.
$stripeFile = dirname(cfg('db_path')) . '/stripe.json';
if (is_file($stripeFile) && is_array($saved = json_decode((string)file_get_contents($stripeFile), true))) {
    $GLOBALS['CFG']['stripe'] = $saved;
}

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
    migrate($pdo);
    return $pdo;
}

/**
 * Database versions. schema.sql is the base (version 2); each later step runs once, in order,
 * tracked by SQLite's user_version.
 */
function migrate(PDO $pdo): void
{
    $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    $steps = [
        2 => fn() => $pdo->exec(file_get_contents(__DIR__ . '/schema.sql')),
        3 => fn() => $pdo->exec("
            ALTER TABLE users ADD COLUMN account_type TEXT NOT NULL DEFAULT 'drinker';
            ALTER TABLE users ADD COLUMN area TEXT;
            ALTER TABLE users ADD COLUMN town TEXT;
            ALTER TABLE users ADD COLUMN bio TEXT;
            ALTER TABLE users ADD COLUMN avatar TEXT;
            ALTER TABLE users ADD COLUMN session_ver INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE users ADD COLUMN password_changed_at INTEGER;
            ALTER TABLE users ADD COLUMN last_login_at INTEGER;
            -- pub owners claim a pub; claims are checked by hand
            CREATE TABLE IF NOT EXISTS claims (
              id         INTEGER PRIMARY KEY AUTOINCREMENT,
              user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              pub_id     TEXT,
              pub_name   TEXT,
              role       TEXT NOT NULL,
              phone      TEXT,
              message    TEXT,
              status     TEXT NOT NULL DEFAULT 'pending',
              created_at INTEGER NOT NULL,
              decided_at INTEGER
            );
            CREATE INDEX IF NOT EXISTS claims_user ON claims(user_id);
            CREATE INDEX IF NOT EXISTS claims_pub ON claims(pub_id, status);
            -- an approved owner's 'What's on' notice for their pub
            CREATE TABLE IF NOT EXISTS pub_notes (
              pub_id     TEXT PRIMARY KEY,
              user_id    INTEGER REFERENCES users(id) ON DELETE SET NULL,
              text       TEXT NOT NULL,
              updated_at INTEGER NOT NULL
            );
        "),
        4 => fn() => $pdo->exec("
            -- what a particular pint cost: one price per person per pub per drink (they can update it)
            CREATE TABLE IF NOT EXISTS prices (
              user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              pub_id  TEXT NOT NULL,
              drink   TEXT NOT NULL,
              price   REAL NOT NULL,
              at      INTEGER NOT NULL,
              PRIMARY KEY (user_id, pub_id, drink)
            );
            CREATE INDEX IF NOT EXISTS prices_pub ON prices(pub_id, drink);
            -- the drinks a pub has on
            CREATE TABLE IF NOT EXISTS pub_drinks (
              pub_id  TEXT NOT NULL,
              drink   TEXT NOT NULL,
              user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
              at      INTEGER NOT NULL,
              PRIMARY KEY (pub_id, drink)
            );
            -- photos of a pub, or of a poster / what's on
            CREATE TABLE IF NOT EXISTS photos (
              id         INTEGER PRIMARY KEY AUTOINCREMENT,
              pub_id     TEXT NOT NULL,
              user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              kind       TEXT NOT NULL,
              file       TEXT NOT NULL,
              caption    TEXT,
              w          INTEGER NOT NULL,
              h          INTEGER NOT NULL,
              created_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS photos_pub ON photos(pub_id, created_at);
            -- gigs and other things on at a pub, one row per night
            CREATE TABLE IF NOT EXISTS events (
              id         INTEGER PRIMARY KEY AUTOINCREMENT,
              pub_id     TEXT NOT NULL,
              user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              kind       TEXT NOT NULL,
              title      TEXT NOT NULL,
              day        TEXT NOT NULL,
              time       TEXT,
              details    TEXT,
              photo_id   INTEGER REFERENCES photos(id) ON DELETE SET NULL,
              created_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS events_day ON events(day);
            CREATE INDEX IF NOT EXISTS events_pub ON events(pub_id, day);
        "),
        5 => fn() => $pdo->exec("
            -- set only when someone clicks an emailed link, so it proves they own the address (needed for admin)
            ALTER TABLE users ADD COLUMN email_proven_at INTEGER;
            -- a pub's main photo, like a profile picture: chosen by an admin or the pub's owner
            CREATE TABLE IF NOT EXISTS pub_covers (
              pub_id   TEXT PRIMARY KEY,
              photo_id INTEGER NOT NULL REFERENCES photos(id) ON DELETE CASCADE,
              user_id  INTEGER REFERENCES users(id) ON DELETE SET NULL,
              at       INTEGER NOT NULL
            );
        "),
        6 => fn() => $pdo->exec("
            -- sign-ins from the Craic Track phone app: a long-lived key instead of a browser cookie
            CREATE TABLE IF NOT EXISTS app_tokens (
              token_hash   TEXT PRIMARY KEY,
              user_id      INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              ver          INTEGER NOT NULL,
              created_at   INTEGER NOT NULL,
              last_used_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS app_tokens_user ON app_tokens(user_id);
        "),
        7 => fn() => $pdo->exec("
            -- consent recorded at sign-up (privacy policy required; marketing emails optional, unticked)
            ALTER TABLE users ADD COLUMN privacy_agreed_at INTEGER;
            ALTER TABLE users ADD COLUMN marketing_opt_in INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE users ADD COLUMN marketing_changed_at INTEGER;
            -- who did what: sign-ups, sign-ins, account changes, admin actions (kept for a year)
            CREATE TABLE IF NOT EXISTS audit_log (
              id       INTEGER PRIMARY KEY,
              at       INTEGER NOT NULL,
              user_id  INTEGER,
              who      TEXT,
              action   TEXT NOT NULL,
              target   TEXT,
              detail   TEXT,
              ip       TEXT
            );
            CREATE INDEX IF NOT EXISTS audit_at ON audit_log(at);
            CREATE INDEX IF NOT EXISTS audit_action ON audit_log(action);
            -- text on the site's pages changed by the admin with 'Edit this page'
            CREATE TABLE IF NOT EXISTS page_content (
              page       TEXT NOT NULL,
              key        TEXT NOT NULL,
              text       TEXT NOT NULL,
              href       TEXT,
              updated_at INTEGER NOT NULL,
              user_id    INTEGER,
              PRIMARY KEY (page, key)
            );
        "),
        8 => fn() => $pdo->exec("
            -- how many people looked at each pub's page, per day (counted once per person per day; no names or addresses kept)
            CREATE TABLE IF NOT EXISTS pub_views (
              pub_id TEXT NOT NULL,
              day    TEXT NOT NULL,
              n      INTEGER NOT NULL DEFAULT 0,
              PRIMARY KEY (pub_id, day)
            );
            -- marketing emails written on /admin/, and one row per person each is going to
            CREATE TABLE IF NOT EXISTS campaigns (
              id          INTEGER PRIMARY KEY AUTOINCREMENT,
              subject     TEXT NOT NULL,
              body        TEXT NOT NULL,
              button_text TEXT,
              button_url  TEXT,
              user_id     INTEGER,
              status      TEXT NOT NULL DEFAULT 'sending',
              created_at  INTEGER NOT NULL,
              finished_at INTEGER
            );
            CREATE TABLE IF NOT EXISTS campaign_sends (
              campaign_id INTEGER NOT NULL REFERENCES campaigns(id) ON DELETE CASCADE,
              user_id     INTEGER NOT NULL,
              status      TEXT NOT NULL DEFAULT 'queued',
              at          INTEGER,
              PRIMARY KEY (campaign_id, user_id)
            );
            CREATE INDEX IF NOT EXISTS campaign_sends_status ON campaign_sends(status, campaign_id);
        "),
        9 => fn() => $pdo->exec("
            -- gigs people said they're going to (a touring date 'tour:tm-…' or a pub's own listing 'pub:123'); the
            -- details are copied so the passport keeps them after the gig drops off the lists
            CREATE TABLE IF NOT EXISTS gig_going (
              user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              gig_key TEXT NOT NULL,
              title   TEXT NOT NULL,
              act     TEXT,
              style   TEXT,
              kind    TEXT,
              venue   TEXT,
              city    TEXT,
              country TEXT,
              pub_id  TEXT,
              day     TEXT NOT NULL,
              at      INTEGER NOT NULL,
              PRIMARY KEY (user_id, gig_key)
            );
            CREATE INDEX IF NOT EXISTS gig_going_key ON gig_going(gig_key);
            -- friends: one row per request; both people see each other once it's accepted
            CREATE TABLE IF NOT EXISTS friends (
              from_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              to_id      INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              status     TEXT NOT NULL DEFAULT 'pending',
              created_at INTEGER NOT NULL,
              decided_at INTEGER,
              PRIMARY KEY (from_id, to_id)
            );
            CREATE INDEX IF NOT EXISTS friends_to ON friends(to_id, status);
            -- the code in someone's 'add me as a friend' link (made when first needed)
            ALTER TABLE users ADD COLUMN friend_code TEXT;
            CREATE UNIQUE INDEX IF NOT EXISTS users_friend_code ON users(friend_code);
        "),
        10 => fn() => $pdo->exec("
            -- 'Is this right?': people saying a pub has closed or isn't Irish (3 reports hide it until an admin checks)
            CREATE TABLE IF NOT EXISTS pub_flags (
              pub_id  TEXT NOT NULL,
              user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              reason  TEXT NOT NULL,
              note    TEXT,
              at      INTEGER NOT NULL,
              PRIMARY KEY (pub_id, user_id)
            );
            -- hidden (waiting for an admin), removed (an admin agreed) or kept (an admin checked it's fine)
            CREATE TABLE IF NOT EXISTS pub_status (
              pub_id  TEXT PRIMARY KEY,
              status  TEXT NOT NULL,
              reason  TEXT,
              by_id   INTEGER REFERENCES users(id) ON DELETE SET NULL,
              at      INTEGER NOT NULL
            );
            -- the same thing every week: a Tuesday trad session, a Thursday quiz
            CREATE TABLE IF NOT EXISTS regulars (
              id         INTEGER PRIMARY KEY AUTOINCREMENT,
              pub_id     TEXT NOT NULL,
              user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              kind       TEXT NOT NULL,
              title      TEXT NOT NULL,
              dow        INTEGER NOT NULL,
              time       TEXT,
              details    TEXT,
              created_at INTEGER NOT NULL,
              checked_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS regulars_pub ON regulars(pub_id);
            CREATE INDEX IF NOT EXISTS regulars_kind ON regulars(kind, dow);
            -- people saying a regular night isn't on any more (3 takes it off)
            CREATE TABLE IF NOT EXISTS regular_gone (
              regular_id INTEGER NOT NULL REFERENCES regulars(id) ON DELETE CASCADE,
              user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              at         INTEGER NOT NULL,
              PRIMARY KEY (regular_id, user_id)
            );
            -- the sport a pub shows on TV
            CREATE TABLE IF NOT EXISTS pub_sports (
              pub_id  TEXT NOT NULL,
              sport   TEXT NOT NULL,
              user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
              at      INTEGER NOT NULL,
              PRIMARY KEY (pub_id, sport)
            );
            CREATE INDEX IF NOT EXISTS pub_sports_sport ON pub_sports(sport);
            -- planned pub crawls, shared by link
            CREATE TABLE IF NOT EXISTS crawls (
              id         INTEGER PRIMARY KEY AUTOINCREMENT,
              code       TEXT NOT NULL UNIQUE,
              user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              name       TEXT NOT NULL,
              day        TEXT,
              pubs       TEXT NOT NULL,
              created_at INTEGER NOT NULL,
              updated_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS crawls_user ON crawls(user_id);
        "),
        11 => fn() => $pdo->exec("
            -- people someone has blocked: they can't send them friend requests, and never find out
            CREATE TABLE IF NOT EXISTS blocks (
              blocker_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              blocked_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              at         INTEGER NOT NULL,
              PRIMARY KEY (blocker_id, blocked_id)
            );
            -- news and blog posts, written on the admin page
            CREATE TABLE IF NOT EXISTS news_posts (
              id           INTEGER PRIMARY KEY AUTOINCREMENT,
              slug         TEXT NOT NULL UNIQUE,
              title        TEXT NOT NULL,
              summary      TEXT,
              body         TEXT NOT NULL,
              image        TEXT,
              author_id    INTEGER REFERENCES users(id) ON DELETE SET NULL,
              published_at INTEGER,
              created_at   INTEGER NOT NULL,
              updated_at   INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS news_published ON news_posts(published_at);
        "),
        12 => fn() => $pdo->exec("
            -- websites for pubs at craic.online/{slug}, made on the admin page, paid monthly through Stripe
            CREATE TABLE IF NOT EXISTS pub_sites (
              id                  INTEGER PRIMARY KEY AUTOINCREMENT,
              pub_id              TEXT NOT NULL UNIQUE,
              slug                TEXT NOT NULL UNIQUE,
              status              TEXT NOT NULL DEFAULT 'draft',
              free                INTEGER NOT NULL DEFAULT 0,
              headline            TEXT,
              about               TEXT,
              hours               TEXT,
              phone               TEXT,
              email               TEXT,
              booking_url         TEXT,
              menu_url            TEXT,
              facebook            TEXT,
              instagram           TEXT,
              theme               TEXT NOT NULL DEFAULT 'green',
              hero                TEXT,
              stripe_customer     TEXT,
              stripe_subscription TEXT,
              sub_status          TEXT,
              paid_until          INTEGER,
              billing_email       TEXT,
              created_by          INTEGER REFERENCES users(id) ON DELETE SET NULL,
              created_at          INTEGER NOT NULL,
              updated_at          INTEGER NOT NULL
            );
            -- Stripe events already handled, so a repeat delivery doesn't send the same email twice
            CREATE TABLE IF NOT EXISTS stripe_events (
              id TEXT PRIMARY KEY,
              at INTEGER NOT NULL
            );
        "),
        13 => fn() => $pdo->exec("
            -- pubs' contact details from OpenStreetMap / Overture (imported on the admin page) or typed in by the admin;
            -- kept here rather than in the public pubs.json. An empty string means the admin checked and there isn't one.
            CREATE TABLE IF NOT EXISTS pub_contacts (
              pub_id     TEXT PRIMARY KEY,
              email      TEXT,
              website    TEXT,
              phone      TEXT,
              facebook   TEXT,
              instagram  TEXT,
              source     TEXT NOT NULL,
              updated_at INTEGER NOT NULL
            );
            -- how selling a pub a website is going: contacted, interested, not interested...
            CREATE TABLE IF NOT EXISTS pub_outreach (
              pub_id     TEXT PRIMARY KEY,
              status     TEXT,
              note       TEXT,
              updated_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
              updated_at INTEGER NOT NULL
            );
        "),
        14 => fn() => $pdo->exec("
            -- small site-wide settings saved from the admin page (like the website offer email)
            CREATE TABLE IF NOT EXISTS settings (
              key        TEXT PRIMARY KEY,
              value      TEXT NOT NULL,
              updated_at INTEGER NOT NULL
            );
            -- the website offer emailed to pubs: queued from the Pubs tab, sent a few a minute by cron
            CREATE TABLE IF NOT EXISTS offer_sends (
              id        INTEGER PRIMARY KEY AUTOINCREMENT,
              pub_id    TEXT NOT NULL,
              email     TEXT NOT NULL,
              status    TEXT NOT NULL DEFAULT 'queued',
              queued_at INTEGER NOT NULL,
              sent_at   INTEGER
            );
            CREATE INDEX IF NOT EXISTS offer_sends_pub ON offer_sends(pub_id);
            CREATE INDEX IF NOT EXISTS offer_sends_status ON offer_sends(status);
        "),
        // page views for Admin -> Analytics: no IP address and no cookie; vh is a code that changes every day
        15 => fn() => $pdo->exec("
            CREATE TABLE IF NOT EXISTS page_views (
              id     INTEGER PRIMARY KEY AUTOINCREMENT,
              at     INTEGER NOT NULL,
              day    TEXT NOT NULL,
              path   TEXT NOT NULL,
              ref    TEXT NOT NULL DEFAULT '',
              src    TEXT NOT NULL DEFAULT '',
              device TEXT NOT NULL DEFAULT '',
              tz     TEXT NOT NULL DEFAULT '',
              vh     TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS page_views_day ON page_views(day);
            CREATE INDEX IF NOT EXISTS page_views_at ON page_views(at);
        "),
        // the website builder: staff roles, the picture library, pages made of blocks, and sections on the built-in pages
        16 => fn() => $pdo->exec("
            ALTER TABLE users ADD COLUMN role TEXT;
            CREATE TABLE IF NOT EXISTS media (
              id          INTEGER PRIMARY KEY AUTOINCREMENT,
              file        TEXT NOT NULL UNIQUE,
              w           INTEGER NOT NULL,
              h           INTEGER NOT NULL,
              bytes       INTEGER NOT NULL,
              alt         TEXT NOT NULL DEFAULT '',
              title       TEXT NOT NULL DEFAULT '',
              uploaded_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
              created_at  INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS pages (
              id          INTEGER PRIMARY KEY AUTOINCREMENT,
              slug        TEXT NOT NULL UNIQUE,
              title       TEXT NOT NULL,
              description TEXT NOT NULL DEFAULT '',
              image       TEXT NOT NULL DEFAULT '',
              status      TEXT NOT NULL DEFAULT 'draft',
              blocks      TEXT NOT NULL DEFAULT '[]',
              in_menu     INTEGER NOT NULL DEFAULT 0,
              in_footer   INTEGER NOT NULL DEFAULT 0,
              created_by  INTEGER REFERENCES users(id) ON DELETE SET NULL,
              updated_by  INTEGER REFERENCES users(id) ON DELETE SET NULL,
              created_at  INTEGER NOT NULL,
              updated_at  INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS page_areas (
              area       TEXT PRIMARY KEY,
              blocks     TEXT NOT NULL DEFAULT '[]',
              updated_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
              updated_at INTEGER NOT NULL
            );
        "),
        // what admins change on the pub list, and the pubs they add; the list itself stays in public/track/pubs.json
        17 => function () use ($pdo) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS pub_changes (
                  pub_id     TEXT PRIMARY KEY,
                  added      INTEGER NOT NULL DEFAULT 0,
                  data       TEXT NOT NULL,
                  removed_at INTEGER,
                  updated_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
                  updated_at INTEGER NOT NULL
                );
            ");
            // Listed under the city, but really in Chorlton, Didsbury and Heaton Moor
            $st = $pdo->prepare('INSERT OR IGNORE INTO pub_changes (pub_id, data, updated_at) VALUES (?, ?, ?)');
            foreach (['n1572973781' => 'Chorlton', 'n13342727735' => 'Didsbury', 'w231833076' => 'Heaton Moor'] as $id => $town) $st->execute([$id, json_encode(['town' => $town]), time()]);
        },
        // the postcard shop (app/postcards.php): money in pence, 'key' lets a buyer who backs out of paying free their sets
        18 => fn() => $pdo->exec("
            CREATE TABLE IF NOT EXISTS postcard_orders (
              id             INTEGER PRIMARY KEY AUTOINCREMENT,
              key            TEXT NOT NULL,
              qty            INTEGER NOT NULL,
              price          INTEGER NOT NULL,
              postage        INTEGER NOT NULL,
              total          INTEGER,
              status         TEXT NOT NULL,
              live           INTEGER NOT NULL DEFAULT 0,
              email          TEXT,
              name           TEXT,
              address        TEXT,
              stripe_session TEXT,
              stripe_payment TEXT,
              created_at     INTEGER NOT NULL,
              paid_at        INTEGER,
              posted_at      INTEGER
            );
            CREATE INDEX IF NOT EXISTS postcard_orders_status ON postcard_orders(status, created_at);
            -- people who asked to be told when there are postcards to buy
            CREATE TABLE IF NOT EXISTS postcard_interest (
              email TEXT PRIMARY KEY,
              at    INTEGER NOT NULL
            );
        "),
        19 => fn() => $pdo->exec("
            -- bands people follow: an email when a new gig is found in their place ('all', 'GB', 'IE', 'city-leeds', 'co-kerry')
            CREATE TABLE IF NOT EXISTS act_follows (
              user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              act        TEXT NOT NULL,
              place      TEXT NOT NULL,
              created_at INTEGER NOT NULL,
              told_at    INTEGER NOT NULL,
              PRIMARY KEY (user_id, act)
            );
            -- weekly trad sessions found on pubs' websites: new, yes (added to regulars) or no
            CREATE TABLE IF NOT EXISTS session_finds (
              id       INTEGER PRIMARY KEY AUTOINCREMENT,
              pub_id   TEXT NOT NULL,
              dow      INTEGER NOT NULL,
              time     TEXT,
              line     TEXT NOT NULL,
              url      TEXT NOT NULL,
              status   TEXT NOT NULL,
              found_at INTEGER NOT NULL,
              UNIQUE (pub_id, dow)
            );
            CREATE TABLE IF NOT EXISTS session_checks (
              pub_id TEXT PRIMARY KEY,
              at     INTEGER NOT NULL
            );
        "),
        20 => fn() => $pdo->exec("
            -- where someone wants emails about the bands they favourite (also the start for the next one); act_follows.place 'none' is no emails
            CREATE TABLE IF NOT EXISTS follow_area (
              user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
              place   TEXT NOT NULL
            );
            -- does the pub serve food? by_pub 1 when the pub itself said so
            CREATE TABLE IF NOT EXISTS pub_food (
              pub_id  TEXT PRIMARY KEY,
              serves  INTEGER NOT NULL,
              note    TEXT,
              by_pub  INTEGER NOT NULL DEFAULT 0,
              user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
              at      INTEGER NOT NULL
            );
        "),
        21 => function () use ($pdo) {
            // a pub's watercolour postcard, shown big on its page and when you tap it on the map
            $pdo->exec("CREATE TABLE IF NOT EXISTS pub_postcards (
              pub_id   TEXT PRIMARY KEY,
              photo_id INTEGER NOT NULL REFERENCES photos(id) ON DELETE CASCADE,
              user_id  INTEGER REFERENCES users(id) ON DELETE SET NULL,
              at       INTEGER NOT NULL
            )");
            // The postcards already added as ordinary photos before this (each one looked at).
            $is = ['4a5e4a4217bac5e7', '291c61574f15792b', 'ecb0ef4105294249', '101d5a7cc7508450', '4610d355134ef5ad', '77174c3da2958646',
                '9cb7d50db2ef1246', '31bfb3eb8f541a29', 'da43e59561d859bd', '89ff60335ed388ac', 'd7f246f7d1d31cae', 'd33ecba68bbeb0da',
                'f9d8f225d018032d', '7e2b44056ef06734', 'c36f583980877d5d', '706a5761b51e484b', '5dbf2c771e888a5f', '31bd4b8eb8a1b7a3', '04220bd8d5ac30ad'];
            $add = $pdo->prepare('INSERT OR REPLACE INTO pub_postcards (pub_id, photo_id, user_id, at) SELECT pub_id, id, user_id, created_at FROM photos WHERE file = ?');
            foreach ($is as $f) $add->execute(["p5-$f.webp"]);
        },
        // one more postcard (Fibber Magee's, Sale), added while 21 was being written
        22 => fn() => $pdo->exec("INSERT OR IGNORE INTO pub_postcards (pub_id, photo_id, user_id, at) SELECT pub_id, id, user_id, created_at FROM photos WHERE file = 'p5-5d17311fecce1cbf.webp'"),
        // a few words about each pub: what the admin or the pub wrote, and what its own website says
        23 => fn() => $pdo->exec("
            CREATE TABLE IF NOT EXISTS pub_about (
              pub_id  TEXT PRIMARY KEY,
              text    TEXT,
              source  TEXT,
              url     TEXT,
              by_pub  INTEGER NOT NULL DEFAULT 0,
              user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
              at      INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS pub_site_words (
              pub_id TEXT PRIMARY KEY,
              text   TEXT,
              url    TEXT,
              at     INTEGER NOT NULL
            );
        "),
        // sport and food found on pubs' own websites (off 1: the pub or admin took it off), and other live music beside the trad sessions
        25 => fn() => $pdo->exec("
            CREATE TABLE IF NOT EXISTS pub_site_facts (
              pub_id TEXT NOT NULL,
              what   TEXT NOT NULL,
              value  TEXT NOT NULL,
              line   TEXT NOT NULL,
              url    TEXT NOT NULL,
              off    INTEGER NOT NULL DEFAULT 0,
              at     INTEGER NOT NULL,
              PRIMARY KEY (pub_id, what, value)
            );
            CREATE TABLE session_finds_2 (
              id       INTEGER PRIMARY KEY AUTOINCREMENT,
              pub_id   TEXT NOT NULL,
              kind     TEXT NOT NULL DEFAULT 'trad',
              dow      INTEGER NOT NULL,
              time     TEXT,
              line     TEXT NOT NULL,
              url      TEXT NOT NULL,
              status   TEXT NOT NULL,
              found_at INTEGER NOT NULL,
              UNIQUE (pub_id, dow, kind)
            );
            INSERT INTO session_finds_2 (id, pub_id, dow, time, line, url, status, found_at) SELECT id, pub_id, dow, time, line, url, status, found_at FROM session_finds;
            DROP TABLE session_finds;
            ALTER TABLE session_finds_2 RENAME TO session_finds;
            -- there's more to look for now, so every website is read again
            DELETE FROM session_checks;
        "),
    ];
    foreach ($steps as $to => $step) {
        if ($v >= $to) continue;
        $pdo->beginTransaction();
        $step();
        $pdo->exec('PRAGMA user_version = ' . $to);
        $pdo->commit();
        $v = $to;
    }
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
    // Our own session folder: Ubuntu's cleanup job empties the default one after 24 minutes idle.
    $dir = dirname(cfg('db_path')) . '/sessions';
    if (!is_dir($dir)) mkdir($dir, 0770, true);
    session_save_path($dir);
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '200');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.sid_length', '48');
    ini_set('session.sid_bits_per_character', '6');
    session_start();
}

/** The key the phone app sends in the X-Craic-Auth header, if any. */
function app_token_header(): string
{
    return trim((string)($_SERVER['HTTP_X_CRAIC_AUTH'] ?? ''));
}
/** Makes a sign-in key for the phone app. Only its hash is stored. */
function issue_app_token(array $u): string
{
    $t = 'ct_' . bin2hex(random_bytes(32));
    q('INSERT INTO app_tokens (token_hash, user_id, ver, created_at, last_used_at) VALUES (?, ?, ?, ?, ?)',
        [hash('sha256', $t), $u['id'], (int)$u['session_ver'], time(), time()]);
    return $t;
}
function current_user(): ?array
{
    static $tokenUser = false;
    $t = app_token_header();
    if ($t !== '') {
        if ($tokenUser !== false) return $tokenUser;
        $row = q('SELECT * FROM app_tokens WHERE token_hash = ?', [hash('sha256', $t)])->fetch();
        $u = $row ? q('SELECT * FROM users WHERE id = ?', [$row['user_id']])->fetch() : null;
        // a password change or "sign out everywhere" bumps session_ver, which also ends app sign-ins
        if (!$u || (int)$u['session_ver'] !== (int)$row['ver']) return $tokenUser = null;
        if ($row['last_used_at'] < time() - 3600) q('UPDATE app_tokens SET last_used_at = ? WHERE token_hash = ?', [time(), $row['token_hash']]);
        return $tokenUser = $u;
    }
    start_session();
    $id = $_SESSION['uid'] ?? null;
    if (!$id) return null;
    $u = q('SELECT * FROM users WHERE id = ?', [$id])->fetch();
    // a password change or "sign out everywhere" bumps session_ver, which ends every other session
    if (!$u || (int)$u['session_ver'] !== (int)($_SESSION['ver'] ?? -1)) {
        $_SESSION = [];
        return null;
    }
    return $u;
}

/** Start a fresh session for this user (new id, so an old cookie can't be reused). */
function sign_in(array $u): void
{
    start_session();
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['ver'] = (int)($u['session_ver'] ?? 0);
    q('UPDATE users SET last_login_at = ? WHERE id = ?', [time(), $u['id']]);
}

/* ---------- passwords ---------- */

function hash_password(string $pw): string
{
    return password_hash($pw, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
}

/** Why a new password isn't good enough, or null if it's fine. */
function password_problem(string $pw, string $email = '', string $name = ''): ?string
{
    if (strlen($pw) < 10) return 'Use at least 10 characters. A few random words work well, e.g. "pint tractor velvet moon".';
    if (strlen($pw) > 200) return 'That password is too long.';
    $low = strtolower($pw);
    $local = strtolower(strtok($email, '@') ?: '');
    if (($local !== '' && strlen($local) >= 4 && str_contains($low, $local)) || ($name !== '' && strlen($name) >= 4 && str_contains($low, strtolower($name)))) {
        return 'Don\'t use your name or email address in your password.';
    }
    if (count(array_unique(str_split($pw))) < 5) return 'That password is too easy to guess. Mix it up a bit more.';
    if (password_breached($pw)) return 'That password has appeared in a data breach elsewhere, so it isn\'t safe. Choose a different one.';
    return null;
}

/**
 * Checks the Have I Been Pwned list without sending the password: only the first 5 characters
 * of its SHA-1 hash leave the server. If the service can't be reached, the check is skipped.
 */
function password_breached(string $pw): bool
{
    $sha = strtoupper(sha1($pw));
    $ctx = stream_context_create(['http' => ['timeout' => 3, 'header' => "User-Agent: craic-online\r\nAdd-Padding: true\r\n"]]);
    $body = @file_get_contents('https://api.pwnedpasswords.com/range/' . substr($sha, 0, 5), false, $ctx);
    if ($body === false) return false;
    foreach (explode("\n", $body) as $line) {
        [$suffix, $count] = array_pad(explode(':', trim($line)), 2, '0');
        if ($suffix === substr($sha, 5) && (int)$count > 0) return true;
    }
    return false;
}

/** A per-server secret (made on first use) for signing links such as claim approvals. */
function server_secret(): string
{
    $f = dirname(cfg('db_path')) . '/secret.key';
    if (!is_file($f)) {
        file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);
        chmod($f, 0600);
    }
    return trim(file_get_contents($f));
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

/**
 * Adds a line to the audit log. $u is who did it (null for someone not signed in, e.g. a failed sign-in).
 * Never pass passwords, keys or tokens in $detail.
 */
function audit(string $action, ?array $u = null, ?string $target = null, array $detail = []): void
{
    try {
        q('INSERT INTO audit_log (at, user_id, who, action, target, detail, ip) VALUES (?, ?, ?, ?, ?, ?, ?)', [
            time(), $u['id'] ?? null, $u['email'] ?? ($detail['email'] ?? null), $action, $target,
            $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, client_ip(),
        ]);
        // Keep a year.
        if (random_int(1, 200) === 1) q('DELETE FROM audit_log WHERE at < ?', [time() - 365 * 86400]);
    } catch (Throwable) {
        // The log must never stop the action itself.
    }
}
