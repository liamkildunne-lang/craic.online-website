<?php
declare(strict_types=1);

// The pub passport (stamps for pubs, countries and gigs, and badges) and friends. Used by public/api/index.php.
// Friends see each other's passports, recent pub visits (pub and day, never the note) and gigs they're going to;
// nobody else does.

const HOME_COUNTRY = [
    'dublin' => 'Ireland', 'leinster' => 'Ireland', 'munster' => 'Ireland', 'connacht' => 'Ireland', 'ulster' => 'Ireland',
    'antrim' => 'Northern Ireland', 'ni' => 'Northern Ireland', 'scotland' => 'Scotland', 'wales' => 'Wales',
];
const PROVINCE = [
    'dublin' => 'Leinster', 'leinster' => 'Leinster', 'munster' => 'Munster', 'connacht' => 'Connacht',
    'ulster' => 'Ulster', 'antrim' => 'Ulster', 'ni' => 'Ulster',
];

/** The areas outside Britain and Ireland (public/track/countries.json), by key. */
function abroad_areas(): array
{
    static $by = null;
    if ($by === null) {
        $by = [];
        foreach (json_decode((string)@file_get_contents(__DIR__ . '/../public/track/countries.json'), true) ?: [] as $c) $by[$c['key']] = $c;
    }
    return $by;
}

/** [country, continent] for a pub's area, or [null, null] if we can't tell. */
function area_country(string $region): array
{
    if (isset(HOME_COUNTRY[$region])) return [HOME_COUNTRY[$region], 'Europe'];
    $a = abroad_areas()[$region] ?? null;
    if ($a) return [$a['country'] ?? $a['label'], $a['continent'] ?? null];
    if ($region === '' || $region === 'elsewhere') return [null, null];
    return ['England', 'Europe']; // the rest of the home areas
}

/** Every badge: [id, name, how you get it, the stat it counts, how many]. */
const BADGES = [
    ['first', 'First pint', 'Log a visit to an Irish pub', 'pubs', 1],
    ['regular', 'Regular', 'Visit 10 different Irish pubs', 'pubs', 10],
    ['crawler', 'Pub crawler', 'Visit 25 different Irish pubs', 'pubs', 25],
    ['centurion', 'Centurion', 'Visit 100 different Irish pubs', 'pubs', 100],
    ['abroad', 'Home from home', 'Visit an Irish pub outside Ireland and the UK', 'abroad', 1],
    ['traveller', 'Traveller', 'Irish pubs in 3 countries', 'countries', 3],
    ['globetrotter', 'Globetrotter', 'Irish pubs in 10 countries', 'countries', 10],
    ['continents', 'Seven seas', 'Irish pubs on 3 continents', 'continents', 3],
    ['provinces', 'Four green fields', 'A pub in each of Ireland\'s four provinces', 'provinces', 4],
    ['critic', 'Critic', 'Rate 10 pubs', 'ratings', 10],
    ['prices', 'Price watcher', 'Add 10 pint prices', 'prices', 10],
    ['reporter', 'Craic reporter', 'Report the craic 10 times', 'craic', 10],
    ['ninety', 'The craic was 90', 'Be there on a night the craic hit 90', 'ninety', 1],
    ['photographer', 'Snapper', 'Add 5 photos', 'photos', 5],
    ['gig', 'Gig-goer', 'Go to a gig', 'gigs', 1],
    ['frontrow', 'Front row', 'Go to 10 gigs', 'gigs', 10],
    ['superfan', 'Superfan', 'See the same act 3 times', 'sameAct', 3],
    ['session', 'Session', 'Go to a trad session or trad gig', 'trad', 1],
    ['friends', 'Round buyer', 'Have 3 friends on Craic Track', 'friends', 3],
];

