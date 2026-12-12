<?php
declare(strict_types=1);

// The JSON API behind sign-in and Craic Track. Every request to /api/... comes through here.
require __DIR__ . '/../../app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $status = 400): never
{
    out(['error' => $msg], $status);
}
function body(): array
{
    $b = json_decode(file_get_contents('php://input') ?: '{}', true);
    return is_array($b) ? $b : [];
}
function need_user(bool $verified = false): array
{
    $u = current_user();
    if (!$u) fail('Sign in first.', 401);
    // Confirming the email address is only required once the site can actually send email.
    if ($verified && !$u['verified_at'] && mail_ready()) fail('Confirm your email address first: check your inbox for the link from noreply@craic.online.', 403);
    return $u;
}
const AREAS = [
    'manchester' => 'Greater Manchester',
    'antrim' => 'Co. Antrim',
    'ireland' => 'Elsewhere in Ireland',
    'uk' => 'Elsewhere in the UK',
    'world' => 'Elsewhere in the world',
];
const ROLES = ['owner' => 'Owner', 'manager' => 'Manager', 'staff' => 'Staff'];

function avatar_url(?string $file): ?string
{
    return $file ? '/api/avatars/' . $file : null;
}
function public_user(array $u): array
{
    $id = (int)$u['id'];
    $claims = q('SELECT id, pub_id pubId, pub_name pubName, role, status, created_at createdAt FROM claims WHERE user_id = ? ORDER BY id DESC', [$id])->fetchAll();
    return [
        'id' => $id,
        'name' => $u['name'],
        'email' => $u['email'],
        'verified' => (bool)$u['verified_at'] || !mail_ready(),
        'emailConfirmed' => (bool)$u['verified_at'],
        'type' => $u['account_type'] ?? 'drinker',
        'area' => $u['area'] ?? null,
        'town' => $u['town'] ?? null,
        'bio' => $u['bio'] ?? null,
        'avatar' => avatar_url($u['avatar'] ?? null),
        'joined' => (int)$u['created_at'],
        'passwordChanged' => isset($u['password_changed_at']) ? (int)$u['password_changed_at'] : null,
        'claims' => array_map(fn($c) => $c + ['id' => (int)$c['id']], $claims),
        'stats' => [
            'pubs' => (int)q('SELECT COUNT(DISTINCT pub_id) FROM visits WHERE user_id = ?', [$id])->fetchColumn(),
            'visits' => (int)q('SELECT COUNT(*) FROM visits WHERE user_id = ?', [$id])->fetchColumn(),
            'ratings' => (int)q('SELECT COUNT(*) FROM ratings WHERE user_id = ?', [$id])->fetchColumn(),
        ],
    ];
}
function clean_text($v, int $max, string $what): ?string
{
    $t = trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
    if (mb_strlen($t) > $max) fail("Keep the $what under $max characters.");
    return $t === '' ? null : $t;
}
function check_area($a): ?string
{
    if ($a === null || $a === '') return null;
    if (!isset(AREAS[$a])) fail('Pick your area from the list.');
    return $a;
}
function claim_sig(int $id, string $action): string
{
    return hash_hmac('sha256', "claim:$id:$action", server_secret());
}
/** Tell support@ about a new pub claim, with signed one-tap Approve / Reject links. */
function notify_claim(int $claimId): void
{
    if (!mail_ready()) return;
    $c = q('SELECT c.*, u.name, u.email FROM claims c JOIN users u ON u.id = c.user_id WHERE c.id = ?', [$claimId])->fetch();
    $pub = $c['pub_id'] ? (pubs_by_id()[$c['pub_id']]['name'] ?? $c['pub_id']) : $c['pub_name'] . ' (not on the map yet)';
    $base = rtrim(cfg('base_url'), '/');
    $ok = "$base/api/claims/decide?id=$claimId&action=approve&sig=" . claim_sig($claimId, 'approve');
    $no = "$base/api/claims/decide?id=$claimId&action=reject&sig=" . claim_sig($claimId, 'reject');
    $text = "{$c['name']} <{$c['email']}> says they're the " . strtolower(ROLES[$c['role']] ?? $c['role']) . " of $pub.\n"
        . "Phone: " . ($c['phone'] ?: '-') . "\nMessage: " . ($c['message'] ?: '-') . "\n\nCheck it (e.g. ring the pub), then:\nApprove: $ok\nReject: $no\n";
    send_mail(cfg('support_email'), "Pub claim: $pub", $text,
        email_html("Pub claim: $pub", "{$c['name']} ({$c['email']}) says they're the " . strtolower(ROLES[$c['role']] ?? $c['role']) . " of $pub. Phone: " . ($c['phone'] ?: '-') . ". Message: " . ($c['message'] ?: '-') . ". Check it, e.g. by ringing the pub, then approve or reject. Reject: $no", 'Approve claim', $ok),
        $c['email']);
}
function pubs_by_id(): array
{
    static $by = null;
    if ($by === null) {
        $by = [];
        foreach (json_decode(file_get_contents(__DIR__ . '/../track/pubs.json'), true) as $p) $by[$p['id']] = $p;
    }
    return $by;
}
function is_owner(int $uid, string $pid): bool
{
    return (bool)q("SELECT 1 FROM claims WHERE user_id = ? AND pub_id = ? AND status = 'approved'", [$uid, $pid])->fetch();
}
function pub_ids(): array
{
    static $ids = null;
    if ($ids === null) {
        $pubs = json_decode(file_get_contents(__DIR__ . '/../track/pubs.json'), true);
        $ids = [];
        foreach ($pubs as $p) $ids[$p['id']] = !empty($p['benchmark']);
    }
    return $ids;
}
function check_pub(string $id): void
{
    if (!array_key_exists($id, pub_ids())) fail('Unknown pub.', 404);
}
function score($v): int
{
    $n = (int)$v;
    if ($n < 1 || $n > 10) fail('Scores go from 1 to 10.');
    return $n;
}
function send_link(array $u, string $kind): bool
{
    if (!mail_ready()) return false;
    $t = token();
    $ttl = $kind === 'verify' ? 86400 * 3 : 3600;
    q('DELETE FROM tokens WHERE user_id = ? AND kind = ?', [$u['id'], $kind]);
    q('INSERT INTO tokens (token, user_id, kind, expires_at) VALUES (?, ?, ?, ?)', [hash('sha256', $t), $u['id'], $kind, now() + $ttl]);
    $base = rtrim(cfg('base_url'), '/');
    if ($kind === 'verify') {
        $url = "$base/account/?verify=$t";
        return send_mail($u['email'], 'Confirm your Craic Online account',
            "Hi {$u['name']},\n\nConfirm your email address to finish setting up your Craic Online account:\n$url\n\nThe link works for 3 days. If you didn't sign up, ignore this email.\n\nCraic Online · support@craic.online",
            email_html("Welcome, {$u['name']}!", 'Confirm your email address to finish setting up your Craic Online account. The link works for 3 days. If you didn\'t sign up, you can ignore this email.', 'Confirm my email', $url));
    }
    $url = "$base/account/?reset=$t";
    return send_mail($u['email'], 'Reset your Craic Online password',
        "Hi {$u['name']},\n\nSomeone (hopefully you) asked to reset your Craic Online password. Choose a new one here:\n$url\n\nThe link works for 1 hour. If it wasn't you, ignore this email and nothing changes.\n\nCraic Online · support@craic.online",
        email_html('Reset your password', 'Someone (hopefully you) asked to reset your Craic Online password. The link works for 1 hour. If it wasn\'t you, ignore this email and nothing changes.', 'Choose a new password', $url));
}
function use_token(string $t, string $kind): ?array
{
    $row = q('SELECT * FROM tokens WHERE token = ? AND kind = ?', [hash('sha256', $t), $kind])->fetch();
    if (!$row || $row['expires_at'] < now()) return null;
    q('DELETE FROM tokens WHERE token = ?', [$row['token']]);
    return q('SELECT * FROM users WHERE id = ?', [$row['user_id']])->fetch() ?: null;
}

