<?php
declare(strict_types=1);

// Analytics: our own page counter, with no cookies and nothing sent to anyone else.
// - No IP address is stored. Each visitor gets a scrambled code made with a random "salt" that is
//   thrown away every day, so the same person can't be followed from one day to the next, and the
//   code can't be turned back into an IP address, even by us.
// - Browsers set to "don't track me" (Global Privacy Control or Do Not Track) aren't counted.
// - Bots and admins aren't counted. Rows older than 400 days are deleted.

const PV_KEEP_DAYS = 400;

/** Today's salt: a new random one each day; yesterday's is overwritten and gone for good. */
function pv_salt(string $day): string
{
    $s = setting('pv_salt');
    if (is_array($s) && ($s['day'] ?? '') === $day && !empty($s['salt'])) return $s['salt'];
    $salt = bin2hex(random_bytes(32));
    set_setting('pv_salt', ['day' => $day, 'salt' => $salt]);
    return $salt;
}

function pv_is_bot(string $ua): bool
{
    return $ua === '' || (bool)preg_match('/bot|crawl|spider|slurp|preview|headless|lighthouse|pingdom|monitor|curl|wget|python|httpclient|okhttp|java\/|go-http|facebookexternalhit|whatsapp|embedly|discord|telegram/i', $ua);
}

/** POST /api/hit: one page view. Always answers 204, so it never tells anyone anything. */
function pv_hit(): never
{
    $done = function (): never { http_response_code(204); exit; };
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400);
    if (pv_is_bot($ua) || ($_SERVER['HTTP_SEC_GPC'] ?? '') === '1' || ($_SERVER['HTTP_DNT'] ?? '') === '1') $done();
    if (strlen((string)file_get_contents('php://input')) > 2000) $done();
    $u = current_user();
    if ($u && is_admin($u)) $done();
    $b = body();

    $path = strtolower((string)($b['p'] ?? ''));
    if (!preg_match('#^/[a-z0-9/_.-]{0,120}$#', $path) || str_contains($path, '..')) $done();
    if (preg_match('#^/(api|admin|setup-|pay/|site-editor)#', $path)) $done();
    if (!str_ends_with($path, '/') && !str_contains(basename($path), '.') && preg_match('#^/(track|live|news|prices|crawl|passport|friends|account|my-pub|privacy|for-pubs|craic-gaa-27)(/|$)#', $path)) $path .= '/';
    $path = preg_replace('#/index\.html$#', '/', $path);

    // Where they came from: just the website's name, and only if it's another site.
    $ref = strtolower((string)parse_url((string)($b['r'] ?? ''), PHP_URL_HOST));
    $ref = preg_replace('/^(www\.|m\.|l\.|lm\.)/', '', $ref);
    $own = strtolower((string)parse_url((string)cfg('base_url'), PHP_URL_HOST));
    if (!preg_match('/^[a-z0-9.-]{3,80}$/', $ref) || $ref === $own || $ref === 'www.' . $own) $ref = '';
    if (preg_match('/(^|\.)google\./', $ref)) $ref = 'google';
    if (preg_match('/(^|\.)bing\.com$/', $ref)) $ref = 'bing';
    if (preg_match('/(^|\.)(facebook\.com|fb\.me)$/', $ref)) $ref = 'facebook';
    if (preg_match('/(^|\.)(t\.co|x\.com|twitter\.com)$/', $ref)) $ref = 'x (twitter)';
    if (preg_match('/(^|\.)instagram\.com$/', $ref)) $ref = 'instagram';
    if (preg_match('/android-app|(^|\.)whatsapp\./', $ref)) $ref = 'whatsapp';

    $src = strtolower((string)($b['s'] ?? ''));
    if (!preg_match('/^[a-z0-9_.-]{1,40}$/', $src)) $src = '';
    $w = (int)($b['w'] ?? 0);
    $device = $w <= 0 ? '' : ($w < 700 ? 'phone' : ($w < 1100 ? 'tablet' : 'computer'));
    $tz = (string)($b['tz'] ?? '');
    if (!preg_match('#^[A-Za-z_]+(/[A-Za-z0-9_+-]+){0,2}$#', $tz) || strlen($tz) > 40) $tz = '';

    $day = date('Y-m-d');
    $vh = substr(hash_hmac('sha256', client_ip() . '|' . $ua, pv_salt($day)), 0, 16);
    if (rate_limited('pv:' . $vh, 240, 3600)) $done();
    q('INSERT INTO page_views (at, day, path, ref, src, device, tz, vh) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [now(), $day, $path, $ref, $src, $device, $tz, $vh]);
    if (random_int(1, 300) === 1) q('DELETE FROM page_views WHERE at < ?', [now() - PV_KEEP_DAYS * 86400]);
    $done();
}