/** Everything on someone's passport. */
function passport(int $uid): array
{
    $today = date('Y-m-d');
    $pubs = pubs_by_id();
    $visits = q('SELECT pub_id, MIN(day) first, MAX(day) last, COUNT(*) n FROM visits WHERE user_id = ? GROUP BY pub_id ORDER BY first', [$uid])->fetchAll();
    $stamps = [];
    $countries = [];
    $continents = [];
    $provinces = [];
    $abroad = 0;
    foreach ($visits as $v) {
        $p = $pubs[$v['pub_id']] ?? null;
        $region = (string)($p['region'] ?? '');
        [$country, $continent] = area_country($region);
        $stamps[] = ['pubId' => $v['pub_id'], 'name' => $p['name'] ?? 'A pub no longer listed', 'town' => $p['town'] ?? '', 'country' => $country,
            'first' => $v['first'], 'last' => $v['last'], 'visits' => (int)$v['n']];
        if ($country) {
            $countries[$country] ??= ['country' => $country, 'continent' => $continent, 'pubs' => 0, 'first' => $v['first']];
            $countries[$country]['pubs']++;
            if ($v['first'] < $countries[$country]['first']) $countries[$country]['first'] = $v['first'];
            if (!in_array($country, ['Ireland', 'Northern Ireland', 'England', 'Scotland', 'Wales'], true)) $abroad++;
        }
        if ($continent) $continents[$continent] = true;
        if (isset(PROVINCE[$region])) $provinces[PROVINCE[$region]] = true;
    }
    $gigRows = q('SELECT * FROM gig_going WHERE user_id = ? ORDER BY day DESC, at DESC', [$uid])->fetchAll();
    $went = [];
    $upcoming = [];
    $acts = [];
    $trad = 0;
    foreach ($gigRows as $g) {
        $out = ['key' => $g['gig_key'], 'title' => $g['title'], 'act' => $g['act'], 'venue' => $g['venue'], 'city' => $g['city'],
            'country' => $g['country'], 'pubId' => $g['pub_id'], 'day' => $g['day']];
        if ($g['day'] < $today) {
            $went[] = $out;
            if ($g['act']) $acts[$g['act']] = ($acts[$g['act']] ?? 0) + 1;
            if ($g['style'] === 'trad' || $g['kind'] === 'trad') $trad++;
        } else {
            $upcoming[] = $out;
        }
    }
    usort($upcoming, fn($a, $b) => $a['day'] <=> $b['day']);
    $count = fn(string $sql) => (int)q($sql, [$uid])->fetchColumn();
    $stats = [
        'pubs' => count($stamps),
        'abroad' => $abroad,
        'countries' => count($countries),
        'continents' => count($continents),
        'provinces' => count($provinces),
        'ratings' => $count('SELECT COUNT(*) FROM ratings WHERE user_id = ?'),
        'prices' => $count('SELECT COUNT(*) FROM prices WHERE user_id = ?'),
        'craic' => $count('SELECT COUNT(*) FROM craic_votes WHERE user_id = ?'),
        // a night they reported the craic at a pub where it averaged 90
        'ninety' => $count('SELECT COUNT(*) FROM craic_votes v WHERE v.user_id = ? AND (SELECT AVG(level) FROM craic_votes w WHERE w.pub_id = v.pub_id AND w.night = v.night) >= 90'),
        'photos' => $count('SELECT COUNT(*) FROM photos WHERE user_id = ?'),
        'gigs' => count($went),
        'sameAct' => $acts ? max($acts) : 0,
        'trad' => $trad,
        'friends' => count(friend_ids($uid)),
    ];
    $badges = array_map(fn($b) => ['id' => $b[0], 'name' => $b[1], 'how' => $b[2], 'have' => min($stats[$b[3]], $b[4]), 'need' => $b[4], 'got' => $stats[$b[3]] >= $b[4]], BADGES);
    arsort($acts);
    return [
        'stats' => $stats,
        'stamps' => array_reverse($stamps), // newest first
        'countries' => array_values($countries),
        'gigs' => ['went' => $went, 'upcoming' => $upcoming, 'acts' => array_map(fn($n, $k) => ['act' => $k, 'times' => $n], $acts, array_keys($acts))],
        'badges' => $badges,
    ];
}