$method = $_SERVER['REQUEST_METHOD'];
$path = trim(preg_replace('#^/api#', '', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)), '/');
$parts = $path === '' ? [] : explode('/', $path);

// Writes must come from our own pages: they send JSON with this header, which other sites can't add without CORS.
if ($method !== 'GET' && ($_SERVER['HTTP_X_CRAIC'] ?? '') !== '1') fail('Bad request.', 400);

try {
    switch ($parts[0] ?? '') {

        /* ----- accounts ----- */

        case 'me':
            $u = current_user();
            out(['user' => $u ? public_user($u) : null, 'emailReady' => mail_ready()]);

        case 'mail-setup':
            // One-time: connect outgoing email from the browser. Only works while email isn't set up yet,
            // only for a mailbox at craic.online on Namecheap Private Email, and only if that mailbox's real
            // password logs in, so knowing the password is the proof that you own it.
            if ($method !== 'POST') fail('Use POST.', 405);
            if (mail_ready()) fail('Email is already connected. To change it, use deploy/set-mail.sh on the server.', 409);
            if (rate_limited('mailsetup:' . client_ip(), 6, 3600)) fail('Too many tries. Wait an hour and try again.', 429);
            $b = body();
            $box = strtolower(trim((string)($b['email'] ?? '')));
            $pass = (string)($b['password'] ?? '');
            if (!preg_match('/^[a-z0-9._-]+@craic\.online$/', $box)) fail('Use a mailbox at craic.online, like noreply@craic.online.');
            if ($pass === '' || strlen($pass) > 200) fail('Type the mailbox password.');
            $mail = array_merge(cfg('mail'), [
                'from_email' => $box, 'smtp_user' => $box, 'smtp_pass' => $pass,
                'smtp_host' => 'mail.privateemail.com', 'smtp_port' => 465, 'smtp_secure' => 'ssl', 'log_only' => false,
            ]);
            $GLOBALS['CFG']['mail'] = $mail;
            $to = cfg('support_email');
            $sent = send_mail($to, 'Craic Online can send email',
                "This is a test from craic.online. Sign-up confirmations, password resets and pub claims will now be sent from $box.",
                email_html('Email is working', "This is a test from craic.online. Sign-up confirmations, password resets and pub claims will now be sent from $box.", 'Open craic.online', cfg('base_url')));
            if (!$sent) {
                $log = @file(dirname(cfg('db_path')) . '/mail.log', FILE_IGNORE_NEW_LINES) ?: [];
                $why = (string)end($log);
                if (preg_match('/AUTH|535|authentication/i', $why)) fail('That password didn\'t work for ' . $box . '. Check it in Namecheap (Private Email, the mailbox, change password) and try again.');
                if (preg_match('/connect/i', $why)) fail('The server couldn\'t reach the mail server. Try again in a few minutes.', 502);
                fail('The mail server refused the test email. Try again, or tell Claude what this says: ' . preg_replace('/^\[[^\]]*\]\s*/', '', $why), 502);
            }
            $file = dirname(cfg('db_path')) . '/mail.json';
            $keep = ['from_email' => $box, 'smtp_user' => $box, 'smtp_pass' => $pass, 'smtp_host' => 'mail.privateemail.com',
                     'smtp_port' => 465, 'smtp_secure' => 'ssl', 'log_only' => false];
            $old = umask(0077);
            $ok = file_put_contents($file, json_encode($keep)) !== false;
            umask($old);
            if (!$ok) fail('The test email went, but the settings couldn\'t be saved on the server.', 500);
            @chmod($file, 0600);
            // People who signed up while email was off couldn't confirm their address, so count them as confirmed.
            q('UPDATE users SET verified_at = ? WHERE verified_at IS NULL', [time()]);
            out(['ok' => true, 'sentTo' => $to, 'from' => $box]);

        case 'mail-test':
            // Sends one more test email to support@ once email is connected. Strictly limited, as anyone can press it.
            if ($method !== 'POST') fail('Use POST.', 405);
            if (!mail_ready()) fail('Email isn\'t connected yet.', 409);
            if (rate_limited('mailtest', 5, 86400) || rate_limited('mailtest:' . client_ip(), 2, 3600)) fail('Enough test emails for now. Try again later.', 429);
            $to = cfg('support_email');
            $ok = send_mail($to, 'Craic Online test email',
                'This is a test from craic.online. If you can read it, the site\'s emails are getting through.',
                email_html('Email is working', 'This is a test from craic.online. If you can read it, the site\'s emails are getting through.', 'Open craic.online', cfg('base_url')));
            if (!$ok) fail('The mail server refused the test email.', 502);
            out(['ok' => true, 'sentTo' => $to]);

        case 'signup':
            if ($method !== 'POST') fail('Use POST.', 405);
            if (rate_limited('signup:' . client_ip(), 5, 3600)) fail('Too many sign-ups from here. Try again later.', 429);
            $b = body();
            $name = clean_text($b['name'] ?? '', 40, 'name') ?? '';
            $email = strtolower(trim((string)($b['email'] ?? '')));
            $pw = (string)($b['password'] ?? '');
            $type = ($b['type'] ?? 'drinker') === 'owner' ? 'owner' : 'drinker';
            if (mb_strlen($name) < 2) fail('Enter your name (at least 2 characters).');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) fail('Enter a valid email address.');
            if (empty($b['over18'])) fail('Craic Online is for over 18s only. Tick the box to confirm your age.');
            $area = check_area($b['area'] ?? null);
            $town = clean_text($b['town'] ?? '', 60, 'town');
            if ($p = password_problem($pw, $email, $name)) fail($p);
            $claim = null;
            if ($type === 'owner') {
                $pubId = (string)($b['pubId'] ?? '');
                $pubName = clean_text($b['pubName'] ?? '', 80, 'pub name');
                if ($pubId !== '' && !isset(pubs_by_id()[$pubId])) fail('Pick your pub from the list.');
                if ($pubId === '' && !$pubName) fail('Tell us which pub is yours.');
                $role = (string)($b['role'] ?? 'owner');
                if (!isset(ROLES[$role])) fail('Pick your role at the pub.');
                $claim = [$pubId ?: null, $pubId ? null : $pubName, $role, clean_text($b['phone'] ?? '', 30, 'phone number')];
            }
            if (q('SELECT 1 FROM users WHERE email = ?', [$email])->fetch()) fail('There\'s already an account with that email. Sign in, or reset your password.', 409);
            q('INSERT INTO users (name, email, password_hash, created_at, account_type, area, town, password_changed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$name, $email, hash_password($pw), now(), $type, $area, $town, now()]);
            $u = q('SELECT * FROM users WHERE id = ?', [db()->lastInsertId()])->fetch();
            if ($claim) {
                q('INSERT INTO claims (user_id, pub_id, pub_name, role, phone, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$u['id'], ...$claim, now()]);
                notify_claim((int)db()->lastInsertId());
            }
            $sent = send_link($u, 'verify');
            sign_in($u);
            out(['user' => public_user($u), 'emailSent' => $sent, 'emailReady' => mail_ready()]);

        case 'login':
            if ($method !== 'POST') fail('Use POST.', 405);
            $b = body();
            $email = strtolower(trim((string)($b['email'] ?? '')));
            if (rate_limited('login:' . client_ip(), 10, 900) || rate_limited('login:' . $email, 10, 900)) {
                fail('Too many attempts. Wait 15 minutes and try again.', 429);
            }
            $u = q('SELECT * FROM users WHERE email = ?', [$email])->fetch();
            if (!$u) {
                password_verify('x', hash_password('timing-equaliser')); // takes as long as a real check, so nobody can tell which emails have accounts
                fail('Wrong email or password.', 401);
            }
            if (!password_verify((string)($b['password'] ?? ''), $u['password_hash'])) fail('Wrong email or password.', 401);
            if (password_needs_rehash($u['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password((string)$b['password']), $u['id']]);
            }
            sign_in($u);
            out(['user' => public_user($u)]);

        case 'logout':
            start_session();
            $_SESSION = [];
            session_destroy();
            out(['ok' => true]);

        case 'verify':
            if ($method !== 'POST') fail('Use POST.', 405);
            $u = use_token((string)(body()['token'] ?? ''), 'verify');
            if (!$u) fail('That link has expired or was already used. Sign in and send a new one.');
            q('UPDATE users SET verified_at = ? WHERE id = ? AND verified_at IS NULL', [now(), $u['id']]);
            sign_in(q('SELECT * FROM users WHERE id = ?', [$u['id']])->fetch());
            out(['user' => public_user(current_user())]);

        case 'resend':
            $u = need_user();
            if ($u['verified_at']) out(['ok' => true]);
            if (rate_limited('resend:' . $u['id'], 3, 3600)) fail('We\'ve sent a few already. Check your spam folder, or try again in an hour.', 429);
            out(['ok' => send_link($u, 'verify')]);

        case 'forgot':
            if ($method !== 'POST') fail('Use POST.', 405);
            $email = strtolower(trim((string)(body()['email'] ?? '')));
            if (rate_limited('forgot:' . client_ip(), 5, 3600)) fail('Too many requests. Try again later.', 429);
            if (!mail_ready()) fail('Password reset by email isn\'t switched on yet. Sorry! It\'s coming soon.', 503);
            $u = q('SELECT * FROM users WHERE email = ?', [$email])->fetch();
            if ($u && !rate_limited('forgot:' . $u['id'], 3, 3600)) send_link($u, 'reset');
            // Same answer either way, so nobody can use this to find out who has an account.
            out(['ok' => true]);

        case 'reset':
            if ($method !== 'POST') fail('Use POST.', 405);
            $b = body();
            $row = q('SELECT u.* FROM tokens t JOIN users u ON u.id = t.user_id WHERE t.token = ? AND t.kind = ? AND t.expires_at >= ?',
                [hash('sha256', (string)($b['token'] ?? '')), 'reset', now()])->fetch();
            if (!$row) fail('That link has expired or was already used. Ask for a new one.');
            if ($p = password_problem((string)($b['password'] ?? ''), $row['email'], $row['name'])) fail($p);
            $u = use_token((string)$b['token'], 'reset');
            // a new password signs out every other device
            q('UPDATE users SET password_hash = ?, verified_at = COALESCE(verified_at, ?), session_ver = session_ver + 1, password_changed_at = ? WHERE id = ?',
                [hash_password((string)$b['password']), now(), now(), $u['id']]);
            sign_in(q('SELECT * FROM users WHERE id = ?', [$u['id']])->fetch());
            out(['user' => public_user(current_user())]);

        case 'profile':
            $u = need_user();
            if ($method !== 'POST') fail('Use POST.', 405);
            $b = body();
            $name = clean_text($b['name'] ?? '', 40, 'name') ?? '';
            if (mb_strlen($name) < 2) fail('Enter your name (at least 2 characters).');
            q('UPDATE users SET name = ?, area = ?, town = ?, bio = ? WHERE id = ?',
                [$name, check_area($b['area'] ?? null), clean_text($b['town'] ?? '', 60, 'town'), clean_text($b['bio'] ?? '', 160, 'bio'), $u['id']]);
            out(['user' => public_user(current_user())]);

        case 'avatar':
            $u = need_user();
            $dir = dirname(cfg('db_path')) . '/avatars';
            $old = $u['avatar'] ? $dir . '/' . basename($u['avatar']) : null;
            if ($method === 'DELETE') {
                q('UPDATE users SET avatar = NULL WHERE id = ?', [$u['id']]);
                if ($old && is_file($old)) unlink($old);
                out(['user' => public_user(current_user())]);
            }
            if ($method !== 'POST') fail('Use POST.', 405);
            if (rate_limited('avatar:' . $u['id'], 20, 3600)) fail('Too many picture changes. Try again later.', 429);
            $raw = file_get_contents('php://input', false, null, 0, 3_000_001);
            if ($raw === false || strlen($raw) < 100) fail('Choose a picture.');
            if (strlen($raw) > 3_000_000) fail('That picture is too big. Try a smaller one.');
            $info = @getimagesizefromstring($raw);
            if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) fail('That isn\'t a picture we can use. Try a JPG or PNG.');
            if ($info[0] * $info[1] > 40_000_000) fail('That picture is too big. Try a smaller one.');
            $src = @imagecreatefromstring($raw);
            if (!$src) fail('That picture couldn\'t be read. Try another one.');
            // Re-draw it as a fresh 320x320 square: this strips location data and anything hidden in the file.
            $w = imagesx($src); $h = imagesy($src); $side = min($w, $h);
            $dst = imagecreatetruecolor(320, 320);
            imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 320, 320, $side, $side);
            if (!is_dir($dir)) mkdir($dir, 0770, true);
            $file = 'u' . $u['id'] . '-' . bin2hex(random_bytes(8)) . '.webp';
            if (!imagewebp($dst, "$dir/$file", 82)) fail('Couldn\'t save the picture. Try again.', 500);
            q('UPDATE users SET avatar = ? WHERE id = ?', [$file, $u['id']]);
            if ($old && is_file($old)) unlink($old);
            out(['user' => public_user(current_user())]);

        case 'avatars':
            // GET /api/avatars/{file}: profile pictures (stored outside the web root)
            $file = basename((string)($parts[1] ?? ''));
            $path = dirname(cfg('db_path')) . '/avatars/' . $file;
            if (!preg_match('/^u\d+-[0-9a-f]{16}\.webp$/', $file) || !is_file($path)) fail('Not found.', 404);
            header_remove('Cache-Control');
            header('Content-Type: image/webp');
            header('Cache-Control: public, max-age=31536000, immutable');
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;

        case 'password':
            $u = need_user();
            if ($method !== 'POST') fail('Use POST.', 405);
            $b = body();
            if (rate_limited('pwchange:' . $u['id'], 10, 3600)) fail('Too many attempts. Try again later.', 429);
            if (!password_verify((string)($b['current'] ?? ''), $u['password_hash'])) fail('Your current password isn\'t right.', 403);
            if ($p = password_problem((string)($b['password'] ?? ''), $u['email'], $u['name'])) fail($p);
            q('UPDATE users SET password_hash = ?, session_ver = session_ver + 1, password_changed_at = ? WHERE id = ?',
                [hash_password((string)$b['password']), now(), $u['id']]);
            sign_in(q('SELECT * FROM users WHERE id = ?', [$u['id']])->fetch());
            out(['user' => public_user(current_user())]);

        case 'email':
            $u = need_user();
            if ($method !== 'POST') fail('Use POST.', 405);
            $b = body();
            if (rate_limited('emailchange:' . $u['id'], 5, 3600)) fail('Too many attempts. Try again later.', 429);
            if (!password_verify((string)($b['password'] ?? ''), $u['password_hash'])) fail('Your password isn\'t right.', 403);
            $email = strtolower(trim((string)($b['email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) fail('Enter a valid email address.');
            if ($email === $u['email']) out(['user' => public_user($u)]);
            if (q('SELECT 1 FROM users WHERE email = ?', [$email])->fetch()) fail('Another account already uses that email.', 409);
            q('UPDATE users SET email = ?, verified_at = NULL WHERE id = ?', [$email, $u['id']]);
            $u = current_user();
            send_link($u, 'verify');
            out(['user' => public_user($u), 'emailReady' => mail_ready()]);

        case 'logout-others':
            $u = need_user();
            if ($method !== 'POST') fail('Use POST.', 405);
            q('UPDATE users SET session_ver = session_ver + 1 WHERE id = ?', [$u['id']]);
            sign_in(q('SELECT * FROM users WHERE id = ?', [$u['id']])->fetch());
            out(['ok' => true]);

        case 'claims':
            if (($parts[1] ?? '') === 'decide') {
                // One-tap link from the email to support@ (signed, so only that email can approve).
                $id = (int)($_GET['id'] ?? 0);
                $action = (string)($_GET['action'] ?? '');
                header('Content-Type: text/html; charset=utf-8');
                $page = fn($msg) => exit('<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Pub claim</title><body style="font-family:system-ui;max-width:520px;margin:60px auto;padding:0 20px"><h1>Pub claim</h1><p>' . htmlspecialchars($msg) . '</p><p><a href="/">craic.online</a></p>');
                if (!in_array($action, ['approve', 'reject'], true) || !hash_equals(claim_sig($id, $action), (string)($_GET['sig'] ?? ''))) $page('That link isn\'t valid.');
                $c = q('SELECT * FROM claims WHERE id = ?', [$id])->fetch();
                if (!$c) $page('That claim no longer exists (the account may have been deleted).');
                q('UPDATE claims SET status = ?, decided_at = ? WHERE id = ?', [$action === 'approve' ? 'approved' : 'rejected', now(), $id]);
                $pub = $c['pub_id'] ? (pubs_by_id()[$c['pub_id']]['name'] ?? $c['pub_id']) : $c['pub_name'];
                $page($action === 'approve' ? "Approved: they're now shown as the " . strtolower(ROLES[$c['role']]) . " of $pub." : "Rejected the claim for $pub.");
            }
            $u = need_user();
            if ($method !== 'POST') fail('Use POST.', 405);
            if (rate_limited('claim:' . $u['id'], 5, 86400)) fail('You\'ve sent a few claims today. Try again tomorrow, or email support@craic.online.', 429);
            $b = body();
            $pubId = (string)($b['pubId'] ?? '');
            $pubName = clean_text($b['pubName'] ?? '', 80, 'pub name');
            if ($pubId !== '' && !isset(pubs_by_id()[$pubId])) fail('Pick your pub from the list.');
            if ($pubId === '' && !$pubName) fail('Tell us which pub is yours.');
            $role = (string)($b['role'] ?? 'owner');
            if (!isset(ROLES[$role])) fail('Pick your role at the pub.');
            if ($pubId && q("SELECT 1 FROM claims WHERE user_id = ? AND pub_id = ? AND status IN ('pending','approved')", [$u['id'], $pubId])->fetch()) fail('You\'ve already claimed that pub.');
            q('INSERT INTO claims (user_id, pub_id, pub_name, role, phone, message, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$u['id'], $pubId ?: null, $pubId ? null : $pubName, $role, clean_text($b['phone'] ?? '', 30, 'phone number'), clean_text($b['message'] ?? '', 500, 'message'), now()]);
            notify_claim((int)db()->lastInsertId());
            q("UPDATE users SET account_type = 'owner' WHERE id = ?", [$u['id']]);
            out(['user' => public_user(current_user())]);

        case 'account':
            $u = need_user();
            if ($method === 'DELETE') {
                if ($u['avatar']) @unlink(dirname(cfg('db_path')) . '/avatars/' . basename($u['avatar']));
                q('DELETE FROM users WHERE id = ?', [$u['id']]);
                start_session();
                $_SESSION = [];
                session_destroy();
                out(['ok' => true]);
            }
            fail('Not found.', 404);

        case 'contact':
            if ($method !== 'POST') fail('Use POST.', 405);
            if (rate_limited('contact:' . client_ip(), 3, 3600)) fail('Too many messages. Try again later.', 429);
            $b = body();
            $from = trim((string)($b['email'] ?? ''));
            $msg = trim((string)($b['message'] ?? ''));
            $name = trim((string)($b['name'] ?? ''));
            if (!filter_var($from, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address so we can reply.');
            if ($msg === '' || mb_strlen($msg) > 4000) fail('Write a message (up to 4000 characters).');
            q('INSERT INTO messages (name, email, message, at) VALUES (?, ?, ?, ?)', [$name ?: null, $from, $msg, now()]);
            $id = db()->lastInsertId();
            if (!mail_ready()) out(['ok' => true]);
            $ok = send_mail(cfg('support_email'), 'Website message from ' . ($name ?: $from),
                "From: $name <$from>\n\n$msg",
                '<p><b>From:</b> ' . htmlspecialchars("$name <$from>") . '</p><p>' . nl2br(htmlspecialchars($msg)) . '</p>', $from);
            if ($ok) q('UPDATE messages SET emailed = 1 WHERE id = ?', [$id]);
            // It's saved either way, so the person doesn't need to try again.
            out(['ok' => true]);

        /* ----- Craic Track ----- */

        case 'pubs':
            $u = current_user();
            $uid = $u ? (int)$u['id'] : 0;
            $night = craic_night();

            // GET /api/pubs : summary for every rated / reported / visited pub
            if (count($parts) === 1) {
                $res = [];
                foreach (q('SELECT pub_id, COUNT(*) n, AVG(pint) pint, AVG(atmosphere) atm, AVG(food_staff) fs, AVG(craic) cr FROM ratings GROUP BY pub_id') as $r) {
                    $res[$r['pub_id']]['ratings'] = (int)$r['n'];
                    $res[$r['pub_id']]['pct'] = (int)round(($r['pint'] + $r['atm'] + $r['fs'] + $r['cr']) / 4 * 10);
                }
                foreach (q('SELECT pub_id, COUNT(*) n, AVG(level) lvl FROM craic_votes WHERE night = ? GROUP BY pub_id', [$night]) as $r) {
                    $res[$r['pub_id']]['craic'] = (int)round((float)$r['lvl']);
                    $res[$r['pub_id']]['craicVotes'] = (int)$r['n'];
                }
                if ($uid) {
                    foreach (q('SELECT pub_id, COUNT(*) n FROM visits WHERE user_id = ? GROUP BY pub_id', [$uid]) as $r) {
                        $res[$r['pub_id']]['myVisits'] = (int)$r['n'];
                    }
                    foreach (q('SELECT pub_id FROM ratings WHERE user_id = ?', [$uid]) as $r) $res[$r['pub_id']]['rated'] = true;
                }
                out(['pubs' => (object)$res, 'night' => $night]);
            }

            $pid = (string)$parts[1];
            check_pub($pid);
            $sub = $parts[2] ?? '';

            if ($sub === '' && $method === 'GET') {
                $agg = q('SELECT COUNT(*) n, AVG(pint) pint, AVG(atmosphere) atmosphere, AVG(food_staff) foodStaff, AVG(craic) craic, AVG(NULLIF(price,0)) price FROM ratings WHERE pub_id = ?', [$pid])->fetch();
                $cv = q('SELECT COUNT(*) n, AVG(level) lvl FROM craic_votes WHERE pub_id = ? AND night = ?', [$pid, $night])->fetch();
                $comments = q('SELECT u.id uid, u.name, u.avatar, u.area, u.town, r.comment, r.at, (r.pint + r.atmosphere + r.food_staff + r.craic) * 2.5 pct
                               FROM ratings r JOIN users u ON u.id = r.user_id
                               WHERE r.pub_id = ? AND r.comment IS NOT NULL AND r.comment <> \'\' ORDER BY r.at DESC LIMIT 20', [$pid])->fetchAll();
                $mine = $uid ? q('SELECT pint, atmosphere, food_staff foodStaff, craic, price, comment, at FROM ratings WHERE user_id = ? AND pub_id = ?', [$uid, $pid])->fetch() : null;
                $myVote = $uid ? q('SELECT level FROM craic_votes WHERE user_id = ? AND pub_id = ? AND night = ?', [$uid, $pid, $night])->fetchColumn() : false;
                $visits = $uid ? q('SELECT id, day, note FROM visits WHERE user_id = ? AND pub_id = ? ORDER BY day DESC, id DESC', [$uid, $pid])->fetchAll() : [];
                $n = (int)$agg['n'];
                out([
                    'ratings' => $n,
                    'avg' => $n ? [
                        'pint' => round((float)$agg['pint'], 1), 'atmosphere' => round((float)$agg['atmosphere'], 1),
                        'foodStaff' => round((float)$agg['foodStaff'], 1), 'craic' => round((float)$agg['craic'], 1),
                        'price' => $agg['price'] !== null ? round((float)$agg['price'], 2) : null,
                    ] : null,
                    'pct' => pub_ids()[$pid] ? 100 : ($n ? (int)round(((float)$agg['pint'] + $agg['atmosphere'] + $agg['foodStaff'] + $agg['craic']) / 4 * 10) : null),
                    'craic' => (int)$cv['n'] ? (int)round((float)$cv['lvl']) : null,
                    'craicVotes' => (int)$cv['n'],
                    'comments' => array_map(fn($c) => ['name' => $c['name'], 'avatar' => avatar_url($c['avatar']), 'where' => $c['town'] ?: (AREAS[$c['area']] ?? null),
                        'owner' => is_owner((int)$c['uid'], $pid), 'comment' => $c['comment'], 'at' => (int)$c['at'], 'pct' => (int)round((float)$c['pct'])], $comments),
                    'owners' => q("SELECT u.name, u.avatar, c.role FROM claims c JOIN users u ON u.id = c.user_id WHERE c.pub_id = ? AND c.status = 'approved'", [$pid])->fetchAll(),
                    'note' => q('SELECT text, updated_at updatedAt FROM pub_notes WHERE pub_id = ?', [$pid])->fetch() ?: null,
                    'iOwn' => $uid ? is_owner($uid, $pid) : false,
                    'myClaim' => $uid ? (q('SELECT status FROM claims WHERE user_id = ? AND pub_id = ? ORDER BY id DESC LIMIT 1', [$uid, $pid])->fetchColumn() ?: null) : null,
                    'mine' => $mine ?: null,
                    'myCraic' => $myVote === false ? null : (int)$myVote,
                    'visits' => $visits,
                ]);
            }

            if ($sub === 'rating' && $method === 'POST') {
                $u = need_user(true);
                $b = body();
                $price = isset($b['price']) && $b['price'] !== '' && $b['price'] !== null ? (float)$b['price'] : null;
                if ($price !== null && ($price <= 0 || $price > 50)) fail('Enter what a pint cost, e.g. 5.80.');
                $comment = trim((string)($b['comment'] ?? ''));
                if (mb_strlen($comment) > 500) fail('Keep the comment under 500 characters.');
                $args = [score($b['pint'] ?? 0), score($b['atmosphere'] ?? 0), score($b['foodStaff'] ?? 0), score($b['craic'] ?? 0), $price, $comment ?: null, now()];
                q('DELETE FROM ratings WHERE user_id = ? AND pub_id = ?', [$u['id'], $pid]);
                q('INSERT INTO ratings (pint, atmosphere, food_staff, craic, price, comment, at, user_id, pub_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [...$args, $u['id'], $pid]);
                out(['ok' => true]);
            }

            if ($sub === 'craic' && $method === 'POST') {
                $u = need_user(true);
                $level = (int)(body()['level'] ?? -1);
                if ($level < 0 || $level > 90) fail('Craic goes from 0 to 90.');
                q('DELETE FROM craic_votes WHERE user_id = ? AND pub_id = ? AND night = ?', [$u['id'], $pid, $night]);
                q('INSERT INTO craic_votes (user_id, pub_id, night, level, at) VALUES (?, ?, ?, ?, ?)', [$u['id'], $pid, $night, $level, now()]);
                out(['ok' => true]);
            }

            if ($sub === 'note' && $method === 'POST') {
                $u = need_user();
                if (!is_owner((int)$u['id'], $pid)) fail('Only the pub\'s approved owner or staff can post here.', 403);
                $text = trim((string)(body()['text'] ?? ''));
                if (mb_strlen($text) > 600) fail('Keep it under 600 characters.');
                if ($text === '') q('DELETE FROM pub_notes WHERE pub_id = ?', [$pid]);
                else {
                    q('DELETE FROM pub_notes WHERE pub_id = ?', [$pid]);
                    q('INSERT INTO pub_notes (pub_id, user_id, text, updated_at) VALUES (?, ?, ?, ?)', [$pid, $u['id'], $text, now()]);
                }
                out(['ok' => true]);
            }

            if ($sub === 'visits' && $method === 'POST') {
                $u = need_user();
                $b = body();
                $day = (string)($b['day'] ?? date('Y-m-d'));
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || strtotime($day) > time() + 86400) fail('Pick the date you went.');
                $note = trim((string)($b['note'] ?? ''));
                if (mb_strlen($note) > 1000) fail('Keep the note under 1000 characters.');
                q('INSERT INTO visits (user_id, pub_id, day, note, at) VALUES (?, ?, ?, ?, ?)', [$u['id'], $pid, $day, $note ?: null, now()]);
                out(['ok' => true]);
            }
            fail('Not found.', 404);

        case 'visits':
            // DELETE /api/visits/{id}
            $u = need_user();
            if ($method !== 'DELETE' || !isset($parts[1])) fail('Not found.', 404);
            q('DELETE FROM visits WHERE id = ? AND user_id = ?', [(int)$parts[1], $u['id']]);
            out(['ok' => true]);

        case 'my':
            // GET /api/my : my stats for the "My pubs" tab
            $u = need_user();
            $visits = q('SELECT v.id, v.pub_id pubId, v.day, v.note FROM visits v WHERE v.user_id = ? ORDER BY v.day DESC, v.id DESC', [$u['id']])->fetchAll();
            $ratings = q('SELECT pub_id pubId, (pint + atmosphere + food_staff + craic) * 2.5 pct, price, at FROM ratings WHERE user_id = ? ORDER BY pct DESC', [$u['id']])->fetchAll();
            out(['visits' => $visits, 'ratings' => array_map(fn($r) => ['pubId' => $r['pubId'], 'pct' => (int)round((float)$r['pct']), 'price' => $r['price']], $ratings)]);
    }
    fail('Not found.', 404);
} catch (PDOException $e) {
    error_log('craic api: ' . $e->getMessage());
    fail('Something went wrong on our side. Try again in a minute.', 500);
}
