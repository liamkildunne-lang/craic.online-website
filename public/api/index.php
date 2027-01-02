<?php
declare(strict_types=1);

// The JSON API behind sign-in and Craic Track. Every request to /api/... comes through here.
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/pubs.php';
require __DIR__ . '/../../app/tours.php';
require __DIR__ . '/../../app/tourpages.php';
require __DIR__ . '/../../app/giglinks.php';
require __DIR__ . '/../../app/places.php';
require __DIR__ . '/../../app/campaigns.php';
require __DIR__ . '/../../app/social.php';
require __DIR__ . '/../../app/extras.php';
require __DIR__ . '/../../app/about.php';
require __DIR__ . '/../../app/music.php';
require __DIR__ . '/../../app/act_requests.php';
require __DIR__ . '/../../app/news.php';
require __DIR__ . '/../../app/sites.php';
require __DIR__ . '/../../app/admin_pubs.php';
require __DIR__ . '/../../app/offer.php';
require __DIR__ . '/../../app/seo.php';
require __DIR__ . '/../../app/analytics.php';
require __DIR__ . '/../../app/cms.php';
require __DIR__ . '/../../app/postcards.php';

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
function admin_listed(array $u): bool
{
    return in_array(strtolower($u['email']), array_map('strtolower', (array)cfg('admin_emails', ['support@craic.online'])), true);
}
function is_admin(array $u): bool
{
    // The owners in config.php prove their email with the admin-confirm link; people made admin from the
    // admin page (users.role) must have confirmed their email address.
    if (admin_listed($u)) return !empty($u['email_proven_at']);
    return ($u['role'] ?? null) === 'admin' && !empty($u['verified_at']);
}
/** True if this user may look after this pub's photos and listings: an admin, or the pub's approved owner. */
function can_manage(int $uid, string $pid): bool
{
    static $admin = [];
    if (!$uid) return false;
    if (!isset($admin[$uid])) {
        $row = q('SELECT email, email_proven_at, verified_at, role FROM users WHERE id = ?', [$uid])->fetch();
        $admin[$uid] = $row ? is_admin($row) : false;
    }
    return $admin[$uid] || is_owner($uid, $pid);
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
        'admin' => is_admin($u),
        'editor' => is_editor($u),
        'role' => staff_role($u),
        'adminPending' => admin_listed($u) && !is_admin($u),
        'area' => $u['area'] ?? null,
        'town' => $u['town'] ?? null,
        'bio' => $u['bio'] ?? null,
        'avatar' => avatar_url($u['avatar'] ?? null),
        'joined' => (int)$u['created_at'],
        'passwordChanged' => isset($u['password_changed_at']) ? (int)$u['password_changed_at'] : null,
        'marketing' => !empty($u['marketing_opt_in']),
        'privacyAgreed' => isset($u['privacy_agreed_at']) ? (int)$u['privacy_agreed_at'] : null,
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
function is_owner(int $uid, string $pid): bool
{
    return (bool)q("SELECT 1 FROM claims WHERE user_id = ? AND pub_id = ? AND status = 'approved'", [$uid, $pid])->fetch();
}
/**
 * What a pint can sensibly cost in a pub's currency (catches typos): pounds in the UK, euros in the Republic,
 * and each other country's own (public/track/countries.json, which carries each currency's sensible range).
 */
function price_range(string $pid): array
{
    static $byRegion = null;
    if ($byRegion === null) {
        $byRegion = [];
        foreach (json_decode((string)@file_get_contents(__DIR__ . '/../track/countries.json'), true) ?: [] as $c) {
            $byRegion[$c['key']] = isset($c['money']['min'], $c['money']['max']) ? [(float)$c['money']['min'], (float)$c['money']['max']] : $c['currency'];
        }
    }
    $region = pubs_by_id()[$pid]['region'] ?? '';
    $cur = in_array($region, ['dublin', 'leinster', 'munster', 'connacht', 'ulster'], true) ? 'EUR' : ($byRegion[$region] ?? 'GBP');
    if (is_array($cur)) return $cur;
    return [
        'GBP' => [1, 20], 'EUR' => [1, 20], 'CHF' => [1, 25], 'DKK' => [10, 150], 'SEK' => [10, 200], 'NOK' => [10, 250],
        'ISK' => [100, 4000], 'CZK' => [10, 300], 'PLN' => [1, 80], 'HUF' => [100, 6000], 'RON' => [1, 80], 'RSD' => [50, 1500],
        'MKD' => [20, 800], 'ALL' => [50, 1500], 'BAM' => [1, 30], 'MDL' => [5, 300], 'UAH' => [10, 500],
    ][$cur] ?? [1, 20];
}
function check_pub(string $id): void
{
    if (!array_key_exists($id, pub_ids())) fail('Unknown pub.', 404);
}

/** Admin only: the signed-in admin, or a 403. */
function need_admin(): array
{
    $u = need_user();
    if (!is_admin($u)) fail('Only the admin account can do that.', 403);
    return $u;
}
/**
 * Page text from 'Edit this page': keeps bold, italics, line breaks and links (http, https, mailto or a
 * path on this site) and drops everything else, so nothing saved can run scripts or change the layout.
 */
function clean_html(string $html): string
{
    $html = mb_substr($html, 0, 8000);
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="x">' . $html . '</div>', LIBXML_NONET);
    libxml_clear_errors();
    $root = $doc->getElementById('x');
    $walk = function (DOMNode $n) use (&$walk): string {
        $out = '';
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMText) { $out .= htmlspecialchars($c->nodeValue, ENT_QUOTES | ENT_HTML5); continue; }
            if (!$c instanceof DOMElement) continue;
            $tag = strtolower($c->tagName);
            if (in_array($tag, ['script', 'style', 'template', 'iframe', 'object', 'noscript', 'svg', 'math', 'textarea', 'select'], true)) continue;
            $inner = $walk($c);
            if ($tag === 'br') $out .= '<br>';
            elseif (in_array($tag, ['strong', 'b'], true)) $out .= "<strong>$inner</strong>";
            elseif (in_array($tag, ['em', 'i'], true)) $out .= "<em>$inner</em>";
            elseif ($tag === 'a') {
                $href = trim($c->getAttribute('href'));
                $out .= preg_match('#^(https?://|mailto:|/(?!/))#i', $href) ? '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '">' . $inner . '</a>' : $inner;
            } elseif (in_array($tag, ['div', 'p'], true)) $out .= ($out !== '' ? '<br>' : '') . $inner; // Enter in the editor
            else $out .= $inner;
        }
        return $out;
    };
    return trim(preg_replace('#(<br>\s*)+$#', '', $walk($root)));
}
function clean_page(string $p): string
{
    $p = '/' . trim(parse_url($p, PHP_URL_PATH) ?? '', '/');
    $p = $p === '/' ? '/' : $p . '/';
    if (!preg_match('#^/[a-z0-9/_-]*$#', $p) || strlen($p) > 80) fail('Unknown page.');
    return $p;
}

const EVENT_KINDS = [
    'music' => 'Live music', 'trad' => 'Trad session', 'dj' => 'DJ', 'quiz' => 'Quiz',
    'sport' => 'Sport on TV', 'comedy' => 'Comedy', 'other' => 'Other',
];
const MUSIC_KINDS = ['music', 'trad', 'dj'];
function drinks(): array
{
    static $all = null;
    if ($all === null) {
        $all = [];
        foreach (json_decode(file_get_contents(__DIR__ . '/../track/drinks.json'), true) as $g) foreach ($g['items'] as $d) $all[$d] = true;
    }
    return $all;
}
function check_drink($d): string
{
    $d = trim((string)$d);
    if (!isset(drinks()[$d])) fail('Pick a drink from the list.');
    return $d;
}
function photo_dir(): string
{
    return dirname(cfg('db_path')) . '/photos';
}
function photo_out(array $p, int $uid): array
{
    return [
        'id' => (int)$p['id'], 'kind' => $p['kind'], 'caption' => $p['caption'],
        'thumb' => '/api/photos/t-' . $p['file'], 'full' => '/api/photos/' . $p['file'],
        'w' => (int)$p['w'], 'h' => (int)$p['h'], 'at' => (int)$p['created_at'],
        'by' => $p['name'] ?? null,
        'canDelete' => $uid && ((int)$p['user_id'] === $uid || can_manage($uid, $p['pub_id'])),
    ];
}
/** Re-draws an uploaded picture as WebP (which strips location data and anything hidden in the file):
 *  a big copy up to 1600px and a 480px thumbnail. Returns [file, width, height]. */
function save_photo(string $raw, string $prefix): array
{
    if (strlen($raw) < 100) fail('Choose a photo.');
    if (strlen($raw) > 3_000_000) fail('That photo is too big. Try a smaller one.');
    $info = @getimagesizefromstring($raw);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) fail('That isn\'t a photo we can use. Try a JPG or PNG.');
    if ($info[0] * $info[1] > 40_000_000) fail('That photo is too big. Try a smaller one.');
    $src = @imagecreatefromstring($raw);
    if (!$src) fail('That photo couldn\'t be read. Try another one.');
    $dir = photo_dir();
    if (!is_dir($dir)) mkdir($dir, 0770, true);
    $file = $prefix . '-' . bin2hex(random_bytes(8)) . '.webp';
    $w = imagesx($src); $h = imagesy($src);
    $out = [];
    foreach ([['', 1600, 80], ['t-', 480, 72]] as [$pre, $max, $quality]) {
        $k = min(1, $max / max($w, $h));
        $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($h * $k));
        $dst = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        if (!imagewebp($dst, "$dir/$pre$file", $quality)) fail('Couldn\'t save the photo. Try again.', 500);
        if ($pre === '') $out = [$file, $nw, $nh];
    }
    return $out;
}
/** Does a picture look like one of the painted postcards: wide, with pale paper all round the edge? */
function looks_like_postcard(string $file): bool
{
    $im = @imagecreatefromwebp(photo_dir() . '/t-' . basename($file));
    if (!$im) return false;
    $w = imagesx($im); $h = imagesy($im);
    if ($w < $h * 1.2 || $w > $h * 1.8) return false;
    $pale = $all = 0;
    $look = function (int $x, int $y) use ($im, &$pale, &$all) {
        $c = imagecolorat($im, $x, $y);
        $all++;
        if (min(($c >> 16) & 255, ($c >> 8) & 255, $c & 255) >= 205) $pale++;
    };
    for ($i = 0; $i < 60; $i++) {
        foreach ([3, $h - 4] as $y) $look((int)($i * ($w - 1) / 59), $y);
        foreach ([3, $w - 4] as $x) $look($x, (int)($i * ($h - 1) / 59));
    }
    return $pale >= $all * 0.95;
}
function delete_photo_files(string $file): void
{
    $file = basename($file);
    @unlink(photo_dir() . '/' . $file);
    @unlink(photo_dir() . '/t-' . $file);
}
function event_out(array $e, int $uid): array
{
    return [
        'id' => (int)$e['id'], 'pubId' => $e['pub_id'], 'kind' => $e['kind'], 'title' => $e['title'],
        'day' => $e['day'], 'time' => $e['time'], 'details' => $e['details'],
        'photo' => $e['file'] ? ['thumb' => '/api/photos/t-' . $e['file'], 'full' => '/api/photos/' . $e['file']] : null,
        'fromPub' => is_owner((int)$e['user_id'], $e['pub_id']),
        'by' => $e['name'],
        'canDelete' => $uid && ((int)$e['user_id'] === $uid || can_manage($uid, $e['pub_id'])),
    ];
}
const EVENT_SELECT = 'SELECT e.*, p.file, u.name FROM events e LEFT JOIN photos p ON p.id = e.photo_id JOIN users u ON u.id = e.user_id';
function report_sig(string $type, int $id): string
{
    return hash_hmac('sha256', "report|$type|$id", server_secret());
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
// /news/ and /news/{slug}/ are pages, made here so shared links show each post's title and picture (see deploy/nginx.conf)
$uriPath = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/news(/|$)#', $uriPath)) {
    if ($method !== 'GET' && $method !== 'HEAD') { http_response_code(405); exit; }
    news_page($uriPath);
    exit;
}
// The public pages (home, Craic Track, Craic Live...) and the sitemap come through here so Admin -> SEO's wording is in the real page.
if (isset(SEO_PAGES[$uriPath]) || $uriPath === '/sitemap.xml') {
    if ($method !== 'GET' && $method !== 'HEAD') { http_response_code(405); exit; }
    if ($uriPath === '/sitemap.xml') seo_sitemap(); else seo_page($uriPath);
    exit;
}
// Every band and singer has a page of their own, /band/{name}: Craic Live's page, with their name and picture for shared links.
if (preg_match('#^/band(/|$)#', $uriPath)) {
    if ($method !== 'GET' && $method !== 'HEAD') { http_response_code(405); exit; }
    band_page($uriPath);
    exit;
}
// Anything else that isn't /api/... is a pub's website, craic.online/{slug} (nginx only sends unknown paths here).
if (!preg_match('#^/api(/|$)#', $uriPath)) {
    if ($method !== 'GET' && $method !== 'HEAD') { http_response_code(405); exit; }
    site_page($uriPath);
    exit;
}
$path = trim(preg_replace('#^/api#', '', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)), '/');
$parts = $path === '' ? [] : explode('/', $path);

