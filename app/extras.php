<?php
declare(strict_types=1);

// "Is this right?" reports, weekly nights (trad sessions, quizzes), the sport a pub shows, the pint price league
// and pub crawls. Used by public/api/index.php, after its helpers are defined.

const FLAG_REASONS = ['closed' => 'Closed down', 'not-irish' => 'Not an Irish pub', 'wrong' => 'Something else is wrong'];
const FLAGS_TO_HIDE = 3;
const SPORTS = [
    'gaa' => 'GAA', 'rugby' => 'Rugby', 'football' => 'Football', 'racing' => 'Horse racing', 'golf' => 'Golf',
    'boxing' => 'Boxing and UFC', 'darts' => 'Darts', 'snooker' => 'Snooker', 'cricket' => 'Cricket',
    'f1' => 'Formula 1', 'nfl' => 'American football', 'any' => 'Live sport',
];
const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
// A weekly night drops off if nobody has said it's still on for this long.
const REGULAR_FRESH_DAYS = 180;
const GONE_TO_REMOVE = 3;

/* ---------- "Is this right?" ---------- */

/** Pubs off the public map and lists: [pubId => 'hidden' | 'removed']. */
function hidden_pubs(): array
{
    static $h = null;
    if ($h === null) $h = q("SELECT pub_id, status FROM pub_status WHERE status IN ('hidden', 'removed')")->fetchAll(PDO::FETCH_KEY_PAIR);
    return $h;
}

/** Reports since an admin last checked the pub (only closed / not Irish count towards hiding it). */
function pub_flag_count(string $pid): int
{
    $since = (int)(q("SELECT at FROM pub_status WHERE pub_id = ? AND status = 'kept'", [$pid])->fetchColumn() ?: 0);
    $reasons = is_honorary($pid) ? "'closed'" : "'closed', 'not-irish'";
    return (int)q("SELECT COUNT(*) FROM pub_flags WHERE pub_id = ? AND reason IN ($reasons) AND at > ?", [$pid, $since])->fetchColumn();
}

function flag_pub(array $u, string $pid, array $b): array
{
    $reason = $b['reason'] ?? null;
    if ($reason === null || $reason === '') {
        q('DELETE FROM pub_flags WHERE pub_id = ? AND user_id = ?', [$pid, $u['id']]);
        return ['ok' => true, 'flag' => null];
    }
    if (!isset(FLAG_REASONS[$reason])) fail('Pick what\'s wrong.');
    if ($reason === 'not-irish' && is_honorary($pid)) fail('We know. It may as well be.');
    $note = clean_text($b['note'] ?? '', 300, 'note');
    if ($reason === 'wrong' && !$note) fail('Say what\'s wrong, so it can be fixed.');
    if (rate_limited('flag:' . $u['id'], 20, 86400)) fail('That\'s a lot of reports for one day. Try again tomorrow.', 429);
    q('INSERT OR REPLACE INTO pub_flags (pub_id, user_id, reason, note, at) VALUES (?, ?, ?, ?, ?)', [$pid, $u['id'], $reason, $note, now()]);
    audit('pub-reported', $u, $pid, ['reason' => $reason]);

    $name = pubs_by_id()[$pid]['name'] ?? $pid;
    $status = q('SELECT status FROM pub_status WHERE pub_id = ?', [$pid])->fetchColumn() ?: null;
    $owned = (bool)q("SELECT 1 FROM claims WHERE pub_id = ? AND status = 'approved'", [$pid])->fetch();
    // Enough people agree: take it off the map until an admin looks. A pub with an approved owner is only ever
    // taken off by an admin.
    if (!$owned && !in_array($status, ['hidden', 'removed'], true) && pub_flag_count($pid) >= FLAGS_TO_HIDE) {
        q('INSERT OR REPLACE INTO pub_status (pub_id, status, reason, by_id, at) VALUES (?, \'hidden\', ?, NULL, ?)', [$pid, $reason, now()]);
        audit('pub-hidden', null, $pid, ['reports' => FLAGS_TO_HIDE]);
        if (mail_ready()) {
            $url = rtrim((string)cfg('base_url'), '/') . '/admin/#reports';
            send_mail(cfg('support_email'), "Taken off the map: $name", "$name ($pid) has been reported as closed or not Irish by " . FLAGS_TO_HIDE . " people, so it's off the map until you check it.\n\nKeep it or remove it: $url\n",
                email_html("Taken off the map: $name", "$name has been reported as closed or not Irish by " . FLAGS_TO_HIDE . " people, so it's off the map until you check it.", 'Check it', $url));
        }
    } elseif ($reason === 'wrong' && mail_ready() && !rate_limited('flagmail:' . $pid, 3, 86400)) {
        $url = rtrim((string)cfg('base_url'), '/') . '/admin/#reports';
        send_mail(cfg('support_email'), "Something's wrong with $name", "Someone says something's wrong with $name ($pid):\n\n$note\n\nSee the reports: $url\n",
            email_html("Something's wrong with $name", "Someone says: $note", 'See the reports', $url));
    }
    return ['ok' => true, 'flag' => $reason];
}

