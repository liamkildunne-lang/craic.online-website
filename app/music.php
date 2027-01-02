<?php
declare(strict_types=1);

// Craic Live, the music part of the site: tour gigs, gigs in the pubs and weekly sessions in one list (GET /api/music), following a
// band by email (/api/follows), weekly music found on pubs' own websites for the admin to approve (/api/session-finds),
// and the sport and food those websites mention (pub_site_facts).

/** Every upcoming tour gig, with its place keys and best links: what GET /api/tours gives out. */
function tours_public(): array
{
    $f = tours_dir() . '/tours.json';
    $d = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $today = date('Y-m-d');
    // Only acts still on the list (a band taken off on /setup-gigs/ goes at once), with their current style.
    $list = tours_acts();
    $style = array_column($list['acts'], 'style', 'name');
    $events = [];
    foreach ($d['events'] ?? [] as $e) {
        if ($e['date'] < $today || !isset($style[$e['act']])) continue;
        $e['style'] = $style[$e['act']];
        $e['in'] = gig_in($e); // the city or county, to search by
        // Only the middle of town is known, not the venue itself, so nothing can be called "150 m away".
        $town = page_towns()[tours_norm((string)$e['city'])] ?? null;
        if (isset($e['lat'], $town[1]) && abs($e['lat'] - $town[1]) < 0.0002 && abs($e['lon'] - $town[2]) < 0.0002) $e['rough'] = true;
        $events[] = $e;
    }
    return ['updated' => $d['updated'] ?? null, 'styles' => $list['styles'], 'places' => gig_places(), 'events' => gig_fixes_apply(gig_links_apply($events))];
}

/** [GB, IE or '' (abroad), place keys] for a pub, so its nights can be searched like the tour gigs. */
function pub_in(string $pid): array
{
    $p = live_pubs()[$pid] ?? null;
    if (!$p) return ['', []];
    [$country] = area_country((string)($p['region'] ?? ''));
    $c = $country === 'Ireland' ? 'IE' : (in_array($country, ['England', 'Scotland', 'Wales', 'Northern Ireland'], true) ? 'GB' : '');
    return [$c, $c === '' ? [] : gig_in(['country' => $c, 'city' => (string)($p['town'] ?? ''), 'venue' => '', 'lat' => (float)$p['lat'], 'lon' => (float)$p['lon']])];
}

/* ---------- about each musician ---------- */

/** The blurb and Spotify link for an act: app/act-info.json, or the admin's own words from /setup-gigs/ (data/act-info.json). */
function act_info(string $name): array
{
    static $all = null;
    if ($all === null) {
        $read = fn($f) => is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
        $all = array_replace_recursive($read(__DIR__ . '/act-info.json')['acts'] ?? [], $read(tours_dir() . '/act-info.json'));
    }
    $i = $all[$name] ?? [];
    $out = ['late' => !empty($i['late'])];
    foreach (['blurb', 'spotify', ...array_keys(ACT_FACTS), ...array_keys(ACT_LINKS)] as $k) $out[$k] = (string)($i[$k] ?? '');
    return $out + act_picture($name, (string)($i['picture'] ?? ''));
}
// Facts on a band's page, with the longest each can be, and the links beside Spotify with where they may go.
const ACT_FACTS = ['from' => 80, 'since' => 20, 'members' => 300, 'songs' => 300];
const ACT_LINKS = ['youtube' => '#^https://(www\.|m\.)?(youtube\.com|youtu\.be)/[^\s"<>]+$#', 'instagram' => '#^https://(www\.)?instagram\.com/[^\s"<>]+$#'];

/** A band's picture: the one the admin added, or a watercolour that came with the site (app/act-pictures.json says whose photo it's from). */
function act_picture(string $name, string $own): array
{
    static $ours = null;
    $ours ??= is_file(__DIR__ . '/act-pictures.json') ? (json_decode((string)file_get_contents(__DIR__ . '/act-pictures.json'), true) ?: []) : [];
    if ($own !== '' && media_ok($own)) return ['pic' => media_url($own), 'thumb' => media_url($own, true), 'credit' => null, 'ownPic' => true];
    $p = $ours[$name] ?? null;
    if ($own === 'none' || !$p) return ['pic' => '', 'thumb' => '', 'credit' => null, 'ownPic' => false];
    $f = '/img/bands/' . act_slug($name) . '.webp';
    return ['pic' => $f, 'thumb' => str_replace('/bands/', '/bands/t-', $f), 'credit' => $p, 'ownPic' => false];
}