// Writes must come from our own pages: they send JSON with this header, which other sites can't add without CORS.
// The exceptions: the unsubscribe link (email apps POST to it directly, and it's signed per person) and Stripe's
// webhook (signed by Stripe with the secret saved on /setup-payments/).
if ($method !== 'GET' && ($_SERVER['HTTP_X_CRAIC'] ?? '') !== '1' && !in_array($parts[0] ?? '', ['unsubscribe', 'stripe-webhook', 'offer-stop', 'follow-stop'], true)) fail('Bad request.', 400);

try {
    switch ($parts[0] ?? '') {

        /* ----- accounts ----- */

        case 'me':
            $u = current_user();
            out(['user' => $u ? public_user($u) : null, 'emailReady' => mail_ready()]);

        /* ----- pub websites and card payments (app/sites.php) ----- */

        /* ----- the website offer to pubs (app/offer.php) ----- */

        case 'offer':
            offer_route($method, $parts);

        case 'site-links':
            site_links();
        case 'hit':
            if ($method === 'POST') pv_hit();
            fail('Not found.', 404);
        case 'offer-stop':
            offer_stop($method);

        /* ----- the postcard shop (app/postcards.php) ----- */

        case 'postcards':
            postcards_route($method, $parts);

        case 'stripe-webhook':
            if ($method !== 'POST') fail('Use POST.', 405);
            stripe_webhook();

        case 'sites':
            sites_route($method, $parts);

        case 'payments-setup':
            payments_setup(need_admin(), $method);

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
            audit('email-connected', null, null, ['mailbox' => $box]);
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
            // The privacy policy must be agreed; marketing emails are a separate, optional choice (UK GDPR and PECR
            // don't allow making them a condition of signing up). Older app versions don't send these yet.
            if (empty($b['privacy'])) fail(!empty($b['app']) && !isset($b['privacy']) ? 'Update Craic Track to the latest version to create an account.' : 'Tick the box to agree to the privacy policy.');
            $marketing = !empty($b['marketing']);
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
            q('INSERT INTO users (name, email, password_hash, created_at, account_type, area, town, password_changed_at, privacy_agreed_at, marketing_opt_in, marketing_changed_at, last_login_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$name, $email, hash_password($pw), now(), $type, $area, $town, now(), now(), $marketing ? 1 : 0, now(), now()]);
            $u = q('SELECT * FROM users WHERE id = ?', [db()->lastInsertId()])->fetch();
            audit('signup', $u, null, ['type' => $type, 'area' => $area, 'marketing' => $marketing, 'from' => !empty($b['app']) ? 'app' : 'website']);
            if ($claim) {
                q('INSERT INTO claims (user_id, pub_id, pub_name, role, phone, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$u['id'], ...$claim, now()]);
                notify_claim((int)db()->lastInsertId());
            }
            $sent = send_link($u, 'verify');
            sign_in($u);
            out(['user' => public_user($u), 'emailSent' => $sent, 'emailReady' => mail_ready()] + (!empty($b['app']) ? ['token' => issue_app_token($u)] : []));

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
                audit('login-failed', null, null, ['email' => mb_substr($email, 0, 190), 'why' => 'no account']);
                fail('Wrong email or password.', 401);
            }
            if (!password_verify((string)($b['password'] ?? ''), $u['password_hash'])) {
                audit('login-failed', $u, null, ['why' => 'wrong password']);
                fail('Wrong email or password.', 401);
            }
            if (password_needs_rehash($u['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password((string)$b['password']), $u['id']]);
            }
            sign_in($u);
            q('UPDATE users SET last_login_at = ? WHERE id = ?', [now(), $u['id']]);
            audit('login', $u, null, ['from' => !empty($b['app']) ? 'app' : 'website']);
            out(['user' => public_user($u)] + (!empty($b['app']) ? ['token' => issue_app_token($u)] : []));

        case 'logout':
            if ($who = current_user()) audit('logout', $who);
            if (app_token_header() !== '') {
                q('DELETE FROM app_tokens WHERE token_hash = ?', [hash('sha256', app_token_header())]);
                out(['ok' => true]);
            }
            start_session();
            $_SESSION = [];
            session_destroy();
            out(['ok' => true]);

        case 'verify':
            if ($method !== 'POST') fail('Use POST.', 405);
            $u = use_token((string)(body()['token'] ?? ''), 'verify');
            if (!$u) fail('That link has expired or was already used. Sign in and send a new one.');
            q('UPDATE users SET verified_at = ? WHERE id = ? AND verified_at IS NULL', [now(), $u['id']]);
            q('UPDATE users SET email_proven_at = ? WHERE id = ?', [now(), $u['id']]);
            audit('email-confirmed', $u);
            sign_in(q('SELECT * FROM users WHERE id = ?', [$u['id']])->fetch());
            out(['user' => public_user(current_user())]);

        case 'resend':
            $u = need_user();
            if ($u['verified_at']) out(['ok' => true]);
            if (rate_limited('resend:' . $u['id'], 3, 3600)) fail('We\'ve sent a few already. Check your spam folder, or try again in an hour.', 429);
            out(['ok' => send_link($u, 'verify')]);

        case 'admin-confirm':
            // Sends a link to an admin address; clicking it switches admin on for that account.
            if ($method !== 'POST') fail('Use POST.', 405);
            $u = need_user();
            if (!admin_listed($u)) fail('This account isn\'t an admin address.', 403);
            if (is_admin($u)) out(['ok' => true, 'already' => true]);
            if (!mail_ready()) fail('Email isn\'t connected yet.', 503);
            if (rate_limited('adminconfirm:' . $u['id'], 3, 3600)) fail('We\'ve sent a few already. Check the inbox and spam folder.', 429);
            send_link($u, 'verify');
            audit('admin-link-sent', $u);
            out(['ok' => true]);

        case 'forgot':
            if ($method !== 'POST') fail('Use POST.', 405);
            $email = strtolower(trim((string)(body()['email'] ?? '')));
            if (rate_limited('forgot:' . client_ip(), 5, 3600)) fail('Too many requests. Try again later.', 429);
            if (!mail_ready()) fail('Password reset by email isn\'t switched on yet. Sorry! It\'s coming soon.', 503);
            $u = q('SELECT * FROM users WHERE email = ?', [$email])->fetch();
            if ($u && !rate_limited('forgot:' . $u['id'], 3, 3600)) { send_link($u, 'reset'); audit('password-reset-asked', $u); }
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
            q('UPDATE users SET password_hash = ?, verified_at = COALESCE(verified_at, ?), email_proven_at = ?, session_ver = session_ver + 1, password_changed_at = ? WHERE id = ?',
                [hash_password((string)$b['password']), now(), now(), now(), $u['id']]);
            audit('password-reset', $u);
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
            audit('profile-updated', $u);
            out(['user' => public_user(current_user())]);

        case 'marketing':
            // Your choice about marketing emails: change it any time from your account.
            $u = need_user();
            if ($method !== 'POST') fail('Use POST.', 405);
            $on = !empty(body()['on']);
            q('UPDATE users SET marketing_opt_in = ?, marketing_changed_at = ? WHERE id = ?', [$on ? 1 : 0, now(), $u['id']]);
            audit($on ? 'marketing-opt-in' : 'marketing-opt-out', $u);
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
            // The page has already painted it as a watercolour (public/js/paint-photo.js); a p in the name says so.
            // Re-draw it as a fresh 320x320 square: this strips location data and anything hidden in the file.
            $w = imagesx($src); $h = imagesy($src); $side = min($w, $h);
            $dst = imagecreatetruecolor(320, 320);
            imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 320, 320, $side, $side);
            if (!is_dir($dir)) mkdir($dir, 0770, true);
            $file = 'u' . $u['id'] . '-' . (isset($_GET['painted']) ? 'p' : '') . bin2hex(random_bytes(8)) . '.webp';
            if (!imagewebp($dst, "$dir/$file", 82)) fail('Couldn\'t save the picture. Try again.', 500);
            q('UPDATE users SET avatar = ? WHERE id = ?', [$file, $u['id']]);
            if ($old && is_file($old)) unlink($old);
            out(['user' => public_user(current_user())]);

        case 'avatars':
            // GET /api/avatars/{file}: profile pictures (stored outside the web root)
            $file = basename((string)($parts[1] ?? ''));
            $path = dirname(cfg('db_path')) . '/avatars/' . $file;
            if (!preg_match('/^u\d+-p?[0-9a-f]{16}\.webp$/', $file) || !is_file($path)) fail('Not found.', 404);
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
            audit('password-changed', $u);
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
            q('UPDATE users SET email = ?, verified_at = NULL, email_proven_at = NULL WHERE id = ?', [$email, $u['id']]);
            audit('email-changed', $u, null, ['from' => $u['email'], 'to' => $email]);
            $u = current_user();
            send_link($u, 'verify');
            out(['user' => public_user($u), 'emailReady' => mail_ready()]);

        case 'logout-others':
            $u = need_user();
            if ($method !== 'POST') fail('Use POST.', 405);
            q('UPDATE users SET session_ver = session_ver + 1 WHERE id = ?', [$u['id']]);
            audit('signed-out-everywhere', $u);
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
                audit($action === 'approve' ? 'claim-approved' : 'claim-rejected', null, $c['pub_id'], ['pub' => $pub, 'claimant' => (int)$c['user_id'], 'by' => 'link in support@ email']);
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
            audit('pub-claimed', $u, $pubId ?: null, ['pub' => $pubId ? (pubs_by_id()[$pubId]['name'] ?? $pubId) : $pubName]);
            q("UPDATE users SET account_type = 'owner' WHERE id = ?", [$u['id']]);
            out(['user' => public_user(current_user())]);

        case 'account':
            $u = need_user();
            if ($method === 'DELETE') {
                if ($u['avatar']) @unlink(dirname(cfg('db_path')) . '/avatars/' . basename($u['avatar']));
                foreach (q('SELECT file FROM photos WHERE user_id = ?', [$u['id']]) as $ph) delete_photo_files($ph['file']);
                audit('account-deleted', $u);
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

        // what admins changed or added on the pub list (the rest is the file /track/pubs.json)
        case 'pub-changes':
            out(pub_changes_out());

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
                foreach (q('SELECT pub_id, drink FROM pub_drinks ORDER BY drink') as $r) $res[$r['pub_id']]['drinks'][] = $r['drink'];
                foreach (q('SELECT c.pub_id, p.file FROM pub_covers c JOIN photos p ON p.id = c.photo_id') as $r) $res[$r['pub_id']]['cover'] = '/api/photos/t-' . $r['file'];
                foreach (q('SELECT c.pub_id, p.file FROM pub_postcards c JOIN photos p ON p.id = c.photo_id') as $r) $res[$r['pub_id']]['postcard'] = '/api/photos/t-' . $r['file'];
                foreach (q('SELECT pub_id, COUNT(*) n FROM photos GROUP BY pub_id') as $r) $res[$r['pub_id']]['photos'] = (int)$r['n'];
                $mk = "'" . implode("','", MUSIC_KINDS) . "'";
                foreach (q("SELECT pub_id, MIN(day) d FROM events WHERE day >= ? AND kind IN ($mk) GROUP BY pub_id", [date('Y-m-d')]) as $r) $res[$r['pub_id']]['music'] = $r['d'];
                foreach (q('SELECT pub_id, COUNT(*) n FROM events WHERE day >= ? GROUP BY pub_id', [date('Y-m-d')]) as $r) $res[$r['pub_id']]['events'] = (int)$r['n'];
                if ($uid) {
                    foreach (q('SELECT pub_id, COUNT(*) n FROM visits WHERE user_id = ? GROUP BY pub_id', [$uid]) as $r) {
                        $res[$r['pub_id']]['myVisits'] = (int)$r['n'];
                    }
                    foreach (q('SELECT pub_id FROM ratings WHERE user_id = ?', [$uid]) as $r) $res[$r['pub_id']]['rated'] = true;
                }
                summary_extras($res);
                out(['pubs' => (object)$res, 'night' => $night, 'hidden' => array_keys(hidden_pubs())]);
            }

            $pid = (string)$parts[1];
            check_pub($pid);
            $sub = $parts[2] ?? '';

            if ($sub === '' && $method === 'GET') {
                // Count one look per person per pub per day for the owner's stats (owners' own looks don't count).
                // The hits row that stops repeat counting holds a scrambled IP and is deleted within a day.
                if (!($uid && can_manage($uid, $pid)) && !rate_limited('view:' . substr(hash_hmac('sha256', client_ip(), server_secret()), 0, 16) . ':' . $pid, 1, 86400)) {
                    q('INSERT INTO pub_views (pub_id, day, n) VALUES (?, ?, 1) ON CONFLICT(pub_id, day) DO UPDATE SET n = n + 1', [$pid, date('Y-m-d')]);
                }
                $agg = q('SELECT COUNT(*) n, AVG(pint) pint, AVG(atmosphere) atmosphere, AVG(food_staff) foodStaff, AVG(craic) craic, AVG(NULLIF(price,0)) price FROM ratings WHERE pub_id = ?', [$pid])->fetch();
                $pp = q('SELECT AVG(price) FROM prices WHERE pub_id = ?', [$pid])->fetchColumn();
                if ($pp !== null && $pp !== false) $agg['price'] = $pp;
                $cv = q('SELECT COUNT(*) n, AVG(level) lvl FROM craic_votes WHERE pub_id = ? AND night = ?', [$pid, $night])->fetch();
                $comments = q('SELECT u.id uid, u.name, u.avatar, u.area, u.town, r.comment, r.at, (r.pint + r.atmosphere + r.food_staff + r.craic) * 2.5 pct
                               FROM ratings r JOIN users u ON u.id = r.user_id
                               WHERE r.pub_id = ? AND r.comment IS NOT NULL AND r.comment <> \'\' ORDER BY r.at DESC LIMIT 20', [$pid])->fetchAll();
                $mine = $uid ? q('SELECT pint, atmosphere, food_staff foodStaff, craic, price, comment, at FROM ratings WHERE user_id = ? AND pub_id = ?', [$uid, $pid])->fetch() : null;
                $myVote = $uid ? q('SELECT level FROM craic_votes WHERE user_id = ? AND pub_id = ? AND night = ?', [$uid, $pid, $night])->fetchColumn() : false;
                $visits = $uid ? q('SELECT id, day, note FROM visits WHERE user_id = ? AND pub_id = ? ORDER BY day DESC, id DESC', [$uid, $pid])->fetchAll() : [];
                $n = (int)$agg['n'];
                out(pub_extras($pid, $uid) + [
                    'ratings' => $n,
                    'avgPrice' => $agg['price'] !== null ? round((float)$agg['price'], 2) : null,
                    'avg' => $n ? [
                        'pint' => round((float)$agg['pint'], 1), 'atmosphere' => round((float)$agg['atmosphere'], 1),
                        'foodStaff' => round((float)$agg['foodStaff'], 1), 'craic' => round((float)$agg['craic'], 1),
                        'price' => $agg['price'] !== null ? round((float)$agg['price'], 2) : null,
                    ] : null,
                    'pct' => $n ? (int)round(((float)$agg['pint'] + $agg['atmosphere'] + $agg['foodStaff'] + $agg['craic']) / 4 * 10) : null,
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
                    'cover' => ($cv2 = q('SELECT p.*, u.name FROM pub_covers c JOIN photos p ON p.id = c.photo_id JOIN users u ON u.id = p.user_id WHERE c.pub_id = ?', [$pid])->fetch()) ? photo_out($cv2, $uid) : null,
                    'postcard' => ($pc = q('SELECT p.*, u.name FROM pub_postcards c JOIN photos p ON p.id = c.photo_id JOIN users u ON u.id = p.user_id WHERE c.pub_id = ?', [$pid])->fetch()) ? photo_out($pc, $uid) : null,
                    'canManage' => can_manage($uid, $pid),
                    'photos' => array_map(fn($ph) => photo_out($ph, $uid),
                        q('SELECT p.*, u.name FROM photos p JOIN users u ON u.id = p.user_id WHERE p.pub_id = ? ORDER BY p.created_at DESC LIMIT 60', [$pid])->fetchAll()),
                    'events' => array_map(fn($e) => event_out($e, $uid),
                        q(EVENT_SELECT . ' WHERE e.pub_id = ? AND e.day >= ? ORDER BY e.day, e.time LIMIT 50', [$pid, date('Y-m-d')])->fetchAll()),
                    'prices' => array_map(fn($r) => ['drink' => $r['drink'], 'price' => round((float)$r['avg'], 2), 'n' => (int)$r['n'], 'at' => (int)$r['at']],
                        q('SELECT drink, AVG(price) avg, COUNT(*) n, MAX(at) at FROM prices WHERE pub_id = ? GROUP BY drink ORDER BY drink', [$pid])->fetchAll()),
                    'myPrices' => $uid ? q('SELECT drink, price FROM prices WHERE user_id = ? AND pub_id = ?', [$uid, $pid])->fetchAll(PDO::FETCH_KEY_PAIR) : [],
                    'drinks' => array_map(fn($r) => ['drink' => $r['drink'], 'canRemove' => $uid && ((int)$r['user_id'] === $uid || can_manage($uid, $pid))],
                        q('SELECT drink, user_id FROM pub_drinks WHERE pub_id = ? ORDER BY drink', [$pid])->fetchAll()),
                ]);
            }

            if ($sub === 'rating' && $method === 'POST') {
                $u = need_user(true);
                $b = body();
                $price = isset($b['price']) && $b['price'] !== '' && $b['price'] !== null ? (float)$b['price'] : null;
                [$lo, $hi] = price_range($pid);
                if ($price !== null && ($price < $lo || $price > $hi)) fail('That price looks wrong for a pint here. Check it\'s in the local currency.');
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

            if ($sub === 'price' && $method === 'POST') {
                $u = need_user(true);
                $b = body();
                $drink = check_drink($b['drink'] ?? '');
                $raw = $b['price'] ?? null;
                if ($raw === null || $raw === '') {
                    q('DELETE FROM prices WHERE user_id = ? AND pub_id = ? AND drink = ?', [$u['id'], $pid, $drink]);
                    out(['ok' => true]);
                }
                $price = round((float)$raw, 2);
                [$lo, $hi] = price_range($pid);
                if ($price < $lo || $price > $hi) fail('That price looks wrong for a pint here. Check it\'s in the local currency.');
                if (rate_limited('price:' . $u['id'], 60, 86400)) fail('That\'s a lot of prices for one day. Try again tomorrow.', 429);
                q('INSERT OR REPLACE INTO prices (user_id, pub_id, drink, price, at) VALUES (?, ?, ?, ?, ?)', [$u['id'], $pid, $drink, $price, now()]);
                q('INSERT OR IGNORE INTO pub_drinks (pub_id, drink, user_id, at) VALUES (?, ?, ?, ?)', [$pid, $drink, $u['id'], now()]);
                out(['ok' => true]);
            }

            if ($sub === 'postcard' && $method === 'POST') {
                // {photoId} makes that picture the pub's postcard; {photoId: null} makes it an ordinary photo again
                $u = need_user(true);
                if (!can_manage((int)$u['id'], $pid)) fail('Only an admin or the pub can choose its postcard.', 403);
                $photoId = (int)(body()['photoId'] ?? 0);
                if ($photoId && !q('SELECT 1 FROM photos WHERE id = ? AND pub_id = ?', [$photoId, $pid])->fetch()) fail('That photo isn\'t on this pub.');
                if ($photoId) q('INSERT OR REPLACE INTO pub_postcards (pub_id, photo_id, user_id, at) VALUES (?, ?, ?, ?)', [$pid, $photoId, $u['id'], now()]);
                else q('DELETE FROM pub_postcards WHERE pub_id = ?', [$pid]);
                audit($photoId ? 'postcard-set' : 'postcard-removed', $u, $pid, $photoId ? ['photo' => $photoId] : []);
                out(['ok' => true]);
            }
            if ($sub === 'cover' && $method === 'POST') {
                // {photoId} makes that photo the pub's main photo; {photoId: null} takes it off
                $u = need_user();
                if (!can_manage((int)$u['id'], $pid)) fail('Only an admin or the pub can choose its main photo.', 403);
                $photoId = (int)(body()['photoId'] ?? 0);
                if (!$photoId) { q('DELETE FROM pub_covers WHERE pub_id = ?', [$pid]); audit('main-photo-removed', $u, $pid); out(['ok' => true]); }
                if (!q('SELECT 1 FROM photos WHERE id = ? AND pub_id = ?', [$photoId, $pid])->fetch()) fail('That photo isn\'t on this pub.');
                q('INSERT OR REPLACE INTO pub_covers (pub_id, photo_id, user_id, at) VALUES (?, ?, ?, ?)', [$pid, $photoId, $u['id'], now()]);
                audit('main-photo-set', $u, $pid, ['photo' => $photoId]);
                out(['ok' => true]);
            }

            if ($sub === 'drinks' && $method === 'POST') {
                $u = need_user(true);
                $b = body();
                $drink = check_drink($b['drink'] ?? '');
                if (!empty($b['remove'])) {
                    $row = q('SELECT user_id FROM pub_drinks WHERE pub_id = ? AND drink = ?', [$pid, $drink])->fetch();
                    if ($row && (int)$row['user_id'] !== (int)$u['id'] && !can_manage((int)$u['id'], $pid)) fail('Only the person who added it, or the pub, can take it off.', 403);
                    q('DELETE FROM pub_drinks WHERE pub_id = ? AND drink = ?', [$pid, $drink]);
                    out(['ok' => true]);
                }
                if (rate_limited('drink:' . $u['id'], 80, 86400)) fail('That\'s a lot for one day. Try again tomorrow.', 429);
                q('INSERT OR IGNORE INTO pub_drinks (pub_id, drink, user_id, at) VALUES (?, ?, ?, ?)', [$pid, $drink, $u['id'], now()]);
                out(['ok' => true]);
            }

            if ($sub === 'photos' && $method === 'POST') {
                // raw image in the body; ?kind=place|poster|postcard&caption=...
                $u = need_user(true);
                $kind = ($_GET['kind'] ?? 'place') === 'poster' ? 'poster' : 'place';
                $caption = clean_text($_GET['caption'] ?? '', 120, 'caption');
                $postcard = ($_GET['kind'] ?? '') === 'postcard' && can_manage((int)$u['id'], $pid);
                if (!is_admin($u) && rate_limited('photo:' . $u['id'], 30, 86400)) fail('That\'s 30 photos today. Try again tomorrow.', 429);
                $raw = file_get_contents('php://input', false, null, 0, 3_000_001);
                [$file, $w, $h] = save_photo((string)$raw, 'p' . $u['id']);
                q('INSERT INTO photos (pub_id, user_id, kind, file, caption, w, h, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$pid, $u['id'], $kind, $file, $caption, $w, $h, now()]);
                $id = (int)db()->lastInsertId();
                audit('photo-added', $u, $pid, ['photo' => $id, 'kind' => $kind]);
                if (!empty($_GET['cover']) && can_manage((int)$u['id'], $pid)) {
                    q('INSERT OR REPLACE INTO pub_covers (pub_id, photo_id, user_id, at) VALUES (?, ?, ?, ?)', [$pid, $id, $u['id'], now()]);
                }
                // A postcard added with the round "Add photo" button counts as one too, if the pub has none yet.
                if (!$postcard && $kind === 'place' && can_manage((int)$u['id'], $pid) && !q('SELECT 1 FROM pub_postcards WHERE pub_id = ?', [$pid])->fetch()) $postcard = looks_like_postcard($file);
                if ($postcard) {
                    q('INSERT OR REPLACE INTO pub_postcards (pub_id, photo_id, user_id, at) VALUES (?, ?, ?, ?)', [$pid, $id, $u['id'], now()]);
                    // and the round picture beside its name, if it hasn't one
                    q('INSERT OR IGNORE INTO pub_covers (pub_id, photo_id, user_id, at) VALUES (?, ?, ?, ?)', [$pid, $id, $u['id'], now()]);
                }
                $ph = q('SELECT p.*, u.name FROM photos p JOIN users u ON u.id = p.user_id WHERE p.id = ?', [$id])->fetch();
                out(['photo' => photo_out($ph, (int)$u['id'])]);
            }

            if ($sub === 'flag' && $method === 'POST') out(flag_pub(need_user(true), $pid, body()));
            if ($sub === 'sports' && $method === 'POST') out(set_sport(need_user(true), $pid, body()));
            if ($sub === 'about' && $method === 'POST') out(set_about(need_user(true), $pid, body()));
            if ($sub === 'food' && $method === 'POST') out(set_food(need_user(true), $pid, body()));
            if ($sub === 'regulars' && $method === 'POST') out(add_regular(need_user(true), $pid, body()));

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

        case 'photos':
            if ($method === 'DELETE') {
                // DELETE /api/photos/{id}: the person who added it, or the pub
                $u = need_user();
                $ph = q('SELECT * FROM photos WHERE id = ?', [(int)($parts[1] ?? 0)])->fetch();
                if (!$ph) fail('Not found.', 404);
                if ((int)$ph['user_id'] !== (int)$u['id'] && !can_manage((int)$u['id'], $ph['pub_id'])) fail('Only the person who added it, or the pub, can delete it.', 403);
                q('DELETE FROM photos WHERE id = ?', [$ph['id']]);
                delete_photo_files($ph['file']);
                audit('photo-deleted', $u, $ph['pub_id'], ['photo' => (int)$ph['id'], 'addedBy' => (int)$ph['user_id']]);
                out(['ok' => true]);
            }
            // GET /api/photos/{file}: photos are stored outside the web root
            $file = basename((string)($parts[1] ?? ''));
            $path = photo_dir() . '/' . $file;
            if (!preg_match('/^(t-)?p\d+-[0-9a-f]{16}\.webp$/', $file) || !is_file($path)) fail('Not found.', 404);
            header_remove('Cache-Control');
            header('Content-Type: image/webp');
            header('Cache-Control: public, max-age=31536000, immutable');
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;

        case 'events':
            $u = current_user();
            $uid = $u ? (int)$u['id'] : 0;
            if ($method === 'GET' && !isset($parts[1])) {
                // GET /api/events : everything on from today, for the next 90 days
                $rows = q(EVENT_SELECT . ' WHERE e.day >= ? AND e.day <= ? ORDER BY e.day, e.time IS NULL, e.time, e.id LIMIT 400',
                    [date('Y-m-d'), date('Y-m-d', strtotime('+90 days'))])->fetchAll();
                out(['events' => array_map(fn($e) => event_out($e, $uid), $rows), 'today' => date('Y-m-d'), 'kinds' => EVENT_KINDS]);
            }
            if ($method === 'POST' && !isset($parts[1])) {
                // POST /api/events {pubId, kind, details, photoId, nights: [{day, time, title}]}
                $u = need_user(true);
                $b = body();
                $pid = (string)($b['pubId'] ?? '');
                check_pub($pid);
                $kind = (string)($b['kind'] ?? '');
                if (!isset(EVENT_KINDS[$kind])) fail('Pick what kind of thing is on.');
                $details = clean_text($b['details'] ?? '', 500, 'details');
                $photoId = null;
                if (!empty($b['photoId'])) {
                    $ph = q('SELECT id FROM photos WHERE id = ? AND pub_id = ? AND user_id = ?', [(int)$b['photoId'], $pid, $u['id']])->fetch();
                    if (!$ph) fail('That poster photo couldn\'t be found. Add it again.');
                    $photoId = (int)$ph['id'];
                }
                $nights = is_array($b['nights'] ?? null) ? array_slice($b['nights'], 0, 21) : [];
                if (!$nights) fail('Add at least one night.');
                if (count($nights) > 20) fail('That\'s more than 20 nights. Add them in two goes.');
                if (rate_limited('events:' . $u['id'], 60, 86400)) fail('That\'s a lot for one day. Try again tomorrow.', 429);
                $rows = [];
                foreach ($nights as $i => $n) {
                    $row = $i + 1;
                    $day = (string)($n['day'] ?? '');
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day < date('Y-m-d') || $day > date('Y-m-d', strtotime('+365 days'))) fail("Night $row: pick a date from today on.");
                    $time = trim((string)($n['time'] ?? ''));
                    if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) fail("Night $row: the time doesn't look right.");
                    $title = trim(preg_replace('/\s+/', ' ', (string)($n['title'] ?? '')));
                    if ($title === '') fail("Night $row: say who's on or what it is.");
                    if (mb_strlen($title) > 80) fail("Night $row: keep it under 80 characters.");
                    $rows[] = [$day, $time ?: null, $title];
                }
                $now = now();
                foreach ($rows as [$day, $time, $title]) {
                    q('INSERT INTO events (pub_id, user_id, kind, title, day, time, details, photo_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$pid, $u['id'], $kind, $title, $day, $time, $details, $photoId, $now]);
                }
                audit('gigs-added', $u, $pid, ['count' => count($rows), 'title' => $rows[0][2] ?? null, 'kind' => $kind]);
                out(['ok' => true, 'added' => count($rows)]);
            }
            if ($method === 'DELETE' && isset($parts[1])) {
                $u = need_user();
                $e = q('SELECT * FROM events WHERE id = ?', [(int)$parts[1]])->fetch();
                if (!$e) fail('Not found.', 404);
                if ((int)$e['user_id'] !== (int)$u['id'] && !can_manage((int)$u['id'], $e['pub_id'])) fail('Only the person who added it, or the pub, can delete it.', 403);
                q('DELETE FROM events WHERE id = ?', [$e['id']]);
                audit('gig-deleted', $u, $e['pub_id'], ['title' => $e['title'], 'day' => $e['day'], 'addedBy' => (int)$e['user_id']]);
                out(['ok' => true]);
            }
            fail('Not found.', 404);

        case 'report':
            // GET /api/report/remove?type&id&sig : the signed link in the email to support@
            if (($parts[1] ?? '') === 'remove' && $method === 'GET') {
                header('Content-Type: text/html; charset=utf-8');
                $type = (string)($_GET['type'] ?? ''); $id = (int)($_GET['id'] ?? 0);
                $page = fn($t) => exit('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:sans-serif;padding:30px;background:#f5ebd7"><h2>' . htmlspecialchars($t) . '</h2><p><a href="/track/">Back to Craic Track</a></p>');
                if (!in_array($type, ['photo', 'event'], true) || !hash_equals(report_sig($type, $id), (string)($_GET['sig'] ?? ''))) $page('That link isn\'t valid.');
                if ($type === 'photo') {
                    $ph = q('SELECT * FROM photos WHERE id = ?', [$id])->fetch();
                    if (!$ph) $page('Already gone.');
                    q('DELETE FROM photos WHERE id = ?', [$id]);
                    delete_photo_files($ph['file']);
                } else {
                    if (!q('SELECT 1 FROM events WHERE id = ?', [$id])->fetch()) $page('Already gone.');
                    q('DELETE FROM events WHERE id = ?', [$id]);
                }
                audit('report-removed', null, null, ['type' => $type, 'id' => $id, 'by' => 'link in support@ email']);
                $page('Removed. Thanks for keeping it tidy.');
            }
            if ($method !== 'POST') fail('Use POST.', 405);
            $b = body();
            $type = (string)($b['type'] ?? ''); $id = (int)($b['id'] ?? 0);
            if (!in_array($type, ['photo', 'event'], true)) fail('Bad request.');
            if (rate_limited('report:' . client_ip(), 10, 3600)) fail('Too many reports. Try again later.', 429);
            $reason = clean_text($b['reason'] ?? '', 300, 'reason') ?? '';
            if ($type === 'photo') {
                $it = q('SELECT p.*, u.name, u.email FROM photos p JOIN users u ON u.id = p.user_id WHERE p.id = ?', [$id])->fetch();
                $what = $it ? 'A photo at ' . (pubs_by_id()[$it['pub_id']]['name'] ?? $it['pub_id']) . ': ' . cfg('base_url') . '/api/photos/' . $it['file'] : '';
            } else {
                $it = q('SELECT e.*, u.name, u.email FROM events e JOIN users u ON u.id = e.user_id WHERE e.id = ?', [$id])->fetch();
                $what = $it ? 'An event at ' . (pubs_by_id()[$it['pub_id']]['name'] ?? $it['pub_id']) . ": \"{$it['title']}\" on {$it['day']}" : '';
            }
            if (!$it) fail('Not found.', 404);
            $url = cfg('base_url') . '/api/report/remove?' . http_build_query(['type' => $type, 'id' => $id, 'sig' => report_sig($type, $id)]);
            $text = "Someone reported this on Craic Track.\n\n$what\nAdded by: {$it['name']} <{$it['email']}>\nReason: " . ($reason ?: '(none given)') . "\n\nRemove it: $url\n\nIf it's fine, ignore this email.";
            if (mail_ready()) send_mail(cfg('support_email'), 'Reported on Craic Track', $text,
                email_html('Something was reported', "$what. Added by {$it['name']}. Reason: " . ($reason ?: 'none given') . '. If it\'s fine, ignore this email.', 'Remove it', $url));
            q('INSERT INTO messages (name, email, message, emailed, at) VALUES (?, ?, ?, ?, ?)', ['Report', 'report@craic.online', $text, mail_ready() ? 1 : 0, now()]);
            audit('reported', current_user(), null, ['type' => $type, 'id' => $id]);
            out(['ok' => true]);

        /* ----- weekly nights, sport, the price league and pub crawls (app/extras.php) ----- */

        case 'regulars':
            regular_action($method, $parts);
        case 'sessions':
            out(['sessions' => all_regulars((string)($_GET['kind'] ?? 'trad')), 'kinds' => EVENT_KINDS]);
        case 'match':
            out(match_on());
        case 'league':
            out(league(trim((string)($_GET['drink'] ?? ''))));
        case 'crawls':
            crawls_route($method, $parts);
        case 'news':
            out(['posts' => news_list()]);
        case 'news.rss':
            news_rss();

        /* ----- Irish acts on tour (from Ticketmaster and Skiddle, refreshed daily by deploy/fetch-tours.php) ----- */

        case 'music':
            // GET /api/music : tour gigs, music in the pubs for the next 90 days and weekly music nights, for the one list
            $u = current_user();
            $uid = $u ? (int)$u['id'] : 0;
            $with = function (array $r) { [$c, $in] = pub_in($r['pubId']); return $r + ['country' => $c, 'in' => $in]; };
            $marks = "'" . implode("','", MUSIC_KINDS) . "'";
            $rows = q(EVENT_SELECT . " WHERE e.kind IN ($marks) AND e.day >= ? AND e.day <= ? ORDER BY e.day, e.time IS NULL, e.time, e.id LIMIT 400", [date('Y-m-d'), date('Y-m-d', strtotime('+90 days'))])->fetchAll();
            $weekly = array_merge(...array_map(fn($k) => all_regulars($k), MUSIC_KINDS));
            out(tours_public() + ['pubs' => array_map(fn($e) => $with(event_out($e, $uid)), $rows), 'weekly' => array_map($with, $weekly),
                'acts' => acts_public(), 'area' => $uid ? (q('SELECT place FROM follow_area WHERE user_id = ?', [$uid])->fetchColumn() ?: null) : null,
                'follows' => $uid ? q('SELECT act, place FROM act_follows WHERE user_id = ?', [$uid])->fetchAll(PDO::FETCH_KEY_PAIR) ?: (object)[] : (object)[]]);
        case 'follows':
            follows_api($method);
        case 'follow-stop':
            follow_stop($method);
        case 'act-requests':
            act_requests_api($method, $parts[1] ?? '');
        case 'session-finds':
            session_finds_api($method);

        case 'tours':
            $sub = $parts[1] ?? '';
            if ($sub === '' && $method === 'GET') {
                out(tours_public());
            }
            $u = need_user();
            if (!is_admin($u)) fail('Only the admin account can set up gigs.', 403);
            if ($sub === 'status' && $method === 'GET') {
                out(['keys' => ['ticketmaster' => (bool)tours_key('ticketmaster'), 'skiddle' => (bool)tours_key('skiddle')],
                     'status' => tours_status(), 'pending' => is_file(tours_dir() . '/tours.refresh'), 'acts' => count(tours_acts()['acts'])]);
            }
            if ($sub === 'key' && $method === 'POST') {
                $b = body();
                $source = (string)($b['source'] ?? 'ticketmaster');
                if (!isset(TOURS_SOURCES[$source])) fail('Pick Ticketmaster or Skiddle.');
                $key = trim((string)($b['key'] ?? ''));
                if (!preg_match('/^[A-Za-z0-9]{16,64}$/', $key)) fail($source === 'ticketmaster'
                    ? 'That doesn\'t look like a Ticketmaster key: it\'s the "Consumer Key", about 32 letters and numbers.'
                    : 'That doesn\'t look like a Skiddle key: it\'s a long string of letters and numbers.');
                if (rate_limited('tourkey:' . $u['id'], 10, 3600)) fail('Too many tries. Wait an hour.', 429);
                try { tours_check_key($source, $key); }
                catch (RuntimeException $e) { fail($e->getMessage()); }
                tours_save_key($source, $key);
                audit('gigs-key-saved', $u, $source);
                touch(tours_dir() . '/tours.refresh');
                out(['ok' => true]);
            }
            if ($sub === 'gig') gig_fix_api($u, $method); // put one gig's link right, or take it off
            if ($sub === 'pages') pages_api($u, $method, (string)($parts[2] ?? '')); // gigs from a band's own tour page
            if ($sub === 'acts') {
                // The bands to look for: list, look up on the ticket sites, add, change style, remove.
                $list = tours_acts();
                $act = $parts[2] ?? '';
                $find = function (string $name) use ($list): ?int {
                    foreach ($list['acts'] as $i => $a) if (tours_norm($a['name']) === tours_norm($name)) return $i;
                    return null;
                };
                if ($method === 'GET' && $act === '') {
                    $f = tours_dir() . '/tours.json';
                    $gigs = [];
                    $today = date('Y-m-d');
                    foreach ((is_file($f) ? (json_decode((string)file_get_contents($f), true)['events'] ?? []) : []) as $e) {
                        if ($e['date'] >= $today) $gigs[$e['act']] = ($gigs[$e['act']] ?? 0) + 1;
                    }
                    $cf = tours_dir() . '/tours-artists.json';
                    $cache = is_file($cf) ? (json_decode((string)file_get_contents($cf), true) ?: []) : [];
                    $on = fn($src, $a) => !empty($a[$src === 'ticketmaster' ? 'tm' : 'skiddle']) ? true
                        : (array_key_exists($a['name'], $cache[$src] ?? []) ? (bool)$cache[$src][$a['name']]['id'] : null);
                    out([
                        'styles' => $list['styles'],
                        'edited' => is_file(tours_acts_file()),
                        'keys' => ['ticketmaster' => (bool)tours_key('ticketmaster'), 'skiddle' => (bool)tours_key('skiddle')],
                        'acts' => array_map(fn($a) => [
                            'name' => $a['name'], 'style' => $a['style'], 'gigs' => $gigs[$a['name']] ?? 0,
                            'ticketmaster' => $on('ticketmaster', $a), 'skiddle' => $on('skiddle', $a),
                            'pinned' => !empty($a['tm']) || !empty($a['skiddle']),
                        ] + act_info($a['name']), $list['acts']),
                    ]);
                }
                if ($method !== 'POST') fail('Use POST.', 405);
                if ($act === 'picture') {
                    // the picture itself in the body; ?name=
                    $i = $find((string)($_GET['name'] ?? ''));
                    if ($i === null) fail('That band isn\'t on the list.');
                    out(act_picture_save($u, $list['acts'][$i]['name'], (string)file_get_contents('php://input', false, null, 0, MEDIA_MAX_BYTES + 1)));
                }
                $b = body();
                $name = trim(preg_replace('/\s+/', ' ', (string)($b['name'] ?? '')));
                if ($act === 'lookup') {
                    if (mb_strlen($name) < 2) fail('Type the band\'s name.');
                    if (!tours_any_key()) fail('Add a Ticketmaster or Skiddle key first, then you can look bands up.');
                    if (rate_limited('tourlookup:' . $u['id'], 60, 3600)) fail('Lots of lookups: wait a few minutes.', 429);
                    out(['results' => tours_lookup($name), 'already' => $find($name) !== null]);
                }
                $style = (string)($b['style'] ?? '');
                if ($act === 'add') {
                    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) fail('Type the band\'s name.');
                    if (!isset($list['styles'][$style])) fail('Pick a style.');
                    if (($i = $find($name)) !== null && !empty($b['request'])) { // asked for under a name that was spelt wrong
                        act_request_added($list['acts'][$i]['name'], (int)$b['request']);
                        out(['ok' => true, 'already' => true]);
                    }
                    if ($find($name) !== null) fail("$name is already on the list.");
                    $new = ['name' => $name, 'style' => $style];
                    foreach (['tm' => 'ticketmaster', 'skiddle' => 'skiddle'] as $k => $src) {
                        $id = trim((string)($b[$src] ?? ''));
                        if ($id !== '') {
                            if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)) fail('That artist id doesn\'t look right.');
                            $new[$k] = $id;
                        }
                    }
                    $list['acts'][] = $new;
                    tours_save_acts($list['acts']);
                    audit('gigs-act-added', $u, $name, ['style' => $style] + array_intersect_key($new, ['tm' => 1, 'skiddle' => 1]));
                    act_request_added($name, (int)($b['request'] ?? 0));
                    touch(tours_dir() . '/tours.refresh');
                    out(['ok' => true]);
                }
                $i = $find($name);
                if ($i === null) fail('That band isn\'t on the list.');
                if ($act === 'remove') {
                    $gone = $list['acts'][$i]['name'];
                    array_splice($list['acts'], $i, 1);
                    tours_save_acts($list['acts']);
                    if (isset(pages_all()[$gone])) { pages_change(function (array &$all) use ($gone) { unset($all[$gone]); }); tours_publish(); }
                    audit('gigs-act-removed', $u, $gone);
                    out(['ok' => true]);
                }
                if ($act === 'about') out(act_info_save($u, $list['acts'][$i]['name'], $b));
                if ($act === 'nopicture') out(act_picture_save($u, $list['acts'][$i]['name'], null));
                if ($act === 'style') {
                    if (!isset($list['styles'][$style])) fail('Pick a style.');
                    $was = $list['acts'][$i]['style'];
                    $list['acts'][$i]['style'] = $style;
                    tours_save_acts($list['acts']);
                    audit('gigs-act-style', $u, $list['acts'][$i]['name'], ['was' => $was, 'now' => $style]);
                    out(['ok' => true]);
                }
                fail('Not found.', 404);
            }
            if ($sub === 'refresh' && $method === 'POST') {
                touch(tours_dir() . '/tours.refresh');
                audit('gigs-refresh', $u);
                out(['ok' => true]);
            }
            fail('Not found.', 404);

        /* ----- 'Edit this page': text the admin changed on the site's pages ----- */

        case 'content':
            if ($method === 'GET') {
                $page = clean_page((string)($_GET['page'] ?? '/'));
                $rows = q('SELECT key, text, href FROM page_content WHERE page = ?', [$page])->fetchAll();
                $o = [];
                foreach ($rows as $r) $o[$r['key']] = ['html' => $r['text'], 'href' => $r['href']];
                out(['page' => $page, 'content' => (object)$o]);
            }
            $u = need_editor();
            if ($method !== 'POST') fail('Use POST.', 405);
            $b = body();
            $page = clean_page((string)($b['page'] ?? ''));
            $changes = is_array($b['changes'] ?? null) ? array_slice($b['changes'], 0, 200) : [];
            // Check every change first, so a mistake in one saves nothing rather than half the edits.
            $todo = [];
            foreach ($changes as $c) {
                $key = (string)($c['key'] ?? '');
                if (!preg_match('/^[a-z0-9-]{1,40}$/', $key)) continue;
                if (!empty($c['reset'])) { $todo[] = [$key, null, null, null]; continue; }
                $html = clean_html((string)($c['html'] ?? ''));
                if ($html === '') fail('A piece of text can\'t be empty. Use "Undo my change" to put the original back.');
                $href = isset($c['href']) && $c['href'] !== null ? trim((string)$c['href']) : null;
                if ($href !== null && !preg_match('#^(https?://|mailto:|/(?!/))#i', $href)) fail('Links must start with https://, mailto: or / (a page on this site).');
                $orig = isset($c['original']) ? clean_html((string)$c['original']) : null;
                $todo[] = [$key, $html, $href, $orig];
            }
            foreach ($todo as [$key, $html, $href, $orig]) {
                $old = q('SELECT text, href FROM page_content WHERE page = ? AND key = ?', [$page, $key])->fetch() ?: null;
                if ($html === null) {
                    q('DELETE FROM page_content WHERE page = ? AND key = ?', [$page, $key]);
                    audit('page-text-reset', $u, $page . '#' . $key, ['was' => $old['text'] ?? null]);
                    continue;
                }
                q('INSERT OR REPLACE INTO page_content (page, key, text, href, updated_at, user_id) VALUES (?, ?, ?, ?, ?, ?)', [$page, $key, $html, $href, now(), $u['id']]);
                audit('page-text-edited', $u, $page . '#' . $key, ['was' => $old['text'] ?? $orig, 'now' => $html] + ($href !== null ? ['link' => $href] : []));
            }
            $saved = count($todo);
            out(['ok' => true, 'saved' => $saved]);

        /* ----- admin: who has signed up, and the audit log ----- */

        case 'admin':
            $u = need_editor();
            $sub = $parts[1] ?? '';
            // Editors only get the content parts: news, pages and the picture library.
            if (!in_array($sub, ['news', 'media', 'pages'], true) && !is_admin($u)) fail('Only admins can do that.', 403);
            if ($sub === 'media') admin_media($u, $method, $parts);
            if ($sub === 'pages') admin_pages($u, $method, $parts);
            if ($sub === 'users' && ($parts[3] ?? '') === 'role' && $method === 'POST') admin_set_role($u, (int)($parts[2] ?? 0), body());
            if ($sub === 'news') admin_news($u, $method, $parts);
            if ($sub === 'sites') admin_sites($u, $method, $parts);
            if ($sub === 'postcards') admin_postcards($u, $method, $parts);
            if ($sub === 'pubs') admin_pubs($u, $method, $parts);
            if ($sub === 'offer') admin_offer($u, $method, $parts);
            if ($sub === 'settings' && $method === 'GET') admin_settings();
            if ($sub === 'site') admin_site($u, $method);
            if ($sub === 'overview' && $method === 'GET') admin_overview();
            if ($sub === 'seo') admin_seo($u, $method, $parts);
            if ($sub === 'analytics' && $method === 'GET') admin_analytics();
            if ($sub === 'flags' && $method === 'GET') out(['pubs' => admin_flags()]);
            if ($sub === 'flags' && $method === 'POST') { admin_flag_decide($u, body()); out(['ok' => true]); }
            if ($sub === 'users' && $method === 'GET') {
                $where = '1';
                $args = [];
                if (($qq = trim((string)($_GET['q'] ?? ''))) !== '') { $where .= ' AND (u.name LIKE ? OR u.email LIKE ? OR u.town LIKE ?)'; array_push($args, "%$qq%", "%$qq%", "%$qq%"); }
                if (($_GET['marketing'] ?? '') === '1') $where .= ' AND u.marketing_opt_in = 1';
                $rows = q("SELECT u.id, u.name, u.email, u.account_type, u.role, u.email_proven_at, u.area, u.town, u.created_at, u.last_login_at, u.verified_at,
                        u.marketing_opt_in, u.marketing_changed_at, u.privacy_agreed_at,
                        (SELECT COUNT(*) FROM ratings r WHERE r.user_id = u.id) ratings,
                        (SELECT COUNT(*) FROM visits v WHERE v.user_id = u.id) visits
                    FROM users u WHERE $where ORDER BY u.created_at DESC LIMIT 2000", $args)->fetchAll();
                $users = array_map(fn($r) => [
                    'id' => (int)$r['id'], 'name' => $r['name'], 'email' => $r['email'], 'type' => $r['account_type'],
                    'area' => AREAS[$r['area']] ?? null, 'town' => $r['town'], 'joined' => (int)$r['created_at'],
                    'lastLogin' => $r['last_login_at'] ? (int)$r['last_login_at'] : null, 'emailConfirmed' => (bool)$r['verified_at'],
                    'marketing' => (bool)$r['marketing_opt_in'], 'marketingChanged' => $r['marketing_changed_at'] ? (int)$r['marketing_changed_at'] : null,
                    'privacyAgreed' => $r['privacy_agreed_at'] ? (int)$r['privacy_agreed_at'] : null,
                    'ratings' => (int)$r['ratings'], 'visits' => (int)$r['visits'],
                    'role' => staff_role($r),
                ], $rows);
                $t = time();
                $count = fn($sql, $a = []) => (int)q($sql, $a)->fetchColumn();
                out(['users' => $users, 'totals' => [
                    'all' => $count('SELECT COUNT(*) FROM users'),
                    'marketing' => $count('SELECT COUNT(*) FROM users WHERE marketing_opt_in = 1'),
                    'week' => $count('SELECT COUNT(*) FROM users WHERE created_at >= ?', [$t - 7 * 86400]),
                    'month' => $count('SELECT COUNT(*) FROM users WHERE created_at >= ?', [$t - 30 * 86400]),
                    'owners' => $count("SELECT COUNT(*) FROM users WHERE account_type = 'owner'"),
                ]]);
            }
            if ($sub === 'users.csv' && $method === 'GET') {
                // Download for a mailing tool: only people who said yes to marketing emails, unless all=1.
                $all = ($_GET['all'] ?? '') === '1';
                $rows = q('SELECT name, email, account_type, area, town, created_at, marketing_opt_in, marketing_changed_at FROM users'
                    . ($all ? '' : ' WHERE marketing_opt_in = 1') . ' ORDER BY created_at')->fetchAll();
                audit('users-exported', $u, null, ['rows' => count($rows), 'which' => $all ? 'everyone' : 'marketing yes']);
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="craic-online-' . ($all ? 'all-users' : 'marketing-list') . '-' . date('Y-m-d') . '.csv"');
                $f = fopen('php://output', 'w');
                fputcsv($f, ['Name', 'Email', 'Account', 'Area', 'Town', 'Joined', 'Marketing emails', 'Marketing choice made']);
                // A leading = + - @ would run as a formula in a spreadsheet: put a ' in front.
                $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
                foreach ($rows as $r) fputcsv($f, array_map($safe, [$r['name'], $r['email'], $r['account_type'], AREAS[$r['area']] ?? '', $r['town'] ?? '',
                    date('Y-m-d', (int)$r['created_at']), $r['marketing_opt_in'] ? 'yes' : 'no', $r['marketing_changed_at'] ? date('Y-m-d H:i', (int)$r['marketing_changed_at']) : '']));
                exit;
            }
            if ($sub === 'emails') {
                $audience = (int)q('SELECT COUNT(*) ' . campaign_audience_sql())->fetchColumn();
                $act = $parts[2] ?? '';
                if ($method === 'GET' && $act === '') {
                    $list = q('SELECT c.*, u.name FROM campaigns c LEFT JOIN users u ON u.id = c.user_id ORDER BY c.id DESC LIMIT 50')->fetchAll();
                    out([
                        'audience' => $audience,
                        'unconfirmed' => (int)q('SELECT COUNT(*) FROM users WHERE marketing_opt_in = 1 AND verified_at IS NULL')->fetchColumn(),
                        'mailReady' => mail_ready(),
                        'perHour' => 60 * (int)cfg('campaign_per_minute', CAMPAIGN_PER_MINUTE_DEFAULT),
                        'campaigns' => array_map(fn($c) => [
                            'id' => (int)$c['id'], 'subject' => $c['subject'], 'body' => $c['body'], 'buttonText' => $c['button_text'], 'buttonUrl' => $c['button_url'],
                            'status' => $c['status'], 'by' => $c['name'], 'at' => (int)$c['created_at'], 'finished' => $c['finished_at'] ? (int)$c['finished_at'] : null,
                        ] + campaign_counts((int)$c['id']), $list),
                    ]);
                }
                if ($method !== 'POST') fail('Use POST.', 405);
                $b = body();
                if ($act === 'cancel') {
                    $id = (int)($b['id'] ?? 0);
                    q("UPDATE campaigns SET status = 'cancelled', finished_at = ? WHERE id = ? AND status = 'sending'", [now(), $id]);
                    q("UPDATE campaign_sends SET status = 'skipped' WHERE campaign_id = ? AND status = 'queued'", [$id]);
                    audit('email-campaign-stopped', $u, 'email #' . $id, campaign_counts($id));
                    out(['ok' => true]);
                }
                $c = campaign_clean($b);
                if (is_string($c)) fail($c);
                [$subject, $text, $bt, $bu] = $c;
                $draft = ['subject' => $subject, 'body' => $text, 'button_text' => $bt, 'button_url' => $bu];
                if ($act === 'preview') {
                    out(['html' => campaign_render($draft, (string)$u['name'], unsub_url((int)$u['id']))[1]]);
                }
                if (!mail_ready()) fail('Email isn\'t set up on the server yet, so nothing can be sent.');
                if ($act === 'test') {
                    if (rate_limited('campaign-test:' . $u['id'], 10, 3600)) fail('That\'s a lot of tests. Try again in a while.', 429);
                    $ok = campaign_send_one($draft, ['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email']]);
                    audit('email-test-sent', $u, null, ['subject' => $subject]);
                    if (!$ok) fail('The test didn\'t send. The mail server said no: check data/mail.log on the server.', 502);
                    out(['ok' => true, 'to' => $u['email']]);
                }
                if ($act === 'send') {
                    // The page sends the number of people it showed, so nobody sends to a list bigger than they saw.
                    if ((int)($b['expect'] ?? -1) !== $audience) fail("The number of people has changed to $audience. Check it and press Send again.");
                    if ($audience === 0) fail('Nobody has said yes to emails (with a confirmed address) yet.');
                    if (q("SELECT 1 FROM campaigns WHERE subject = ? AND created_at > ? AND status <> 'cancelled'", [$subject, now() - 3600])->fetch()) fail('An email with that subject went out in the last hour. Change the subject if you meant to send another.');
                    db()->beginTransaction();
                    q('INSERT INTO campaigns (subject, body, button_text, button_url, user_id, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$subject, $text, $bt, $bu, $u['id'], 'sending', now()]);
                    $id = (int)db()->lastInsertId();
                    q('INSERT INTO campaign_sends (campaign_id, user_id) SELECT ?, id ' . campaign_audience_sql(), [$id]);
                    db()->commit();
                    audit('email-campaign-started', $u, 'email #' . $id, ['subject' => $subject, 'to' => $audience]);
                    out(['ok' => true, 'id' => $id, 'to' => $audience]);
                }
                fail('Not found.', 404);
            }
            if ($sub === 'audit' && $method === 'GET') {
                $where = '1';
                $args = [];
                if (($a = (string)($_GET['action'] ?? '')) !== '' && preg_match('/^[a-z-]+$/', $a)) { $where .= ' AND action = ?'; $args[] = $a; }
                if (($qq = trim((string)($_GET['q'] ?? ''))) !== '') { $where .= ' AND (who LIKE ? OR target LIKE ? OR detail LIKE ?)'; array_push($args, "%$qq%", "%$qq%", "%$qq%"); }
                if (($before = (int)($_GET['before'] ?? 0)) > 0) { $where .= ' AND id < ?'; $args[] = $before; }
                $rows = q("SELECT a.*, u.name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id WHERE $where ORDER BY a.id DESC LIMIT 100", $args)->fetchAll();
                out(['entries' => array_map(fn($r) => [
                    'id' => (int)$r['id'], 'at' => (int)$r['at'], 'action' => $r['action'], 'who' => $r['who'], 'name' => $r['name'],
                    'userId' => $r['user_id'] ? (int)$r['user_id'] : null, 'target' => $r['target'],
                    'detail' => $r['detail'] ? json_decode($r['detail'], true) : null, 'ip' => $r['ip'],
                ], $rows), 'actions' => q('SELECT DISTINCT action FROM audit_log ORDER BY action')->fetchAll(PDO::FETCH_COLUMN)]);
            }
            fail('Not found.', 404);

        /* ----- one-click unsubscribe from marketing emails (signed link in every email) ----- */

        case 'unsubscribe':
            $id = (int)($_GET['u'] ?? 0);
            $sig = (string)($_GET['s'] ?? '');
            header('Content-Type: text/html; charset=utf-8');
            $page = function (string $title, string $msg, string $extra = '') {
                exit('<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . htmlspecialchars($title) . ' · Craic Online</title>'
                    . '<link rel="stylesheet" href="/css/site.css"><body><main class="wrap" style="max-width:520px;padding:60px 20px"><div class="card"><h1 style="margin-top:0">' . htmlspecialchars($title) . '</h1><p>' . htmlspecialchars($msg) . '</p>' . $extra
                    . '<p class="small muted" style="margin-bottom:0"><a href="/">craic.online</a></p></div></main></body></html>');
            };
            if (!$id || !hash_equals(unsub_sig($id), $sig)) $page('Link not valid', 'That unsubscribe link isn\'t complete. Copy the whole link from the email, or sign in and change it on your account page.');
            $u = q('SELECT * FROM users WHERE id = ?', [$id])->fetch();
            if (!$u) $page('Unsubscribed', 'There\'s no account for this any more, so you won\'t get our emails.');
            if ($method === 'POST') {
                if ($u['marketing_opt_in']) {
                    q('UPDATE users SET marketing_opt_in = 0, marketing_changed_at = ? WHERE id = ?', [now(), $id]);
                    audit('marketing-opt-out', $u, null, ['via' => 'unsubscribe link']);
                }
                $page('Unsubscribed', 'Done. You won\'t get any more emails about pubs, gigs and offers. We\'ll still email you about your account, like password resets.',
                    '<p class="small">Changed your mind? Turn emails back on from your <a href="/account/">account page</a>.</p>');
            }
            // A page with a button rather than unsubscribing on GET, because some email scanners open every link.
            if (!$u['marketing_opt_in']) $page('Already unsubscribed', 'You\'re not getting our emails about pubs, gigs and offers.');
            $page('Unsubscribe', 'Stop getting emails about new pubs, gigs and offers from Craic Online?',
                '<form method="post" action="/api/unsubscribe?u=' . $id . '&amp;s=' . htmlspecialchars($sig) . '"><button class="btn green" type="submit">Unsubscribe</button></form>');

        /* ----- pub owners: how their pub is doing ----- */

        case 'mypub':
            $u = need_user();
            $mine = q("SELECT DISTINCT pub_id FROM claims WHERE user_id = ? AND status = 'approved' AND pub_id IS NOT NULL", [$u['id']])->fetchAll(PDO::FETCH_COLUMN);
            $all = pubs_by_id();
            $list = array_map(fn($id) => ['id' => $id, 'name' => $all[$id]['name'] ?? $id], $mine);
            $pid = (string)($parts[1] ?? ($mine[0] ?? ''));
            if ($pid === '') out(['pubs' => [], 'pub' => null]);
            if (!isset($all[$pid])) fail('Unknown pub.', 404);
            if (!in_array($pid, $mine, true) && !is_admin($u)) fail('Only the pub\'s approved owner or staff can see this.', 403);
            $p = $all[$pid];
            $t = time();
            $since30 = $t - 30 * 86400;
            $since60 = $t - 60 * 86400;
            $pctOf = fn($r) => (int)round(((float)$r['pint'] + $r['atm'] + $r['fs'] + $r['cr']) / 4 * 10);

            $agg = q('SELECT COUNT(*) n, AVG(pint) pint, AVG(atmosphere) atm, AVG(food_staff) fs, AVG(craic) cr FROM ratings WHERE pub_id = ?', [$pid])->fetch();
            $n = (int)$agg['n'];
            // Rank among pubs in the same area that have ratings.
            $region = $p['region'] ?? null;
            $inRegion = [];
            foreach (pub_ids() as $id => $_) if (($all[$id]['region'] ?? null) === $region) $inRegion[$id] = true;
            $scores = [];
            foreach (q('SELECT pub_id, AVG(pint) pint, AVG(atmosphere) atm, AVG(food_staff) fs, AVG(craic) cr FROM ratings GROUP BY pub_id') as $r) {
                if (isset($inRegion[$r['pub_id']])) $scores[$r['pub_id']] = $pctOf($r);
            }
            arsort($scores);
            $rank = $n && isset($scores[$pid]) ? array_search($pid, array_keys($scores), true) + 1 : null;

            $views = [];
            foreach (q('SELECT day, n FROM pub_views WHERE pub_id = ? AND day >= ? ORDER BY day', [$pid, date('Y-m-d', $t - 59 * 86400)]) as $r) $views[$r['day']] = (int)$r['n'];
            $days = [];
            for ($i = 29; $i >= 0; $i--) { $d = date('Y-m-d', $t - $i * 86400); $days[] = ['day' => $d, 'n' => $views[$d] ?? 0]; }
            $prevViews = 0;
            foreach ($views as $d => $v) if ($d < date('Y-m-d', $t - 29 * 86400)) $prevViews += $v;

            $count = fn($sql, $a) => (int)q($sql, $a)->fetchColumn();
            $months = [];
            foreach (q("SELECT strftime('%Y-%m', at, 'unixepoch') m, COUNT(*) n, AVG(pint) pint, AVG(atmosphere) atm, AVG(food_staff) fs, AVG(craic) cr
                        FROM ratings WHERE pub_id = ? AND at >= ? GROUP BY m ORDER BY m", [$pid, strtotime(date('Y-m-01', strtotime('-11 months')))]) as $r) {
                $months[$r['m']] = ['n' => (int)$r['n'], 'pct' => $pctOf($r)];
            }
            $monthList = [];
            for ($i = 11; $i >= 0; $i--) { $m = date('Y-m', strtotime(date('Y-m-01') . " -$i months")); $monthList[] = ['month' => $m] + ($months[$m] ?? ['n' => 0, 'pct' => null]); }

            // Craic Bar reports by night of the week (last 6 months).
            $nights = array_fill(0, 7, ['n' => 0, 'sum' => 0]);
            foreach (q('SELECT night, level FROM craic_votes WHERE pub_id = ? AND night >= ?', [$pid, date('Y-m-d', $t - 182 * 86400)]) as $r) {
                $w = (int)date('N', strtotime($r['night'])) - 1; // 0 = Monday
                $nights[$w]['n']++;
                $nights[$w]['sum'] += (int)$r['level'];
            }

            $reviews = q('SELECT u.name, u.town, u.area, r.pint, r.atmosphere, r.food_staff, r.craic, r.price, r.comment, r.at
                          FROM ratings r JOIN users u ON u.id = r.user_id WHERE r.pub_id = ? ORDER BY r.at DESC LIMIT 30', [$pid])->fetchAll();
            out([
                'pubs' => $list,
                'pub' => ['id' => $pid, 'name' => $p['name'], 'region' => $region, 'town' => $p['town'] ?? ($p['city'] ?? null)],
                'score' => $n ? [
                    'pct' => $pctOf($agg), 'ratings' => $n,
                    'pint' => round((float)$agg['pint'], 1), 'atmosphere' => round((float)$agg['atm'], 1),
                    'foodStaff' => round((float)$agg['fs'], 1), 'craic' => round((float)$agg['cr'], 1),
                    'rank' => $rank, 'rankOf' => count($scores),
                    'areaAvg' => $scores ? (int)round(array_sum($scores) / count($scores)) : null,
                ] : null,
                'food' => pub_food($pid),
                'last30' => [
                    'views' => array_sum(array_column($days, 'n')), 'viewsBefore' => $prevViews,
                    'ratings' => $count('SELECT COUNT(*) FROM ratings WHERE pub_id = ? AND at >= ?', [$pid, $since30]),
                    'ratingsBefore' => $count('SELECT COUNT(*) FROM ratings WHERE pub_id = ? AND at >= ? AND at < ?', [$pid, $since60, $since30]),
                    'visits' => $count('SELECT COUNT(*) FROM visits WHERE pub_id = ? AND at >= ?', [$pid, $since30]),
                    'visitors' => $count('SELECT COUNT(DISTINCT user_id) FROM visits WHERE pub_id = ? AND at >= ?', [$pid, $since30]),
                    'craicReports' => $count('SELECT COUNT(*) FROM craic_votes WHERE pub_id = ? AND at >= ?', [$pid, $since30]),
                ],
                'allTime' => [
                    'visits' => $count('SELECT COUNT(*) FROM visits WHERE pub_id = ?', [$pid]),
                    'visitors' => $count('SELECT COUNT(DISTINCT user_id) FROM visits WHERE pub_id = ?', [$pid]),
                    'photos' => $count('SELECT COUNT(*) FROM photos WHERE pub_id = ?', [$pid]),
                    'upcoming' => $count('SELECT COUNT(*) FROM events WHERE pub_id = ? AND day >= ?', [$pid, date('Y-m-d')]),
                ],
                'views' => $days,
                'months' => $monthList,
                'nights' => array_map(fn($x, $i) => ['day' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][$i], 'reports' => $x['n'], 'avg' => $x['n'] ? round($x['sum'] / $x['n'], 1) : null], $nights, array_keys($nights)),
                'prices' => array_map(fn($r) => ['drink' => $r['drink'], 'price' => round((float)$r['avg'], 2), 'n' => (int)$r['n'], 'at' => (int)$r['at']],
                    q('SELECT drink, AVG(price) avg, COUNT(*) n, MAX(at) at FROM prices WHERE pub_id = ? GROUP BY drink ORDER BY n DESC, drink', [$pid])->fetchAll()),
                'reviews' => array_map(fn($r) => [
                    'name' => explode(' ', trim($r['name']))[0], 'where' => $r['town'] ?: (AREAS[$r['area']] ?? null), 'at' => (int)$r['at'],
                    'pct' => (int)round(($r['pint'] + $r['atmosphere'] + $r['food_staff'] + $r['craic']) * 2.5),
                    'pint' => (int)$r['pint'], 'atmosphere' => (int)$r['atmosphere'], 'foodStaff' => (int)$r['food_staff'], 'craic' => (int)$r['craic'],
                    'price' => $r['price'] !== null ? (float)$r['price'] : null, 'comment' => $r['comment'],
                ], $reviews),
            ]);

        case 'visits':
            // DELETE /api/visits/{id}
            $u = need_user();
            if ($method !== 'DELETE' || !isset($parts[1])) fail('Not found.', 404);
            q('DELETE FROM visits WHERE id = ? AND user_id = ?', [(int)$parts[1], $u['id']]);
            out(['ok' => true]);

        /* ----- pub passport, gigs people are going to, and friends (app/social.php) ----- */

        case 'passport':
            // GET /api/passport : mine.  GET /api/passport/{userId} : a friend's.
            $u = need_user();
            $id = isset($parts[1]) ? (int)$parts[1] : (int)$u['id'];
            if ($id !== (int)$u['id'] && !are_friends((int)$u['id'], $id)) fail('You can only see your friends\' passports.', 403);
            $who = q('SELECT id, name, avatar, town, created_at FROM users WHERE id = ?', [$id])->fetch();
            if (!$who) fail('Not found.', 404);
            out(['user' => friend_card($who) + ['since' => (int)$who['created_at']], 'mine' => $id === (int)$u['id']] + passport($id));

        case 'dashboard':
            out(dashboard(need_user()));

        case 'going':
            // GET /api/going : the gigs I'm going to, and which friends are going to what.
            // POST /api/going {key, going} : say I'm going (or not). key is 'tour:{id}' or 'pub:{eventId}'.
            $u = need_user();
            $uid = (int)$u['id'];
            if ($method === 'GET') {
                $mine = q('SELECT gig_key FROM gig_going WHERE user_id = ? AND day >= ?', [$uid, date('Y-m-d')])->fetchAll(PDO::FETCH_COLUMN);
                $friends = [];
                $ids = friend_ids($uid);
                if ($ids) {
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    foreach (q("SELECT g.gig_key, u.id, u.name FROM gig_going g JOIN users u ON u.id = g.user_id WHERE g.user_id IN ($in) AND g.day >= ?", [...$ids, date('Y-m-d')]) as $r) {
                        $friends[$r['gig_key']][] = ['id' => (int)$r['id'], 'name' => $r['name']];
                    }
                }
                out(['mine' => $mine, 'friends' => (object)$friends]);
            }
            if ($method !== 'POST') fail('Not found.', 404);
            $b = body();
            $key = (string)($b['key'] ?? '');
            if (!preg_match('/^(tour:[A-Za-z0-9_.:-]{1,80}|pub:\d{1,10})$/', $key)) fail('That gig couldn\'t be found.');
            if (empty($b['going'])) {
                q('DELETE FROM gig_going WHERE user_id = ? AND gig_key = ?', [$uid, $key]);
                out(['ok' => true, 'going' => false]);
            }
            if (rate_limited('going:' . $uid, 100, 86400)) fail('That\'s a lot of gigs for one day. Try again tomorrow.', 429);
            $g = gig_lookup($key);
            if (!$g) fail('That gig couldn\'t be found. It may have been taken off.', 404);
            if ($g['day'] < date('Y-m-d', strtotime('-14 days'))) fail('That gig was too long ago to add.');
            q('INSERT OR REPLACE INTO gig_going (user_id, gig_key, title, act, style, kind, venue, city, country, pub_id, day, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$uid, $key, mb_substr((string)$g['title'], 0, 120), $g['act'], $g['style'], $g['kind'], $g['venue'], $g['city'], $g['country'], $g['pub_id'], $g['day'], now()]);
            out(['ok' => true, 'going' => true]);

        case 'friends':
            $u = need_user();
            $uid = (int)$u['id'];
            $sub = $parts[1] ?? '';
            if ($sub === '' && $method === 'GET') {
                // GET /api/friends : my friends, requests both ways, my add-me link, and what friends have been up to
                $code = friend_code($uid);
                $rows = q("SELECT f.*, u.id uid, u.name, u.avatar, u.town FROM friends f JOIN users u ON u.id = CASE WHEN f.from_id = ? THEN f.to_id ELSE f.from_id END
                    WHERE f.from_id = ? OR f.to_id = ? ORDER BY u.name COLLATE NOCASE", [$uid, $uid, $uid])->fetchAll();
                $friends = $incoming = $outgoing = [];
                foreach ($rows as $r) {
                    $card = friend_card(['id' => $r['uid']] + $r);
                    if ($r['status'] === 'accepted') $friends[] = $card + ['since' => (int)($r['decided_at'] ?? $r['created_at'])];
                    elseif ((int)$r['to_id'] === $uid) { if ($r['status'] === 'pending') $incoming[] = $card + ['at' => (int)$r['created_at']]; }
                    // a request they said no to still looks like it's waiting, so they're never told
                    else $outgoing[] = $card + ['at' => (int)$r['created_at']];
                }
                $blocked = array_map('friend_card', q('SELECT u.id, u.name, u.avatar, u.town FROM blocks b JOIN users u ON u.id = b.blocked_id WHERE b.blocker_id = ? ORDER BY u.name COLLATE NOCASE', [$uid])->fetchAll());
                out(['code' => $code, 'link' => rtrim(cfg('base_url'), '/') . '/friends/?add=' . $code,
                    'friends' => $friends, 'incoming' => $incoming, 'outgoing' => $outgoing, 'blocked' => $blocked, 'feed' => friends_feed($uid)]);
            }
            if ($sub === 'code' && $method === 'GET' && isset($parts[2])) {
                // GET /api/friends/code/{code} : whose add-me link this is
                if (rate_limited('friend-code:' . $uid, 60, 3600)) fail('Too many tries. Try again later.', 429);
                $who = q('SELECT id, name, avatar, town FROM users WHERE friend_code = ?', [(string)$parts[2]])->fetch();
                if (!$who) fail('That friend link isn\'t right. Ask them to send it again.', 404);
                out(['user' => friend_card($who), 'self' => (int)$who['id'] === $uid, 'friends' => are_friends($uid, (int)$who['id'])]);
            }
            if ($sub === '' && $method === 'POST') {
                // POST /api/friends {code} or {email} : ask to be friends (only once your email is confirmed)
                $u = need_user(true);
                $b = body();
                if (rate_limited('friend-ask:' . $uid, 30, 86400)) fail('That\'s a lot of friend requests for one day. Try again tomorrow.', 429);
                if (!empty($b['code'])) {
                    $them = q('SELECT * FROM users WHERE friend_code = ?', [(string)$b['code']])->fetch();
                    if (!$them) fail('That friend link isn\'t right. Ask them to send it again.', 404);
                    $result = friend_request($u, $them);
                    out(['ok' => true, 'result' => $result, 'name' => $them['name']]);
                }
                $email = strtolower(trim((string)($b['email'] ?? '')));
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Enter their email address, or send them your link.');
                $them = q('SELECT * FROM users WHERE email = ?', [$email])->fetch();
                // Same answer either way, so this can't be used to find out who has an account.
                if ($them && (int)$them['id'] !== $uid) friend_request($u, $them);
                out(['ok' => true, 'result' => 'asked']);
            }
            if ($sub === 'reset-link' && $method === 'POST') {
                // POST /api/friends/reset-link : a new add-me link; the old one stops working
                $code = reset_friend_code($uid);
                audit('friend-link-reset', $u);
                out(['code' => $code, 'link' => rtrim(cfg('base_url'), '/') . '/friends/?add=' . $code]);
            }
            $other = (int)$sub;
            if ($other && ($parts[2] ?? '') === 'block') {
                // POST /api/friends/{id}/block : stop being friends (or say no) and stop them asking again; DELETE unblocks
                if ($other === $uid || !q('SELECT 1 FROM users WHERE id = ?', [$other])->fetch()) fail('Not found.', 404);
                if ($method === 'DELETE') { q('DELETE FROM blocks WHERE blocker_id = ? AND blocked_id = ?', [$uid, $other]); out(['ok' => true]); }
                if ($method !== 'POST') fail('Use POST.', 405);
                // a request they'd sent stays looking like it's waiting, as with saying no; anything else between us goes
                q("UPDATE friends SET status = 'declined', decided_at = ? WHERE from_id = ? AND to_id = ? AND status IN ('pending', 'declined')", [now(), $other, $uid]);
                q("DELETE FROM friends WHERE ((from_id = ? AND to_id = ?) OR (from_id = ? AND to_id = ?)) AND status <> 'declined'", [$uid, $other, $other, $uid]);
                q('DELETE FROM friends WHERE from_id = ? AND to_id = ?', [$uid, $other]);
                q('INSERT OR REPLACE INTO blocks (blocker_id, blocked_id, at) VALUES (?, ?, ?)', [$uid, $other, now()]);
                audit('user-blocked', $u, null, ['blocked' => $other]);
                out(['ok' => true]);
            }
            if ($other && $method === 'POST' && ($parts[2] ?? '') === 'accept') {
                $n = q("UPDATE friends SET status = 'accepted', decided_at = ? WHERE from_id = ? AND to_id = ? AND status = 'pending'", [now(), $other, $uid])->rowCount();
                if (!$n) fail('That friend request has gone.', 404);
                out(['ok' => true]);
            }
            if ($other && $method === 'DELETE') {
                // DELETE /api/friends/{id} : say no to a request, cancel mine, or stop being friends.
                // Saying no is remembered (quietly), so they can't keep asking.
                $n = q("UPDATE friends SET status = 'declined', decided_at = ? WHERE from_id = ? AND to_id = ? AND status = 'pending'", [now(), $other, $uid])->rowCount();
                if (!$n) q('DELETE FROM friends WHERE (from_id = ? AND to_id = ?) OR (from_id = ? AND to_id = ?)', [$uid, $other, $other, $uid]);
                out(['ok' => true]);
            }
            fail('Not found.', 404);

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