/** For the admin page: every pub with reports since it was last checked, or waiting for a decision. */
function admin_flags(): array
{
    $by = pubs_by_id();
    $out = [];
    $rows = q("SELECT f.pub_id, f.reason, f.note, f.at, u.name, u.email FROM pub_flags f JOIN users u ON u.id = f.user_id
               LEFT JOIN pub_status s ON s.pub_id = f.pub_id
               WHERE s.status IS NULL OR s.status = 'hidden' OR (s.status = 'kept' AND f.at > s.at)
               ORDER BY f.at DESC LIMIT 1000")->fetchAll();
    foreach ($rows as $r) {
        $pid = $r['pub_id'];
        $out[$pid] ??= ['pubId' => $pid, 'name' => $by[$pid]['name'] ?? $pid, 'town' => $by[$pid]['town'] ?? null, 'region' => $by[$pid]['region'] ?? null,
            'status' => null, 'reports' => []];
        $out[$pid]['reports'][] = ['reason' => FLAG_REASONS[$r['reason']] ?? $r['reason'], 'note' => $r['note'], 'at' => (int)$r['at'], 'name' => $r['name'], 'email' => $r['email']];
    }
    foreach (q("SELECT pub_id, status, at FROM pub_status WHERE status IN ('hidden', 'removed')")->fetchAll() as $s) {
        $pid = $s['pub_id'];
        $out[$pid] ??= ['pubId' => $pid, 'name' => $by[$pid]['name'] ?? $pid, 'town' => $by[$pid]['town'] ?? null, 'region' => $by[$pid]['region'] ?? null, 'reports' => []];
        $out[$pid]['status'] = $s['status'];
    }
    $list = array_values($out);
    // waiting for a decision first, then the most reported
    usort($list, fn($a, $b) => [($b['status'] === 'hidden'), count($b['reports'])] <=> [($a['status'] === 'hidden'), count($a['reports'])]);
    return $list;
}

function admin_flag_decide(array $u, array $b): void
{
    $pid = (string)($b['pubId'] ?? '');
    check_pub($pid);
    $action = (string)($b['action'] ?? '');
    if ($action === 'keep') {
        q('INSERT OR REPLACE INTO pub_status (pub_id, status, reason, by_id, at) VALUES (?, \'kept\', NULL, ?, ?)', [$pid, $u['id'], now()]);
    } elseif ($action === 'remove') {
        q('INSERT OR REPLACE INTO pub_status (pub_id, status, reason, by_id, at) VALUES (?, \'removed\', ?, ?, ?)', [$pid, clean_text($b['reason'] ?? '', 100, 'reason'), $u['id'], now()]);
    } elseif ($action === 'restore') {
        q('DELETE FROM pub_status WHERE pub_id = ?', [$pid]);
        q('DELETE FROM pub_flags WHERE pub_id = ?', [$pid]);
    } else {
        fail('Keep, remove or restore.');
    }
    audit('pub-' . $action, $u, $pid);
}

/* ---------- Weekly nights ---------- */

function regular_out(array $r, int $uid): array
{
    return [
        'id' => (int)$r['id'], 'pubId' => $r['pub_id'], 'kind' => $r['kind'], 'title' => $r['title'], 'dow' => (int)$r['dow'],
        'day' => DAYS[(int)$r['dow']] ?? '', 'time' => $r['time'], 'details' => $r['details'], 'checked' => (int)$r['checked_at'],
        'fromPub' => is_owner((int)$r['user_id'], $r['pub_id']),
        'canDelete' => $uid && ((int)$r['user_id'] === $uid || can_manage($uid, $r['pub_id'])),
    ];
}

function fresh_since(): int
{
    return now() - REGULAR_FRESH_DAYS * 86400;
}

function pub_regulars(string $pid, int $uid): array
{
    $rows = q('SELECT * FROM regulars WHERE pub_id = ? AND checked_at >= ? ORDER BY dow, time IS NULL, time', [$pid, fresh_since()])->fetchAll();
    return array_map(fn($r) => regular_out($r, $uid), $rows);
}

function add_regular(array $u, string $pid, array $b): array
{
    $kind = (string)($b['kind'] ?? '');
    if (!isset(EVENT_KINDS[$kind])) fail('Pick what kind of night it is.');
    $dow = $b['dow'] ?? null;
    if (!is_numeric($dow) || (int)$dow < 0 || (int)$dow > 6) fail('Pick the day of the week.');
    $time = trim((string)($b['time'] ?? ''));
    if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) fail('The time doesn\'t look right.');
    $title = clean_text($b['title'] ?? '', 80, 'name') ?? EVENT_KINDS[$kind];
    $details = clean_text($b['details'] ?? '', 300, 'details');
    if (rate_limited('regular:' . $u['id'], 20, 86400)) fail('That\'s a lot for one day. Try again tomorrow.', 429);
    if (q('SELECT 1 FROM regulars WHERE pub_id = ? AND kind = ? AND dow = ? AND checked_at >= ?', [$pid, $kind, (int)$dow, fresh_since()])->fetch()) {
        fail('That\'s already listed for that day. Tap "Still on" on it instead.');
    }
    q('INSERT INTO regulars (pub_id, user_id, kind, title, dow, time, details, created_at, checked_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$pid, $u['id'], $kind, $title, (int)$dow, $time ?: null, $details, now(), now()]);
    audit('regular-added', $u, $pid, ['kind' => $kind, 'dow' => (int)$dow]);
    return ['ok' => true];
}

/** POST /api/regulars/{id}/still, /api/regulars/{id}/gone, DELETE /api/regulars/{id} */
function regular_action(string $method, array $parts): void
{
    $u = need_user(true);
    $uid = (int)$u['id'];
    $r = q('SELECT * FROM regulars WHERE id = ?', [(int)($parts[1] ?? 0)])->fetch();
    if (!$r) fail('Not found.', 404);
    $act = $parts[2] ?? '';
    if ($method === 'DELETE' || ($act === 'gone' && ((int)$r['user_id'] === $uid || can_manage($uid, $r['pub_id'])))) {
        if ((int)$r['user_id'] !== $uid && !can_manage($uid, $r['pub_id'])) fail('Only the person who added it, or the pub, can delete it.', 403);
        q('DELETE FROM regulars WHERE id = ?', [$r['id']]);
        audit('regular-deleted', $u, $r['pub_id'], ['kind' => $r['kind'], 'dow' => (int)$r['dow']]);
        out(['ok' => true, 'removed' => true]);
    }
    if ($method !== 'POST') fail('Use POST.', 405);
    if (rate_limited('regcheck:' . $uid, 60, 86400)) fail('That\'s a lot for one day. Try again tomorrow.', 429);
    if ($act === 'still') {
        q('UPDATE regulars SET checked_at = ? WHERE id = ?', [now(), $r['id']]);
        q('DELETE FROM regular_gone WHERE regular_id = ?', [$r['id']]);
        out(['ok' => true]);
    }
    if ($act === 'gone') {
        q('INSERT OR REPLACE INTO regular_gone (regular_id, user_id, at) VALUES (?, ?, ?)', [$r['id'], $uid, now()]);
        $n = (int)q('SELECT COUNT(*) FROM regular_gone WHERE regular_id = ? AND at > ?', [$r['id'], (int)$r['checked_at']])->fetchColumn();
        if ($n >= GONE_TO_REMOVE) {
            q('DELETE FROM regulars WHERE id = ?', [$r['id']]);
            audit('regular-gone', null, $r['pub_id'], ['kind' => $r['kind'], 'dow' => (int)$r['dow'], 'votes' => $n]);
            out(['ok' => true, 'removed' => true]);
        }
        out(['ok' => true, 'removed' => false]);
    }
    fail('Not found.', 404);
}

/** GET /api/sessions?kind=trad : every weekly night of that kind, anywhere (the page filters by area). */
function all_regulars(string $kind): array
{
    if (!isset(EVENT_KINDS[$kind])) fail('Unknown kind.');
    $hidden = hidden_pubs();
    $rows = q('SELECT * FROM regulars WHERE kind = ? AND checked_at >= ? ORDER BY dow, time IS NULL, time', [$kind, fresh_since()])->fetchAll();
    return array_values(array_map(fn($r) => regular_out($r, 0), array_filter($rows, fn($r) => !isset($hidden[$r['pub_id']]))));
}

/* ---------- Sport on TV ---------- */

/** Each with where it was found ('from' and 'url') when it came from the pub's website and nobody has said it here. */
function pub_sports(string $pid, int $uid): array
{
    $said = q('SELECT sport, user_id FROM pub_sports WHERE pub_id = ?', [$pid])->fetchAll();
    $site = array_column(site_facts('sport', $pid), null, 'value');
    $out = [];
    foreach ($said as $r) $out[$r['sport']] = ['sport' => $r['sport'], 'label' => SPORTS[$r['sport']] ?? $r['sport'], 'canRemove' => $uid && ((int)$r['user_id'] === $uid || can_manage($uid, $pid))];
    foreach ($site as $k => $r) $out[$k] ??= ['sport' => $k, 'label' => SPORTS[$k] ?? $k, 'canRemove' => $uid && can_manage($uid, $pid), 'from' => site_name($r['url']), 'url' => $r['url']];
    if (count($out) > 1) unset($out['any']); // "Live sport" says nothing once we know which
    ksort($out);
    return array_values($out);
}

/** The sports of every pub that shows any: [pub id => [sport, ...]]. */
function all_sports(): array
{
    $out = [];
    foreach ([...q('SELECT pub_id, sport FROM pub_sports')->fetchAll(), ...site_facts('sport')] as $r) $out[$r['pub_id']][$r['sport'] ?? $r['value']] = 1;
    foreach ($out as &$s) {
        if (count($s) > 1) unset($s['any']);
        ksort($s);
        $s = array_keys($s);
    }
    return $out;
}

function set_sport(array $u, string $pid, array $b): array
{
    $sport = (string)($b['sport'] ?? '');
    if (!isset(SPORTS[$sport])) fail('Pick a sport from the list.');
    if (!empty($b['remove'])) {
        $row = q('SELECT user_id FROM pub_sports WHERE pub_id = ? AND sport = ?', [$pid, $sport])->fetch();
        if (can_manage((int)$u['id'], $pid)) q("UPDATE pub_site_facts SET off = 1 WHERE pub_id = ? AND what = 'sport' AND value = ?", [$pid, $sport]);
        if ($row && (int)$row['user_id'] !== (int)$u['id'] && !can_manage((int)$u['id'], $pid)) fail('Only the person who added it, or the pub, can take it off.', 403);
        q('DELETE FROM pub_sports WHERE pub_id = ? AND sport = ?', [$pid, $sport]);
        return ['ok' => true];
    }
    if (rate_limited('sport:' . $u['id'], 60, 86400)) fail('That\'s a lot for one day. Try again tomorrow.', 429);
    q('INSERT OR IGNORE INTO pub_sports (pub_id, sport, user_id, at) VALUES (?, ?, ?, ?)', [$pid, $sport, $u['id'], now()]);
    return ['ok' => true];
}

/* ---------- Food ---------- */

/** {serves, note, fromPub, at} or null when nobody has said. When only the pub's website says so, also {from, url}. */
function pub_food(string $pid): ?array
{
    $r = q('SELECT * FROM pub_food WHERE pub_id = ?', [$pid])->fetch();
    if ($r) return ['serves' => (bool)$r['serves'], 'note' => $r['note'], 'fromPub' => (bool)$r['by_pub'], 'at' => (int)$r['at']];
    $f = site_facts('food', $pid)[0] ?? null;
    return $f ? ['serves' => true, 'note' => null, 'fromPub' => false, 'at' => (int)$f['at'], 'from' => site_name($f['url']), 'url' => $f['url'], 'line' => $f['line']] : null;
}

/** POST /api/pubs/{id}/food {serves: true|false|null, note}. What the pub says stands; only the pub (or admin) can change that. */
function set_food(array $u, string $pid, array $b): array
{
    $pub = is_owner((int)$u['id'], $pid);
    $was = q('SELECT * FROM pub_food WHERE pub_id = ?', [$pid])->fetch();
    if ($was && $was['by_pub'] && !can_manage((int)$u['id'], $pid)) fail('The pub set this themselves, so only they can change it.', 403);
    if (rate_limited('food:' . $u['id'], 60, 86400)) fail('That\'s a lot for one day. Try again tomorrow.', 429);
    $serves = $b['serves'] ?? null;
    if ($serves === null) {
        q('DELETE FROM pub_food WHERE pub_id = ?', [$pid]);
        if (can_manage((int)$u['id'], $pid)) q("UPDATE pub_site_facts SET off = 1 WHERE pub_id = ? AND what = 'food'", [$pid]);
    } else {
        $note = trim(preg_replace('/\s+/', ' ', (string)($b['note'] ?? '')));
        if (mb_strlen($note) > 120) fail('Keep the food note under 120 characters.');
        q('INSERT OR REPLACE INTO pub_food (pub_id, serves, note, by_pub, user_id, at) VALUES (?, ?, ?, ?, ?, ?)', [$pid, $serves ? 1 : 0, $serves && $note !== '' ? $note : null, $pub ? 1 : 0, $u['id'], now()]);
    }
    return ['ok' => true, 'food' => pub_food($pid)];
}

/** GET /api/match : where's the match on? Pubs by sport, match nights coming up, and weekly sport nights. */
function match_on(): array
{
    $hidden = hidden_pubs();
    $pubs = array_diff_key(all_sports(), $hidden);
    $events = q(EVENT_SELECT . " WHERE e.kind = 'sport' AND e.day >= ? AND e.day <= ? ORDER BY e.day, e.time IS NULL, e.time LIMIT 400",
        [date('Y-m-d'), date('Y-m-d', strtotime('+90 days'))])->fetchAll();
    return [
        'sports' => SPORTS,
        'pubs' => (object)$pubs,
        'events' => array_values(array_map(fn($e) => event_out($e, 0), array_filter($events, fn($e) => !isset($hidden[$e['pub_id']])))),
        'weekly' => all_regulars('sport'),
        'today' => date('Y-m-d'),
    ];
}

/* ---------- Pint price league ---------- */

/** GET /api/league?drink=Guinness : the average price of a pint of it in each pub (the page groups by area and town). */
function league(string $drink): array
{
    $hidden = hidden_pubs();
    $by = pubs_by_id();
    $drinks = array_map(fn($r) => ['drink' => $r['drink'], 'pubs' => (int)$r['n']],
        q('SELECT drink, COUNT(DISTINCT pub_id) n FROM prices GROUP BY drink ORDER BY n DESC, drink')->fetchAll());
    if ($drink === '') $drink = $drinks[0]['drink'] ?? 'Guinness';
    $pubs = [];
    foreach (q('SELECT pub_id, AVG(price) avg, COUNT(*) n, MAX(at) at FROM prices WHERE drink = ? GROUP BY pub_id', [$drink]) as $r) {
        if (isset($hidden[$r['pub_id']]) || !isset($by[$r['pub_id']])) continue;
        $pubs[] = ['pubId' => $r['pub_id'], 'price' => round((float)$r['avg'], 2), 'n' => (int)$r['n'], 'at' => (int)$r['at']];
    }
    usort($pubs, fn($a, $b) => $a['price'] <=> $b['price']);
    return ['drink' => $drink, 'drinks' => $drinks, 'pubs' => $pubs];
}

/* ---------- Pub crawls ---------- */

const CRAWL_MAX = 15;

function crawl_out(array $c, int $uid): array
{
    $owner = q('SELECT id, name, avatar FROM users WHERE id = ?', [$c['user_id']])->fetch();
    return [
        'code' => $c['code'], 'name' => $c['name'], 'day' => $c['day'], 'pubs' => json_decode($c['pubs'], true) ?: [],
        'by' => $owner ? ['id' => (int)$owner['id'], 'name' => $owner['name'], 'avatar' => avatar_url($owner['avatar'])] : null,
        'mine' => $uid === (int)$c['user_id'], 'updated' => (int)$c['updated_at'],
        'link' => rtrim((string)cfg('base_url'), '/') . '/crawl/?c=' . $c['code'],
    ];
}

function crawl_input(array $b): array
{
    $name = clean_text($b['name'] ?? '', 60, 'name') ?? 'Pub crawl';
    $day = (string)($b['day'] ?? '');
    if ($day !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) fail('Pick a date.');
    $ids = array_values(array_unique(array_map('strval', is_array($b['pubs'] ?? null) ? $b['pubs'] : [])));
    if (count($ids) < 2) fail('Pick at least two pubs.');
    if (count($ids) > CRAWL_MAX) fail('That\'s more than ' . CRAWL_MAX . ' pubs. Nobody\'s making it to the end of that.');
    foreach ($ids as $id) check_pub($id);
    return [$name, $day ?: null, json_encode($ids)];
}

/** /api/crawls : GET mine, POST new, GET/POST/DELETE /{code} */
function crawls_route(string $method, array $parts): void
{
    $u = current_user();
    $uid = $u ? (int)$u['id'] : 0;
    $code = (string)($parts[1] ?? '');
    if ($code === '') {
        if ($method === 'GET') {
            $u = need_user();
            out(['crawls' => array_map(fn($c) => crawl_out($c, $uid), q('SELECT * FROM crawls WHERE user_id = ? ORDER BY updated_at DESC LIMIT 50', [$uid])->fetchAll())]);
        }
        if ($method !== 'POST') fail('Use POST.', 405);
        $u = need_user();
        if (rate_limited('crawl:' . $uid, 30, 86400)) fail('That\'s a lot of crawls for one day. Try again tomorrow.', 429);
        [$name, $day, $pubs] = crawl_input(body());
        $code = bin2hex(random_bytes(5));
        q('INSERT INTO crawls (code, user_id, name, day, pubs, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$code, $uid, $name, $day, $pubs, now(), now()]);
        out(['crawl' => crawl_out(q('SELECT * FROM crawls WHERE code = ?', [$code])->fetch(), $uid)]);
    }
    if (!preg_match('/^[a-f0-9]{10}$/', $code)) fail('Not found.', 404);
    $c = q('SELECT * FROM crawls WHERE code = ?', [$code])->fetch();
    if (!$c) fail('That crawl isn\'t there any more.', 404);
    if ($method === 'GET') out(['crawl' => crawl_out($c, $uid)]);
    if (!$uid || (int)$c['user_id'] !== $uid) fail('Only the person who planned it can change it.', 403);
    if ($method === 'DELETE') { q('DELETE FROM crawls WHERE id = ?', [$c['id']]); out(['ok' => true]); }
    if ($method !== 'POST') fail('Use POST.', 405);
    [$name, $day, $pubs] = crawl_input(body());
    q('UPDATE crawls SET name = ?, day = ?, pubs = ?, updated_at = ? WHERE id = ?', [$name, $day, $pubs, now(), $c['id']]);
    out(['crawl' => crawl_out(q('SELECT * FROM crawls WHERE id = ?', [$c['id']])->fetch(), $uid)]);
}

/* ---------- Pub page and map summary extras ---------- */

function pub_extras(string $pid, int $uid): array
{
    $status = q('SELECT status FROM pub_status WHERE pub_id = ?', [$pid])->fetchColumn() ?: null;
    return [
        'regulars' => pub_regulars($pid, $uid),
        'sports' => pub_sports($pid, $uid),
        'food' => pub_food($pid),
        'about' => pub_about($pid, can_manage($uid, $pid)),
        'status' => in_array($status, ['hidden', 'removed'], true) ? $status : null,
        'myFlag' => $uid ? (q('SELECT reason FROM pub_flags WHERE pub_id = ? AND user_id = ?', [$pid, $uid])->fetchColumn() ?: null) : null,
        'site' => ($site = q('SELECT * FROM pub_sites WHERE pub_id = ?', [$pid])->fetch()) && site_visible($site) ? site_url($site['slug']) : null,
    ];
}

/** Adds weekly nights and sport to the map's summary of every pub. */
function summary_extras(array &$res): void
{
    foreach (all_sports() as $pid => $s) $res[$pid]['sports'] = $s;
    foreach (site_facts('food') as $r) $res[$r['pub_id']]['food'] = true;
    // What someone said here beats what the website said.
    foreach (q('SELECT pub_id, serves FROM pub_food') as $r) {
        if ($r['serves']) $res[$r['pub_id']]['food'] = true;
        else unset($res[$r['pub_id']]['food']);
    }
    foreach (q('SELECT pub_id, kind, dow FROM regulars WHERE checked_at >= ? ORDER BY dow', [fresh_since()]) as $r) {
        $res[$r['pub_id']]['weekly'][] = [$r['kind'], (int)$r['dow']];
    }
}