/** The ids of someone's accepted friends. */
function friend_ids(int $uid): array
{
    return array_map('intval', q("SELECT CASE WHEN from_id = ? THEN to_id ELSE from_id END FROM friends WHERE (from_id = ? OR to_id = ?) AND status = 'accepted'",
        [$uid, $uid, $uid])->fetchAll(PDO::FETCH_COLUMN));
}
function are_friends(int $a, int $b): bool
{
    return (bool)q("SELECT 1 FROM friends WHERE ((from_id = ? AND to_id = ?) OR (from_id = ? AND to_id = ?)) AND status = 'accepted'", [$a, $b, $b, $a])->fetch();
}
/** The code in someone's "add me as a friend" link, made the first time it's asked for. */
function friend_code(int $uid): string
{
    $code = q('SELECT friend_code FROM users WHERE id = ?', [$uid])->fetchColumn();
    if ($code) return $code;
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
    for ($try = 0; $try < 5; $try++) {
        $code = '';
        for ($i = 0; $i < 10; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        try {
            q('UPDATE users SET friend_code = ? WHERE id = ? AND friend_code IS NULL', [$code, $uid]);
            return (string)q('SELECT friend_code FROM users WHERE id = ?', [$uid])->fetchColumn();
        } catch (PDOException $e) {
            // the same code already taken: try another
        }
    }
    throw new RuntimeException('Could not make a friend code.');
}
function friend_card(array $u): array
{
    return ['id' => (int)$u['id'], 'name' => $u['name'], 'avatar' => avatar_url($u['avatar'] ?? null), 'town' => $u['town'] ?? null];
}

function blocked_either(int $a, int $b): bool
{
    return (bool)q('SELECT 1 FROM blocks WHERE (blocker_id = ? AND blocked_id = ?) OR (blocker_id = ? AND blocked_id = ?)', [$a, $b, $b, $a])->fetch();
}

/** A new random code for someone's add-me link; the old link stops working. */
function reset_friend_code(int $uid): string
{
    q('UPDATE users SET friend_code = NULL WHERE id = ?', [$uid]);
    return friend_code($uid);
}

/**
 * Ask to be friends. Nobody becomes friends until the other person says yes; the only shortcut is when
 * they had already asked you (you've both said yes). Returns 'sent', 'accepted' or 'already'.
 * If they've said no or blocked you, it still says 'sent' and nothing happens, so nobody can tell.
 */
function friend_request(array $me, array $them): string
{
    $a = (int)$me['id'];
    $b = (int)$them['id'];
    if ($a === $b) fail('That\'s your own link. Send it to a friend instead.');
    if (are_friends($a, $b)) return 'already';
    if (blocked_either($a, $b)) return 'sent';
    $theirs = q("SELECT 1 FROM friends WHERE from_id = ? AND to_id = ? AND status = 'pending'", [$b, $a])->fetch();
    if ($theirs) {
        q("UPDATE friends SET status = 'accepted', decided_at = ? WHERE from_id = ? AND to_id = ?", [now(), $b, $a]);
        return 'accepted';
    }
    // I said no to them before, and now I'm asking: start again with my request to them.
    q("DELETE FROM friends WHERE from_id = ? AND to_id = ? AND status = 'declined'", [$b, $a]);
    // Already asked (waiting, or they said no): nothing new, no second email.
    if (q('SELECT 1 FROM friends WHERE from_id = ? AND to_id = ?', [$a, $b])->fetch()) return 'sent';
    q('INSERT INTO friends (from_id, to_id, status, created_at) VALUES (?, ?, \'pending\', ?)', [$a, $b, now()]);
    if (mail_ready() && !rate_limited('friend-mail:' . $b, 5, 86400)) {
        $url = rtrim((string)cfg('base_url'), '/') . '/friends/';
        $name = $me['name'];
        send_mail($them['email'], "$name wants to be friends on Craic Track",
            "$name wants to be friends on Craic Track. Friends see each other's pub passports, the pubs they've been to lately and the gigs they're going to.\n\nSay yes or no here: $url\n",
            email_html("$name wants to be friends", "$name wants to be friends on Craic Track. Friends see each other's pub passports, the pubs they've been to lately and the gigs they're going to.", 'Say yes or no', $url));
    }
    return 'sent';
}

/** What friends have been up to lately: pub visits and gigs, newest first. */
function friends_feed(int $uid): array
{
    $ids = friend_ids($uid);
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $since = date('Y-m-d', strtotime('-60 days'));
    $pubs = pubs_by_id();
    $items = [];
    $rows = q("SELECT v.user_id, v.pub_id, v.day, MAX(v.at) at, u.name, u.avatar FROM visits v JOIN users u ON u.id = v.user_id
        WHERE v.user_id IN ($in) AND v.day >= ? GROUP BY v.user_id, v.pub_id, v.day ORDER BY v.day DESC, at DESC LIMIT 60", [...$ids, $since])->fetchAll();
    foreach ($rows as $r) {
        $p = $pubs[$r['pub_id']] ?? null;
        if (!$p) continue;
        $items[] = ['type' => 'visit', 'who' => ['id' => (int)$r['user_id'], 'name' => $r['name'], 'avatar' => avatar_url($r['avatar'])],
            'day' => $r['day'], 'at' => (int)$r['at'], 'pubId' => $r['pub_id'], 'pub' => $p['name'], 'town' => $p['town'] ?? ''];
    }
    $rows = q("SELECT g.*, u.name, u.avatar FROM gig_going g JOIN users u ON u.id = g.user_id WHERE g.user_id IN ($in) AND g.day >= ? ORDER BY g.at DESC LIMIT 60", [...$ids, $since])->fetchAll();
    foreach ($rows as $g) {
        $items[] = ['type' => $g['day'] < date('Y-m-d') ? 'went' : 'going', 'who' => ['id' => (int)$g['user_id'], 'name' => $g['name'], 'avatar' => avatar_url($g['avatar'])],
            'day' => $g['day'], 'at' => (int)$g['at'], 'title' => $g['title'], 'venue' => $g['venue'], 'city' => $g['city'], 'pubId' => $g['pub_id'], 'key' => $g['gig_key']];
    }
    usort($items, fn($a, $b) => $b['at'] <=> $a['at']);
    return array_slice($items, 0, 60);
}

/** The details of a gig someone can say they're going to: a touring date ('tour:…') or a pub's own listing ('pub:…'). */
function gig_lookup(string $key): ?array
{
    if (str_starts_with($key, 'tour:')) {
        $id = substr($key, 5);
        $d = json_decode((string)@file_get_contents(tours_dir() . '/tours.json'), true) ?: [];
        foreach ($d['events'] ?? [] as $e) {
            if ((string)$e['id'] !== $id) continue;
            return ['title' => $e['title'] ?: $e['act'], 'act' => $e['act'], 'style' => $e['style'] ?? null, 'kind' => null,
                'venue' => $e['venue'] ?? null, 'city' => $e['city'] ?? null, 'country' => $e['country'] ?? null, 'pub_id' => null, 'day' => $e['date']];
        }
        return null;
    }
    if (preg_match('/^pub:(\d+)$/', $key, $m)) {
        $e = q('SELECT * FROM events WHERE id = ?', [(int)$m[1]])->fetch();
        if (!$e) return null;
        $p = pubs_by_id()[$e['pub_id']] ?? [];
        [$country] = area_country((string)($p['region'] ?? ''));
        return ['title' => $e['title'], 'act' => null, 'style' => null, 'kind' => $e['kind'], 'venue' => $p['name'] ?? null,
            'city' => $p['town'] ?? null, 'country' => $country, 'pub_id' => $e['pub_id'], 'day' => $e['day']];
    }
    return null;
}