/** The name as it is in the band's address, /band/{slug}. The same as bandSlug() in public/live/music.js. */
function act_slug(string $s): string
{
    $s = strtr(mb_strtolower($s), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ñ' => 'n', 'ç' => 'c', 'ý' => 'y', 'ÿ' => 'y', 'š' => 's', 'ž' => 'z', 'č' => 'c', '&' => ' and ', "'" => '', '’' => '']);
    return trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
}

/** Every act on the list, with its tour page: for the musicians page. */
function acts_public(): array
{
    $pages = pages_all();
    $out = [];
    foreach (tours_acts()['acts'] as $a) {
        $site = '';
        foreach ([$pages[$a['name']]['url'] ?? '', $a['site'] ?? ''] as $u) if ($site === '' && preg_match('#^https?://[^\s"<>]+$#', (string)$u)) $site = $u;
        $out[] = ['name' => $a['name'], 'style' => $a['style'], 'site' => $site] + act_info($a['name']);
    }
    return $out;
}

/** Changes what the admin has saved about one act. */
function act_info_change(string $name, array $new): void
{
    $f = tours_dir() . '/act-info.json';
    $all = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $all[$name] = $new + ($all[$name] ?? []);
    tours_write($f, $all);
}

/** POST /api/tours/acts/about {name, blurb, spotify, from, since, members, songs, youtube, instagram} (admin). */
function act_info_save(array $u, string $name, array $b): array
{
    $say = fn(string $k) => trim(preg_replace('/\s+/', ' ', (string)($b[$k] ?? '')));
    $new = ['blurb' => $say('blurb')];
    if (mb_strlen($new['blurb']) > 1000) fail('Keep the blurb under 1,000 characters.');
    $new['spotify'] = $say('spotify');
    if ($new['spotify'] !== '') {
        if (!preg_match('#^https://open\.spotify\.com/(?:intl-\w+/)?artist/([A-Za-z0-9]{22})\b#', $new['spotify'], $m)) fail('That isn\'t an artist link. In Spotify, open the artist, tap Share, then Copy link.');
        $new['spotify'] = "https://open.spotify.com/artist/$m[1]";
    }
    foreach (ACT_FACTS as $k => $max) if (isset($b[$k])) {
        $new[$k] = $say($k);
        if (mb_strlen($new[$k]) > $max) fail("Keep \"$k\" under $max characters.");
    }
    foreach (ACT_LINKS as $k => $re) if (isset($b[$k])) {
        $new[$k] = $say($k);
        if ($new[$k] !== '' && !preg_match($re, $new[$k])) fail('That doesn\'t look like a ' . ($k === 'youtube' ? 'YouTube' : 'Instagram') . ' link. It should start with https://');
    }
    act_info_change($name, $new);
    audit('act-about-changed', $u, $name);
    return ['ok' => true] + $new;
}

/** POST /api/tours/acts/picture?name= (the picture itself) or /nopicture {name} (admin). */
function act_picture_save(array $u, string $name, ?string $raw): array
{
    $file = $raw === null ? 'none' : media_save($raw, $u, $name)['file'];
    act_info_change($name, ['picture' => $file]);
    audit($raw === null ? 'act-picture-removed' : 'act-picture-set', $u, $name);
    return ['ok' => true] + act_picture($name, $file);
}

/** GET /band/{slug}: Craic Live's page, with the band's name, words and picture in it for search engines and shared links. */
function band_page(string $path): void
{
    $slug = trim(substr($path, 5), '/');
    $act = null;
    foreach (tours_acts()['acts'] as $a) if ($slug !== '' && act_slug($a['name']) === $slug) $act = $a['name'];
    if ($slug === '') { header('Location: /live/?view=artists', true, 302); return; }
    header('Content-Type: text/html; charset=utf-8');
    if (!$act) { http_response_code(404); readfile(seo_public_dir() . '/404.html'); return; }
    if ($path !== "/band/$slug") { header("Location: /band/$slug", true, 301); return; }
    header('Cache-Control: no-cache');
    $i = act_info($act);
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $html = (string)file_get_contents(seo_public_dir() . '/live/index.html');
    $html = preg_replace_callback('#<title>.*?</title>#s', fn() => '<title>' . $e("$act: gigs, tickets and tour dates · Craic Online") . '</title>', $html, 1);
    $desc = trim(mb_strimwidth($i['blurb'], 0, 220, '…') . ' Gigs and tickets in the UK and Ireland.');
    $html = preg_replace_callback('#<meta name="description" content="[^"]*">#', fn() => '<meta name="description" content="' . $e($desc) . '">'
        . ($i['pic'] ? '<meta property="og:image" content="' . $e($i['pic']) . '">' : ''), $html, 1);
    echo seo_render($path, $html);
}

/** GET /api/dashboard: the gigs someone's going to, and their favourite bands with each one's next gigs. For /account/. */
function dashboard(array $u): array
{
    $uid = (int)$u['id'];
    $today = date('Y-m-d');
    $events = tours_public()['events'];
    $time = [];
    $next = [];
    foreach ($events as $e) { $time['tour:' . $e['id']] = $e['time'] ?? null; $next[$e['act']][] = $e; }
    $pic = fn(?string $act) => $act ? act_info($act)['thumb'] : '';
    $going = array_map(fn($g) => ['key' => $g['gig_key'], 'title' => $g['title'], 'act' => $g['act'], 'slug' => $g['act'] ? act_slug($g['act']) : null, 'venue' => $g['venue'],
        'city' => $g['city'], 'pubId' => $g['pub_id'], 'day' => $g['day'], 'time' => $time[$g['gig_key']] ?? null, 'style' => $g['style'] ?: $g['kind'], 'pic' => $pic($g['act'])],
        q('SELECT * FROM gig_going WHERE user_id = ? AND day >= ? ORDER BY day, at', [$uid, $today])->fetchAll());
    $styles = array_column(tours_acts()['acts'], 'style', 'name');
    $bands = [];
    foreach (q('SELECT act, place FROM act_follows WHERE user_id = ? ORDER BY act', [$uid]) as $f) {
        if (!isset($styles[$f['act']])) continue; // taken off the list since
        $mine = $next[$f['act']] ?? [];
        $near = in_array($f['place'], ['none', 'all'], true) ? [] : array_values(array_filter($mine, fn($e) => follow_wants($f['place'], $e)));
        $g = $near[0] ?? $mine[0] ?? null;
        $bands[] = ['name' => $f['act'], 'slug' => act_slug($f['act']), 'style' => $styles[$f['act']], 'pic' => $pic($f['act']), 'dates' => count($mine), 'near' => (bool)$near,
            'next' => $g ? ['day' => $g['date'], 'venue' => $g['venue'], 'city' => $g['city']] : null];
    }
    return ['going' => $going, 'bands' => $bands, 'alerts' => (bool)q("SELECT 1 FROM act_follows WHERE user_id = ? AND place <> 'none'", [$uid])->fetchColumn()];
}

/* ---------- favourite bands, and emails about them ---------- */

/** Does a gig (or its place keys) match where someone wants to hear about? */
function follow_wants(string $place, array $e): bool
{
    return $place === 'all' || $place === $e['country'] || in_array($place, $e['in'] ?? gig_in($e), true);
}

/**
 * POST /api/follows {act, place} adds a favourite, or changes where its emails are for ('none': no emails; left out: wherever
 * they picked for the others). {act, stop: true} takes it off. {area} sets where for all of them, and for the next ones.
 */
function follows_api(string $method): void
{
    $u = need_user();
    $uid = (int)$u['id'];
    $area = fn() => q('SELECT place FROM follow_area WHERE user_id = ?', [$uid])->fetchColumn() ?: null;
    $all = fn() => ['ok' => true, 'area' => $area(), 'follows' => (object)q('SELECT act, place FROM act_follows WHERE user_id = ? ORDER BY act', [$uid])->fetchAll(PDO::FETCH_KEY_PAIR)];
    if ($method === 'GET') out($all());
    if ($method !== 'POST') fail('Use POST.', 405);
    $b = body();
    $act = (string)($b['act'] ?? '');
    if (!empty($b['stop'])) {
        q('DELETE FROM act_follows WHERE user_id = ? AND act = ?', [$uid, $act]);
        out($all());
    }
    if (rate_limited('follow:' . $uid, 300, 86400)) fail('That\'s a lot for one day. Try again tomorrow.', 429);
    $place = (string)($b['area'] ?? $b['place'] ?? $area() ?? 'none');
    if (!in_array($place, ['none', 'all', 'GB', 'IE', ...array_column(gig_places(), 'key')], true)) fail('Pick where you want to hear about.');
    // Emails only go to an address they've confirmed; a favourite on its own needs no email.
    if ($place !== 'none' && empty($u['verified_at'])) {
        if (isset($b['area']) || isset($b['place'])) need_user(true);
        $place = 'none';
    }
    if (isset($b['area'])) {
        q('INSERT OR REPLACE INTO follow_area (user_id, place) VALUES (?, ?)', [$uid, $place]);
        q('UPDATE act_follows SET place = ?, told_at = ? WHERE user_id = ? AND place <> ?', [$place, now(), $uid, $place]);
        out($all());
    }
    if (!in_array($act, array_column(tours_acts()['acts'], 'name'), true)) fail('That band isn\'t on the list any more.', 404);
    q('INSERT INTO act_follows (user_id, act, place, created_at, told_at) VALUES (?, ?, ?, ?, ?)
       ON CONFLICT(user_id, act) DO UPDATE SET place = excluded.place, told_at = excluded.told_at', [$uid, $act, $place, now(), now()]);
    out($all());
}

function follow_sig(int $uid): string { return substr(hash_hmac('sha256', "follows:$uid", server_secret()), 0, 32); }

/** GET /api/follow-stop?u=&s= shows a button; POST (the button, or an email app's own unsubscribe) stops every band email. */
function follow_stop(string $method): never
{
    $uid = (int)($_GET['u'] ?? 0);
    $sig = (string)($_GET['s'] ?? '');
    $h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $page = function (string $title, string $msg, string $extra = '') use ($h): never {
        header('Content-Type: text/html; charset=utf-8');
        exit('<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . $h($title) . ' · Craic Online</title>'
            . '<link rel="stylesheet" href="/css/site.css"><body><main class="wrap" style="max-width:520px;padding:60px 20px"><div class="card"><h1 style="margin-top:0">' . $h($title) . '</h1><p>' . $h($msg) . '</p>' . $extra
            . '<p class="small muted" style="margin-bottom:0"><a href="/live/">See the music page</a></p></div></main></body></html>');
    };
    if (!$uid || !hash_equals(follow_sig($uid), $sig)) $page('Link not valid', 'That link isn\'t complete. Copy the whole link from the email, or turn the emails off in your favourites.');
    if ($method === 'POST') {
        q("UPDATE act_follows SET place = 'none' WHERE user_id = ?", [$uid]);
        q('DELETE FROM follow_area WHERE user_id = ?', [$uid]);
        $page('Stopped', 'You won\'t get any more emails about gigs. Your favourites are still saved, and you can turn emails back on there.');
    }
    $page('Stop gig emails', 'Get no more emails about your favourite bands? They\'ll stay in your favourites.', '<form method="post" action="/api/follow-stop?u=' . $uid . '&amp;s=' . $h($sig) . '"><button class="btn green" type="submit">Stop the emails</button></form>');
}

/** Can you buy a ticket for it now? */
function gig_on_sale(array $e): bool
{
    return str_starts_with((string)($e['url'] ?? ''), 'https://') && !in_array($e['status'] ?? '', ['offsale', 'cancelled', 'postponed'], true);
}

/** After each refresh: notes which gigs are new, or newly on sale (data/tour-seen.json), and emails people whose favourite it is, once. */
function follows_tell(callable $log): void
{
    $file = tours_dir() . '/tour-seen.json';
    $first = !is_file($file); // the first time, everything on the list is old news
    $seen = $first ? [] : (json_decode((string)file_get_contents($file), true) ?: []);
    $now = now();
    $events = tours_public()['events'];
    $firstSale = !array_filter(array_keys($seen), fn($k) => str_starts_with($k, 'sale:')); // same for tickets
    foreach ($events as $e) {
        $seen[gig_link_key($e)] ??= $first ? 0 : $now;
        if (gig_on_sale($e)) $seen['sale:' . gig_link_key($e)] ??= $firstSale ? 0 : $now;
    }
    $today = date('Y-m-d');
    $seen = array_filter($seen, fn($at, $k) => substr($k, strrpos($k, '|') + 1) >= $today, ARRAY_FILTER_USE_BOTH);
    tours_write($file, $seen);
    if (!mail_ready()) return;
    $byUser = [];
    foreach (q('SELECT f.*, u.name, u.email FROM act_follows f JOIN users u ON u.id = f.user_id WHERE u.verified_at IS NOT NULL AND f.place <> \'none\'') as $f) $byUser[(int)$f['user_id']][] = $f;
    $sent = 0;
    foreach ($byUser as $uid => $follows) {
        $new = [];
        foreach ($follows as $f) foreach ($events as $e) {
            if ($e['act'] !== $f['act'] || !follow_wants($f['place'], $e)) continue;
            $added = ($seen[gig_link_key($e)] ?? 0) > (int)$f['told_at'];
            if ($added || ($seen['sale:' . gig_link_key($e)] ?? 0) > (int)$f['told_at']) $new[] = $e + ['added' => $added];
        }
        if (!$new) continue;
        if (++$sent > 200) break; // the rest go with the next run
        if (follow_email($follows[0], $new)) q('UPDATE act_follows SET told_at = ? WHERE user_id = ?', [$now, $uid]);
        else $log("gig email to user $uid failed");
        usleep(500000);
    }
    if ($sent) $log("gig emails: $sent");
}

function follow_email(array $user, array $gigs): bool
{
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $base = rtrim(cfg('base_url'), '/');
    $acts = array_values(array_unique(array_column($gigs, 'act')));
    $sale = !array_filter($gigs, fn($e) => $e['added']); // all of them were listed before, and have gone on sale since
    $subject = count($gigs) === 1 ? ($sale ? 'Tickets out' : 'New gig') . ": {$gigs[0]['act']} in {$gigs[0]['city']}"
        : ($sale ? 'Tickets out for ' : '') . count($gigs) . ($sale ? ' gigs' : ' new gigs') . (count($acts) === 1 ? ": {$acts[0]}" : ' from your favourites');
    $stop = "$base/api/follow-stop?u={$user['user_id']}&s=" . follow_sig((int)$user['user_id']);
    $first = explode(' ', trim((string)$user['name']))[0] ?: 'there';
    $text = "Hi $first,\n\nNew on Craic Live from your favourites:\n";
    $rows = '';
    foreach (array_slice($gigs, 0, 30) as $e) {
        $when = date('l j F Y', strtotime($e['date'])) . ($e['time'] ? ", {$e['time']}" : '');
        $buy = gig_on_sale($e) ? 'Get tickets' : 'See the show';
        $link = str_starts_with((string)$e['url'], 'https://') ? $e['url'] : "$base/live/";
        $text .= "\n{$e['act']}\n$when\n{$e['venue']}, {$e['city']}\n$buy: $link\n";
        $rows .= '<p style="font-size:15px;line-height:1.5;margin:0 0 16px"><strong style="font-family:Georgia,serif;font-size:18px">' . $h($e['act']) . '</strong><br>' . $h($when) . '<br>' . $h("{$e['venue']}, {$e['city']}") . '<br><a href="' . $h($link) . '" style="color:#1f6b4f;font-weight:bold">' . $buy . '</a></p>';
    }
    $text .= "\n--\nYou're getting this because " . implode(', ', $acts) . (count($acts) > 1 ? ' are' : ' is') . " in your favourites on Craic Live.\nChange your favourites: $base/live/?view=favourites\nStop these emails: $stop\n";
    $html = '<!doctype html><html><body style="margin:0;background:#f5ebd7;font-family:Arial,Helvetica,sans-serif;color:#1a1410"><table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 12px">'
        . '<table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:12px;overflow:hidden"><tr><td style="background:#0b3d2e;color:#fff;padding:18px 24px;font-size:20px;font-weight:bold;font-family:Georgia,serif">craic<span style="color:#e2bf45">.</span>online</td></tr>'
        . '<tr><td style="padding:24px"><p style="font-size:15px;margin:0 0 18px">Hi ' . $h($first) . ', new on Craic Live from your favourites:</p>' . $rows . '</td></tr>'
        . '<tr><td style="padding:14px 24px;background:#f5ebd7;font-size:12px;line-height:1.5;color:#6b5e4e">You\'re getting this because ' . $h(implode(', ', $acts)) . (count($acts) > 1 ? ' are' : ' is') . ' in your favourites on Craic Live. <a href="' . $h("$base/live/?view=favourites") . '" style="color:#6b5e4e">Change your favourites</a> · <a href="' . $h($stop) . '" style="color:#6b5e4e">Stop these emails</a></td></tr></table></td></tr></table></body></html>';
    return send_mail($user['email'], $subject, $text, $html, null, ["List-Unsubscribe: <$stop>", 'List-Unsubscribe-Post: List-Unsubscribe=One-Click']);
}

/* ---------- weekly live music, sport and food on pubs' websites ---------- */

const SESSION_AGAIN_DAYS = 30;
const SESSION_BOT = 'craic.online sessions (+https://craic.online)';

/** Is the pub in the UK or Ireland? */
function pub_is_home(array $p): bool
{
    return in_array(area_country((string)($p['region'] ?? ''))[0], ['Ireland', 'Northern Ireland', 'England', 'Scotland', 'Wales'], true);
}

/** Pubs with a website of their own, the UK and Ireland first: [id => address]. */
function session_pubs(): array
{
    $own = q("SELECT pub_id, website FROM pub_contacts WHERE website IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
    $hidden = hidden_pubs();
    $near = $far = [];
    foreach (live_pubs() as $id => $p) {
        $url = trim((string)($own[$id] ?? $p['website'] ?? ''));
        if ($url === '' || isset($hidden[$id])) continue;
        if (!preg_match('#^https?://#i', $url)) $url = "https://$url";
        if (!site_is_own($url)) continue;
        if (pub_is_home($p)) $near[$id] = $url;
        else $far[$id] = $url;
    }
    return $near + $far;
}

/** Not Facebook, a listings site or CAMRA: an address that could be the pub's own. */
function site_is_own(string $url): bool
{
    return !preg_match(ABOUT_NOT_OWN, $url) && !preg_match('#//([\w-]+\.)*camra\.org\.uk#i', $url);
}

/** "www.kennedysirishbar.co.uk/x" as people would say it: kennedysirishbar.co.uk */
function site_name(string $url): string
{
    return preg_replace('/^www\./', '', strtolower((string)parse_url($url, PHP_URL_HOST)));
}

const MUSIC_TRAD = '/\b(trad(itional)?(?!\s+(sunday|roast|food|fare|pub|breakfast))|irish)\b[^.|]{0,30}\b(sessions?|music)\b|\bseisi(ú|u)n\b|\btrad\b[^.|]{0,20}\b(nights?|every)\b|\bsessions?\b[^.|]{0,20}\btrad\b/iu';
const MUSIC_LIVE = '/\blive\s+(\w+\s+(and|&)\s+)?(music|bands?|acts?|entertainment|musicians?|singers?|acoustic|performances?)\b|\blive\s+\w+\s+(music|bands?)\b|\bmusic\s+(sessions?|nights?)\b|\bbands?\s+(play|on)\b/iu';

/**
 * Weekly music in a page's lines: [[day 0-6, time or null, the words], ...]. Kind 'trad' needs "trad" or "Irish" music and a weekly
 * day together; 'music' is any other live music, and has to say it's every week ("every Friday", "Fridays", "Friday to Sunday").
 */
function session_read(array $lines, string $kind = 'trad'): array
{
    $names = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    $day = '(mon|tues|wednes|thurs|fri|satur|sun)day';
    $live = $kind === 'music';
    $what = $live ? MUSIC_LIVE : MUSIC_TRAD;
    // "7 days a week" is usually when they're open or showing sport, so it only counts for a session.
    $always = '/\b(every night|nightly|(7|seven) ' . ($live ? 'nights' : '(nights|days)') . ')\b/i';
    $weekend = '/\b(every|each|at( the)?|over the|all) weekends?\b|\bweekends\b/i';
    $range = "/\\b($day)s?\\s*(?:through to|to|-|–|through|until)\\s*($day)s?\\b/i";
    $out = [];
    // "Fri & Sat" and "Thurs-Sun" in full. Only in pairs: on their own, "sat" and "sun" are ordinary words.
    $short = '(mon|tues?|weds?|thu(?:rs?)?|fri|sat|sun)';
    $full = fn($m) => $names[array_search(substr(strtolower($m), 0, 3), ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], true)];
    $lines = array_map(fn($s) => preg_replace_callback("/\\b$short\\.?(\\s*(?:&|and|to|-|–|,|\\/)\\s*)$short\\b/i", fn($m) => $full($m[1]) . $m[2] . $full($m[3]), $s) ?? $s, $lines);
    foreach ($lines as $i => $s) {
        if (mb_strlen($s) > 600 || !preg_match($what, $s)) continue;
        $has = preg_match("/\\b{$day}s?\\b/i", $s) || preg_match($always, $s) || ($live && preg_match($weekend, $s));
        // A short line above or below can have the day, but not when it's opening hours.
        $beside = array_filter([$lines[$i - 1] ?? '', $lines[$i + 1] ?? ''], fn($n) => mb_strlen($n) < 60 && !($live && preg_match('/\d\s*([ap]m)?\s*(-|–|to|till?|until)\s*(\d|late|close)|open|closed/i', $n)));
        foreach ($has ? [$s] : $beside as $near) {
            $all = $near === $s ? $s : "$near: $s";
            // One sentence at a time, so "Quiz on Monday. Trad session every Thursday" is only Thursday.
            foreach ($near === $s ? preg_split('/(?<=[.!?])\s+|\s[|•]\s/u', $s) : [$all] as $bit) {
                if (!preg_match($what, $bit) || ($live && preg_match(MUSIC_TRAD, $bit))) continue;
                // A named date is a one-off, not every week.
                if (preg_match("/\\b{$day}s?,?\\s+(the\\s+)?\\d{1,2}(st|nd|rd|th)?\\b(?!\\s*([:.]\\d\\d|\\s*(am|pm|-|–|to)))|\\b\\d{1,2}(st|nd|rd|th)\\b/i", $bit)) continue;
                if (preg_match('/\b(first|second|third|last|1st|2nd|3rd) ' . $day . '|monthly|once a month|fortnight|every (other|second)|alternat/i', $bit)) continue;
                if ($live) {
                    if (preg_match('/\b(this|next) (week|weekend|' . $day . ')|tonight|paddy|patrick|christmas|new year|bank holiday|easter|halloween|festival|\b(january|february|march|april|june|july|august|september|october|november|december)\b|\bno live\b/i', $bit)) continue;
                    $weekly = preg_match("/\\b(every|each|weekly|regular)\\b|\\b{$day}s\\b|\\b$day\\s*(,|&|and|\\/)\\s*{$day}s?\\b|\\b$day nights?\\b/i", $bit) || preg_match($range, $bit) || preg_match($always, $bit) || preg_match($weekend, $bit);
                    if (!$weekly) continue;
                }
                $days = [];
                if (preg_match($always, $bit)) $days = range(0, 6);
                elseif (preg_match($range, $bit, $m)) {
                    for ($d = (int)array_search(strtolower($m[1]), $names, true), $to = (int)array_search(strtolower($m[3]), $names, true), $n = 0; $n < 7; $n++) { $days[] = ($d + $n) % 7; if (($d + $n) % 7 === $to) break; }
                } elseif (preg_match_all("/\\b($day)s?\\b/i", $bit, $m)) $days = array_map(fn($x) => (int)array_search(strtolower($x), $names, true), $m[1]);
                elseif ($live && preg_match($weekend, $bit)) $days = [5]; // which nights isn't said: session_note() tells people so
                $time = null;
                if (preg_match('/\b(\d{1,2})(?:[:.](\d\d))?\s*(am|pm)\b/i', $bit, $m)) $time = sprintf('%02d:%02d', (int)$m[1] % 12 + (strtolower($m[3]) === 'pm' ? 12 : 0), (int)($m[2] ?: 0));
                elseif (preg_match('/\b(1[2-9]|2[0-3])[:.]([0-5]\d)\b/', $bit, $m)) $time = "$m[1]:$m[2]";
                elseif (preg_match('/\b(?:from|at)\s+([4-9]|1[01])(?:[:.]([0-5]\d))?\b/i', $bit, $m)) $time = sprintf('%02d:%02d', (int)$m[1] + 12, (int)($m[2] ?? 0));
                foreach (array_unique($days) as $d) $out[$d] ??= [$d, $time, mb_substr(trim($bit), 0, 220)];
            }
        }
    }
    return array_values($out);
}

/* What a pub shows. The game has to come with words about showing it: "we sponsor the GAA club" or "pool and darts" isn't sport on TV. */
const SPORT_WORDS = [
    'gaa' => '\bGAA\b|\bgaelic (?:football|games)\b|\bhurling\b|\bcamogie\b',
    'rugby' => '\brugby\b|\bsix nations\b',
    'football' => '(?<!gaelic )(?<!american )(?<!college )\bfootball\b|\bsoccer\b|\bpremier league\b|\bpremiership football\b|\bchampions league\b|\bFIFA\b',
    'racing' => '\bhorse[- ]?racing\b|(?<!motor )(?<!car )(?<!motor)\bracing\b(?! car)',
    'golf' => '\bgolf\b(?! (?:club|course|links|society|resort))',
    'boxing' => '\bboxing\b(?! day)|\bUFC\b|\bMMA\b',
    'darts' => '\bdarts\b(?! (?:team|board|league|night))',
    'snooker' => '\bsnooker\b(?! (?:table|room|hall))',
    'cricket' => '\bcricket\b(?! (?:club|ground|pitch))',
    'f1' => '\bformula (?:1|one)\b|\bF1\b|\bgrand prix\b',
    'nfl' => '\bNFL\b|\bamerican football\b|\bcollege football\b|\bsuper ?bowl\b',
];
// People play these in pubs too, so they need plainer words than "live" or "watch".
const SPORT_PLAYED = ['golf', 'darts', 'snooker', 'boxing', 'cricket'];
const SPORT_TV = '/\b(shows?|showing|shown|screen(s|ed|ing|ings)?|televised|broadcast\w*|tvs?|televisions?|sky sports?|bt sports?|tnt sports?|premier sports|gaago|projectors?)\b/i';
const SPORT_LIVE = '/\b(watch|catch) (all|every|the|your|live|any|premier|gaa|football|rugby|soccer|sports?)\b|\blive (and \w+ )?(sports?|sporting|gaa|football|rugby|soccer|hurling|games?|match(es)?|fixtures|action|coverage|racing|horse|premier|champions)\b|\b(sports?|football|rugby|gaa|games?|matches|racing) live\b|\ball (the |major |your |of the )*(live )?(sports?|sporting events|gaa|football|rugby|soccer|games|matches)\b/i';
const SPORT_ANY = '/\blive sports?\b|\bsports? (is |are )?(shown|live|on (the |our )?(big |large |hd |multiple )*(screens?|tvs?))\b|\b(shows?|showing|watch|catch) (all )?(the |your )?(live |major |big |latest |favou?rite )*(sports?\b(?! bar)|sporting events|big (match|game))|\bsports? screenings?\b/i';

/** The sports a pub's website says it shows: [sport => [the words, page]]. $pages is [[page, its lines], ...]. */
function sport_read(array $pages, bool $us = false): array
{
    $out = [];
    foreach ($pages as [$at, $lines]) foreach ($lines as $s) {
        if (mb_strlen($s) > 1200) continue;
        foreach (preg_split('/(?<=[.!?])\s+|\s[|•]\s/u', $s) as $bit) {
            if (preg_match('/\b(no|not|don.?t|never|without)\b[^.]{0,25}\b(sports?|tvs?|televisions?|screens?|football)\b|\bbetting|\bbookmaker|\bodds\b|\bsponsor/iu', $bit)) continue;
            $tv = preg_match(SPORT_TV, $bit);
            $live = preg_match(SPORT_LIVE, $bit);
            if ($tv || $live) foreach (SPORT_WORDS as $k => $re) {
                if (!$tv && in_array($k, SPORT_PLAYED, true)) continue;
                if (!preg_match('/' . $re . '/i', $bit, $m)) continue;
                // "Football" on an American pub's website is the other one.
                if ($us && $k === 'football' && !preg_match('/soccer|premier league|champions league|FIFA/i', $bit)) $k = 'nfl';
                $out[$k] ??= [$bit, $at];
            }
            if (preg_match(SPORT_ANY, $bit)) $out['any'] ??= [$bit, $at];
        }
    }
    if (count($out) > 1) unset($out['any']);
    return array_map(fn($r) => [mb_strimwidth(trim($r[0]), 0, 220, '…'), $r[1]], $out);
}

const FOOD_DISHES = ['burgers?', 'fish (?:and|&|n) chips', 'soup', 'chicken', 'wings', 'chowder', 'stew', 'steaks?', 'pizzas?', 'sandwich(?:es)?', 'toasties?', 'nachos', 'fries', 'lasagne', 'curry',
    'carvery', 'roast(?:s| beef| lamb| of the day)?', 'shepherd.?s pie', 'cottage pie', 'bangers', 'bacon', 'salmon', 'salads?', 'desserts?', 'starters', 'mains', 'scampi', 'mussels'];

/** Does a pub's website say it serves food? [the words ('' when it's just a menu), page] or null. Words with times in them come first. */
function food_read(array $pages): ?array
{
    $yes = '/\bfood (is |are )?(served|available|daily|menus?|all day|every ?day|until|till)\b|\bserv(e|es|ing)( \w+){0,3} (food|breakfast|lunch|lunches|dinner|meals)\b|\b(great|good|delicious|quality|home ?-?cooked|hearty|traditional|fresh|tasty|fantastic|superb|excellent|amazing|irish|pub|bar) food\b|\bpub (grub|classics|fare)\b|\b(our|the) kitchens?\b|\bkitchen (is )?(open|hours|times)\b|\bsunday (roasts?|lunch|lunches|carvery)\b|\bcarvery\b|\b(lunch|breakfast|dinner) (is )?served\b|\bfull irish breakfast\b/i';
    $no = '/\b(no|not|don.?t|doesn.?t|never|without|stopped)\b[^.]{0,20}\b(food|kitchen|meals)\b|\bbring your own food\b|\bown food\b|\bkitchen (is )?(currently |now )?closed\b|\border (food )?in\b/iu';
    $best = null;
    $dishes = [];
    foreach ($pages as [$at, $lines]) foreach ($lines as $s) {
        foreach (preg_split('/(?<=[.!?])\s+|\s[|•]\s/u', $s) as $bit) {
            if (preg_match($no, $bit)) return null;
            foreach (FOOD_DISHES as $d) if (preg_match("/\\b$d\\b/i", $bit)) $dishes[$at][$d] = 1;
            if (mb_strlen($bit) > 300 || !preg_match($yes, $bit)) continue;
            $good = (preg_match('/\d\s*(am|pm|noon)?\s*(-|–|to|till?|until)\s*\d/i', $bit) ? 2 : 0) + (mb_strlen($bit) > 25 ? 1 : 0);
            if (!$best || $good > $best[2]) $best = [$bit, $at, $good];
        }
    }
    if ($best) return [mb_strimwidth(trim($best[0]), 0, 180, '…'), $best[1]];
    // No sentence about it, but plainly a menu.
    foreach ($dishes as $at => $d) if (count($d) >= 4) return ['', $at];
    return null;
}

/** What was found on pubs' websites: 'sport' or 'food', for one pub or all of them. Gone when it hasn't been there for six months. */
function site_facts(string $what, ?string $pid = null): array
{
    return q('SELECT pub_id, value, line, url, at FROM pub_site_facts WHERE what = ? AND off = 0 AND at >= ?' . ($pid === null ? '' : ' AND pub_id = ?') . ' ORDER BY value',
        $pid === null ? [$what, fresh_since()] : [$what, fresh_since(), $pid])->fetchAll();
}

/** Keeps what a pub's website says now ([value => [line, page]]) and forgets what it doesn't say any more. What was taken off by hand stays off. */
function site_facts_save(string $pid, string $what, array $found): void
{
    foreach (q('SELECT value FROM pub_site_facts WHERE pub_id = ? AND what = ? AND off = 0', [$pid, $what])->fetchAll(PDO::FETCH_COLUMN) as $v) {
        if (!isset($found[$v])) q('DELETE FROM pub_site_facts WHERE pub_id = ? AND what = ? AND value = ?', [$pid, $what, $v]);
    }
    foreach ($found as $v => [$line, $url]) {
        q('INSERT INTO pub_site_facts (pub_id, what, value, line, url, at) VALUES (?, ?, ?, ?, ?, ?)
           ON CONFLICT(pub_id, what, value) DO UPDATE SET line = excluded.line, url = excluded.url, at = excluded.at', [$pid, $what, $v, $line, $url, now()]);
    }
}

/** Is the front page really this pub's? Lapsed addresses get taken over by casinos and the like. */
function site_is_this_pub(DOMXPath $x, array $lines, string $name): bool
{
    $all = trim((string)$x->evaluate('string(//title)')) . ' ' . implode(' ', $lines);
    if (preg_match_all('/\bcasinos?\b|gamstop|\bslots\b|togel|\bjudi\b|jackpot|viagra|\bescorts?\b|payday loan/i', $all) >= 3) return false;
    if (preg_match('/domain (name )?(is |may be )?for sale|buy this domain|permanently closed|closed down for good|lorem ipsum/i', $all)) return false;
    return about_names($all . ' ' . $x->evaluate('string(//meta[@property="og:site_name"]/@content)'), $name);
}

/** The words on a page, one line each, with the description it gives search engines. */
function site_lines(DOMXPath $x, string $at): array
{
    foreach (iterator_to_array($x->query('//script|//style|//noscript')) as $s) $s->parentNode->removeChild($s);
    $body = $x->query('//body')->item(0);
    $lines = $body ? array_column(page_lines($body, $at), 0) : [];
    $desc = trim(preg_replace('/\s+/u', ' ', html_entity_decode((string)$x->evaluate('string(//meta[@name="description" or @name="Description"]/@content)'), ENT_QUOTES | ENT_HTML5)));
    return $desc === '' ? $lines : [$desc, '', ...$lines];
}

/** The pages on a pub's site worth reading after the first: up to three about music and what's on, and two about sport and food. */
function site_more(DOMXPath $x, string $at): array
{
    $host = site_name($at);
    $path = (string)parse_url($at, PHP_URL_PATH);
    // A pub with one page on a chain's or hotel's site: only the pages under its own, or we'd read about another branch.
    $under = preg_match('#^/?((home|index)(\.\w+)?/?)?$#i', $path) ? '' : rtrim(preg_replace('/\.\w+$/', '', $path), '/') . '/';
    $music = $other = [];
    foreach ($x->query('//a[@href]') as $a) {
        $to = preg_replace('/#.*$/', '', page_url($a->getAttribute('href'), $at));
        if ($to === '' || $to === $at || site_name($to) !== $host || preg_match('/\.(pdf|jpe?g|png|webp|docx?)$/i', $to)) continue;
        $p = (string)parse_url($to, PHP_URL_PATH);
        if ($under !== '' && !str_starts_with($p, $under)) continue;
        $about = substr($p, strlen($under)) . ' ' . $a->textContent;
        if (preg_match('/music|trad|session|what-?s-?on|entertainment|events?\b|gigs?\b|live/i', $about)) $music[$to] = 1;
        elseif (preg_match('/sport|match|\bgaa\b/i', $about)) $other['sport'] ??= $to;
        elseif (preg_match('/food|menu|\beat\b|dining|kitchen|lunch/i', $about) && !preg_match('/drink|cocktail|wine|whiske?y/i', $about)) $other['food'] ??= $to;
    }
    return [...array_slice(array_keys($music), 0, 3), ...array_values($other)];
}

/** May we read this page? (the site's robots.txt, for every crawler) */
function session_allowed(string $url, array &$robots): bool
{
    $p = parse_url($url);
    $host = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '');
    if (!isset($robots[$host])) {
        $robots[$host] = [];
        try { [, $txt] = page_get("$host/robots.txt"); } catch (RuntimeException) { $txt = ''; }
        $mine = $last = false;
        foreach (preg_split('/\R/', $txt) as $l) {
            if (preg_match('/^\s*user-agent:\s*(\S+)/i', $l, $m)) { $mine = ($last && $mine) || $m[1] === '*'; $last = true; continue; }
            if (preg_match('/^\s*disallow:\s*(\S+)/i', $l, $m) && $mine) $robots[$host][] = $m[1];
            if (trim($l) !== '') $last = false;
        }
    }
    $path = ($p['path'] ?? '/') ?: '/';
    foreach ($robots[$host] as $no) if (preg_match('#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($no, '#')) . '#', $path)) return false;
    return true;
}

/** Looks through some pubs' websites for weekly music, sport and food. Run every 10 minutes by cron; each pub is looked at once a month. */
function sessions_find(callable $log, int $seconds = 240, int $max = 60): int
{
    foreach (session_hand_finds() as [$pid, $dow, $time, $line, $url]) {
        if (isset(live_pubs()[$pid])) session_save($pid, 'trad', (int)$dow, $time, $line, $url);
    }
    $stop = time() + $seconds;
    $done = q('SELECT pub_id, at FROM session_checks')->fetchAll(PDO::FETCH_KEY_PAIR);
    $n = 0;
    $robots = [];
    foreach (session_pubs() as $pid => $url) {
        if (($done[$pid] ?? 0) > now() - SESSION_AGAIN_DAYS * 86400) continue;
        if ($n >= $max || time() > $stop) break;
        $n++;
        // Noted before reading, so a page that breaks the reader isn't tried again every ten minutes.
        q('INSERT OR REPLACE INTO session_checks (pub_id, at) VALUES (?, ?)', [$pid, now()]);
        try {
            if (!session_allowed($url, $robots)) continue;
            [$at, $html] = page_get($url);
            if (!site_is_own($at)) continue;
            $x = page_dom($html);
            $more = site_more($x, $at);
            $pages = [[$at, site_lines($x, $at)]];
            if (!site_is_this_pub($x, $pages[0][1], live_pubs()[$pid]['name'])) { site_facts_save($pid, 'sport', []); site_facts_save($pid, 'food', []); continue; }
            foreach ($more as $to) {
                if (!session_allowed($to, $robots)) continue;
                try { [$at, $html] = page_get($to); $pages[] = [$at, site_lines(page_dom($html), $at)]; } catch (RuntimeException) {}
                usleep(300000);
            }
            foreach (site_read($pid, $pages) as $line) $log($line);
        } catch (RuntimeException) {
        } catch (Throwable $e) { error_log("sessions: $pid: " . $e->getMessage()); }
    }
    return $n;
}

/** Saves what a pub's pages ([[page, its lines], ...]) say about music, sport and food. Gives back a line for the log on each thing found. */
function site_read(string $pid, array $pages): array
{
    $log = [];
    // Trad first: a night that's a session isn't also plain "live music".
    foreach (['trad', 'music'] as $kind) foreach ($pages as [$at, $lines]) foreach (session_read($lines, $kind) as [$dow, $time, $line]) {
        if (session_save($pid, $kind, $dow, $time, $line, $at)) $log[] = "$pid: $kind " . DAYS[$dow] . " $time $line";
    }
    $sports = sport_read($pages, in_array(area_country((string)(live_pubs()[$pid]['region'] ?? ''))[0], ['United States', 'Canada'], true));
    site_facts_save($pid, 'sport', $sports);
    foreach ($sports as $k => [$line]) $log[] = "$pid: $k: $line";
    $food = food_read($pages);
    site_facts_save($pid, 'food', $food ? ['yes' => $food] : []);
    if ($food) $log[] = "$pid: food: " . ($food[0] ?: 'a menu');
    return $log;
}

/** Sessions read by hand, app/session-finds.json. */
function session_hand_finds(): array
{
    return json_decode((string)@file_get_contents(__DIR__ . '/session-finds.json'), true)['finds'] ?? [];
}

/** Keeps a find for the admin. One that's already approved and still on the pub's site counts as checked today. */
function session_save(string $pid, string $kind, int $dow, ?string $time, string $line, string $url): bool
{
    $was = q('SELECT * FROM session_finds WHERE pub_id = ? AND dow = ? AND kind = ?', [$pid, $dow, $kind])->fetch();
    if ($was) {
        if ($was['status'] === 'yes' && $was['found_at'] < now() - 86400 && $line === $was['line'] && $url === $was['url'] && !in_array($url, array_column(session_hand_finds(), 4), true)) {
            q('UPDATE regulars SET checked_at = ? WHERE pub_id = ? AND dow = ? AND kind = ?', [now(), $pid, $dow, $kind]);
            q('UPDATE session_finds SET found_at = ? WHERE id = ?', [now(), $was['id']]);
        }
        return false;
    }
    if ($kind === 'music' && q("SELECT 1 FROM session_finds WHERE pub_id = ? AND dow = ? AND kind = 'trad'", [$pid, $dow])->fetch()) return false;
    $same = $kind === 'music' ? "kind IN ('music', 'trad', 'dj')" : "kind = 'trad'";
    if (q("SELECT 1 FROM regulars WHERE pub_id = ? AND dow = ? AND $same AND checked_at >= ?", [$pid, $dow, fresh_since()])->fetch()) return false;
    q("INSERT INTO session_finds (pub_id, kind, dow, time, line, url, status, found_at) VALUES (?, ?, ?, ?, ?, ?, 'new', ?)", [$pid, $kind, $dow, $time, $line, $url, now()]);
    return true;
}

/** What shows under an approved night: every start time when there are several that day. */
function session_note(string $line): string
{
    if (preg_match('/start at (.+ and .+?)\.$/', $line, $m)) return "Starts at $m[1]. From the pub's website.";
    if (preg_match('/\bweekends?\b/i', $line) && !preg_match('/\b(fri|satur|sun)day/i', $line)) return 'The pub\'s website says at weekends, not which nights. Worth ringing ahead.';
    return "Found on the pub's website. Worth ringing ahead.";
}

/** Admin: GET the finds waiting, POST {id, ok, dow, time} adds one to the site (ok true) or turns it down. */
function session_finds_api(string $method): void
{
    $u = need_user();
    if (!is_admin($u)) fail('Only the admin account can do that.', 403);
    if ($method === 'GET') {
        $pubs = live_pubs();
        $out = [];
        $home = array_flip(array_keys(array_filter($pubs, 'pub_is_home')));
        $rows = q("SELECT * FROM session_finds WHERE status = 'new' ORDER BY kind = 'trad' DESC, pub_id, dow")->fetchAll();
        usort($rows, fn($a, $b) => isset($home[$b['pub_id']]) <=> isset($home[$a['pub_id']])); // the UK and Ireland first
        foreach ($rows as $r) {
            if (!isset($pubs[$r['pub_id']])) continue;
            $p = $pubs[$r['pub_id']];
            $out[] = ['id' => (int)$r['id'], 'pubId' => $r['pub_id'], 'pub' => $p['name'], 'town' => $p['town'] ?? '', 'kind' => $r['kind'], 'home' => isset($home[$r['pub_id']]), 'dow' => (int)$r['dow'], 'time' => $r['time'], 'line' => $r['line'], 'url' => $r['url']];
        }
        $all = session_pubs();
        $done = array_flip(q('SELECT pub_id FROM session_checks')->fetchAll(PDO::FETCH_COLUMN));
        out(['finds' => $out, 'pubs' => count($all), 'searched' => count(array_intersect_key($all, $done)), 'added' => (int)q("SELECT COUNT(*) FROM session_finds WHERE status = 'yes'")->fetchColumn(),
            'sport' => count(array_unique(array_column(site_facts('sport'), 'pub_id'))), 'food' => count(site_facts('food'))]);
    }
    if ($method !== 'POST') fail('Use POST.', 405);
    $b = body();
    $r = q("SELECT * FROM session_finds WHERE id = ? AND status = 'new'", [(int)($b['id'] ?? 0)])->fetch();
    if (!$r) fail('That one has been dealt with already.', 404);
    if (empty($b['ok'])) {
        q("UPDATE session_finds SET status = 'no' WHERE id = ?", [$r['id']]);
        out(['ok' => true]);
    }
    $dow = (int)($b['dow'] ?? $r['dow']);
    if ($dow < 0 || $dow > 6) fail('Pick the day of the week.');
    $time = trim((string)($b['time'] ?? ''));
    if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) fail('The time doesn\'t look right.');
    if (!q('SELECT 1 FROM regulars WHERE pub_id = ? AND kind = ? AND dow = ? AND checked_at >= ?', [$r['pub_id'], $r['kind'], $dow, fresh_since()])->fetch()) {
        q('INSERT INTO regulars (pub_id, user_id, kind, title, dow, time, details, created_at, checked_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$r['pub_id'], $u['id'], $r['kind'], EVENT_KINDS[$r['kind']], $dow, $time ?: null, session_note($r['line']), now(), now()]);
    }
    q("UPDATE session_finds SET status = 'yes' WHERE id = ?", [$r['id']]);
    audit('session-approved', $u, $r['pub_id'], ['dow' => $dow]);
    out(['ok' => true]);
}