/** Turns a time zone like Europe/Dublin into a readable place: "Dublin (Europe)". */
function pv_place(string $tz): string
{
    if ($tz === '') return 'Not known';
    $p = explode('/', $tz);
    return str_replace('_', ' ', end($p)) . (count($p) > 1 ? ' (' . str_replace('_', ' ', $p[0]) . ')' : '');
}

/** Admin -> Analytics: GET admin/analytics?days=7|30|90|365 */
function admin_analytics(): never
{
    $days = (int)($_GET['days'] ?? 30);
    if (!in_array($days, [1, 7, 30, 90, 365], true)) $days = 30;
    $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $prevFrom = date('Y-m-d', strtotime('-' . (2 * $days - 1) . ' days'));
    $tot = fn(string $a, string $b) => q('SELECT COUNT(*) v, (SELECT COALESCE(SUM(n), 0) FROM (SELECT COUNT(DISTINCT vh) n FROM page_views WHERE day >= ? AND day < ? GROUP BY day)) p FROM page_views WHERE day >= ? AND day < ?', [$a, $b, $a, $b])->fetch();
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $now = $tot($from, $tomorrow);
    $prev = $tot($prevFrom, $from);

    $series = [];
    foreach (q('SELECT day, COUNT(*) v, COUNT(DISTINCT vh) p FROM page_views WHERE day >= ? GROUP BY day', [$from]) as $r) $series[$r['day']] = [(int)$r['v'], (int)$r['p']];
    $daily = [];
    for ($t = strtotime($from); ($d = date('Y-m-d', $t)) < $tomorrow; $t = strtotime('+1 day', $t)) $daily[] = ['day' => $d, 'views' => $series[$d][0] ?? 0, 'people' => $series[$d][1] ?? 0];

    $top = function (string $col, int $limit = 10) use ($from): array {
        return array_map(fn($r) => ['name' => $r['k'], 'views' => (int)$r['v'], 'people' => (int)$r['p']],
            q("SELECT $col k, COUNT(*) v, COUNT(DISTINCT day || vh) p FROM page_views WHERE day >= ? AND $col <> '' GROUP BY $col ORDER BY p DESC, v DESC LIMIT $limit", [$from])->fetchAll());
    };
    $pages = $top('path', 15);
    // Name the pub websites, so "/murphys-manchester" reads as the pub.
    $slugs = [];
    foreach (q("SELECT slug FROM pub_sites") as $s) $slugs['/' . $s['slug']] = true;
    foreach ($pages as &$p) $p['site'] = isset($slugs[rtrim($p['name'], '/')]);
    unset($p);
    $places = [];
    foreach ($top('tz', 40) as $r) {
        $k = pv_place($r['name']);
        $places[$k] = ['name' => $k, 'views' => ($places[$k]['views'] ?? 0) + $r['views'], 'people' => ($places[$k]['people'] ?? 0) + $r['people']];
    }
    usort($places, fn($a, $b) => $b['people'] <=> $a['people']);
    $direct = (int)q("SELECT COUNT(DISTINCT day || vh) FROM page_views WHERE day >= ? AND ref = '' AND src = ''", [$from])->fetchColumn();

    out([
        'days' => $days,
        'totals' => ['views' => (int)$now['v'], 'people' => (int)$now['p'], 'prevViews' => (int)$prev['v'], 'prevPeople' => (int)$prev['p'],
            'live' => (int)q('SELECT COUNT(DISTINCT vh) FROM page_views WHERE at >= ?', [now() - 300])->fetchColumn()],
        'daily' => $daily,
        'pages' => $pages,
        'referrers' => $top('ref'),
        'sources' => $top('src'),
        'direct' => $direct,
        'devices' => $top('device', 3),
        'places' => array_slice(array_values($places), 0, 10),
        'since' => q('SELECT MIN(day) FROM page_views')->fetchColumn() ?: null,
        'keepDays' => PV_KEEP_DAYS,
    ]);
}
