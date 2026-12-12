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
function public_user(array $u): array
{
    return ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'verified' => (bool)$u['verified_at'] || !mail_ready()];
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

        case 'signup':
            if ($method !== 'POST') fail('Use POST.', 405);
            if (rate_limited('signup:' . client_ip(), 5, 3600)) fail('Too many sign-ups from here. Try again later.', 429);
            $b = body();
            $name = trim((string)($b['name'] ?? ''));
            $email = strtolower(trim((string)($b['email'] ?? '')));
            $pw = (string)($b['password'] ?? '');
            if ($name === '' || mb_strlen($name) > 40) fail('Enter a name of up to 40 characters.');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address.');
            if (strlen($pw) < 8) fail('Your password needs at least 8 characters.');
            if (q('SELECT 1 FROM users WHERE email = ?', [$email])->fetch()) fail('There\'s already an account with that email. Sign in, or reset your password.', 409);
            q('INSERT INTO users (name, email, password_hash, created_at) VALUES (?, ?, ?, ?)',
                [$name, $email, password_hash($pw, PASSWORD_DEFAULT), now()]);
            $u = q('SELECT * FROM users WHERE id = ?', [db()->lastInsertId()])->fetch();
            $sent = send_link($u, 'verify');
            start_session();
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$u['id'];
            out(['user' => public_user($u), 'emailSent' => $sent, 'emailReady' => mail_ready()]);

        case 'login':
            if ($method !== 'POST') fail('Use POST.', 405);
            $b = body();
            $email = strtolower(trim((string)($b['email'] ?? '')));
            if (rate_limited('login:' . client_ip(), 10, 900) || rate_limited('login:' . $email, 10, 900)) {
                fail('Too many attempts. Wait 15 minutes and try again.', 429);
            }
            $u = q('SELECT * FROM users WHERE email = ?', [$email])->fetch();
            if (!$u || !password_verify((string)($b['password'] ?? ''), $u['password_hash'])) fail('Wrong email or password.', 401);
            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash((string)$b['password'], PASSWORD_DEFAULT), $u['id']]);
            }
            start_session();
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$u['id'];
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
            start_session();
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$u['id'];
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
            if (strlen((string)($b['password'] ?? '')) < 8) fail('Your password needs at least 8 characters.');
            $u = use_token((string)($b['token'] ?? ''), 'reset');
            if (!$u) fail('That link has expired or was already used. Ask for a new one.');
            q('UPDATE users SET password_hash = ?, verified_at = COALESCE(verified_at, ?) WHERE id = ?',
                [password_hash((string)$b['password'], PASSWORD_DEFAULT), now(), $u['id']]);
            start_session();
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$u['id'];
            out(['user' => public_user(current_user())]);

        case 'account':
            $u = need_user();
            if ($method === 'DELETE') {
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
                $comments = q('SELECT u.name, r.comment, r.at, (r.pint + r.atmosphere + r.food_staff + r.craic) * 2.5 pct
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
                    'comments' => array_map(fn($c) => ['name' => $c['name'], 'comment' => $c['comment'], 'at' => (int)$c['at'], 'pct' => (int)round((float)$c['pct'])], $comments),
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
