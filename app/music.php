<?php
declare(strict_types=1);

// The music page on Craic Track: tour gigs, gigs in the pubs and weekly sessions in one list (GET /api/music), following a
// band by email (/api/follows), and trad sessions found on pubs' own websites for the admin to approve (/api/session-finds).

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
    return ['blurb' => $all[$name]['blurb'] ?? '', 'spotify' => $all[$name]['spotify'] ?? '', 'late' => !empty($all[$name]['late'])];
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

/** POST /api/tours/acts/about {name, blurb, spotify} (admin). */
function act_info_save(array $u, string $name, array $b): array
{
    $blurb = trim(preg_replace('/\s+/', ' ', (string)($b['blurb'] ?? '')));
    if (mb_strlen($blurb) > 500) fail('Keep the blurb under 500 characters.');
    $spotify = trim((string)($b['spotify'] ?? ''));
    if ($spotify !== '') {
        if (!preg_match('#^https://open\.spotify\.com/(?:intl-\w+/)?artist/([A-Za-z0-9]{22})\b#', $spotify, $m)) fail('That isn\'t an artist link. In Spotify, open the artist, tap Share, then Copy link.');
        $spotify = "https://open.spotify.com/artist/$m[1]";
    }
    $f = tours_dir() . '/act-info.json';
    $all = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $all[$name] = ['blurb' => $blurb, 'spotify' => $spotify];
    tours_write($f, $all);
    audit('act-about-changed', $u, $name);
    return ['ok' => true, 'blurb' => $blurb, 'spotify' => $spotify];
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
            . '<p class="small muted" style="margin-bottom:0"><a href="/track/?tab=music">See the music page</a></p></div></main></body></html>');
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
    $text = "Hi $first,\n\nNew on Craic Track from your favourites:\n";
    $rows = '';
    foreach (array_slice($gigs, 0, 30) as $e) {
        $when = date('l j F Y', strtotime($e['date'])) . ($e['time'] ? ", {$e['time']}" : '');
        $buy = gig_on_sale($e) ? 'Get tickets' : 'See the show';
        $link = str_starts_with((string)$e['url'], 'https://') ? $e['url'] : "$base/track/?tab=music";
        $text .= "\n{$e['act']}\n$when\n{$e['venue']}, {$e['city']}\n$buy: $link\n";
        $rows .= '<p style="font-size:15px;line-height:1.5;margin:0 0 16px"><strong style="font-family:Georgia,serif;font-size:18px">' . $h($e['act']) . '</strong><br>' . $h($when) . '<br>' . $h("{$e['venue']}, {$e['city']}") . '<br><a href="' . $h($link) . '" style="color:#1f6b4f;font-weight:bold">' . $buy . '</a></p>';
    }
    $text .= "\n--\nYou're getting this because " . implode(', ', $acts) . (count($acts) > 1 ? ' are' : ' is') . " in your favourites on Craic Track.\nChange your favourites: $base/track/?tab=music&view=favourites\nStop these emails: $stop\n";
    $html = '<!doctype html><html><body style="margin:0;background:#f5ebd7;font-family:Arial,Helvetica,sans-serif;color:#1a1410"><table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 12px">'
        . '<table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:12px;overflow:hidden"><tr><td style="background:#0b3d2e;color:#fff;padding:18px 24px;font-size:20px;font-weight:bold;font-family:Georgia,serif">craic<span style="color:#e2bf45">.</span>online</td></tr>'
        . '<tr><td style="padding:24px"><p style="font-size:15px;margin:0 0 18px">Hi ' . $h($first) . ', new on Craic Track from your favourites:</p>' . $rows . '</td></tr>'
        . '<tr><td style="padding:14px 24px;background:#f5ebd7;font-size:12px;line-height:1.5;color:#6b5e4e">You\'re getting this because ' . $h(implode(', ', $acts)) . (count($acts) > 1 ? ' are' : ' is') . ' in your favourites on Craic Track. <a href="' . $h("$base/track/?tab=music&view=favourites") . '" style="color:#6b5e4e">Change your favourites</a> · <a href="' . $h($stop) . '" style="color:#6b5e4e">Stop these emails</a></td></tr></table></td></tr></table></body></html>';
    return send_mail($user['email'], $subject, $text, $html, null, ["List-Unsubscribe: <$stop>", 'List-Unsubscribe-Post: List-Unsubscribe=One-Click']);
}

/* ---------- trad sessions on pubs' websites ---------- */

const SESSION_AGAIN_DAYS = 30;
const SESSION_BOT = 'craic.online sessions (+https://craic.online)';

/** UK and Ireland pubs with a website of their own: [id => address]. */
function session_pubs(): array
{
    $own = q("SELECT pub_id, website FROM pub_contacts WHERE website IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
    $hidden = hidden_pubs();
    $out = [];
    foreach (live_pubs() as $id => $p) {
        $url = (string)($own[$id] ?? $p['website'] ?? '');
        if ($url === '' || isset($hidden[$id]) || preg_match('#//([\w-]+\.)*(facebook|instagram|twitter|x|tripadvisor|google|youtube|linktr)\.#i', $url)) continue;
        if (!preg_match('#^https?://#i', $url)) $url = "https://$url";
        $country = area_country((string)($p['region'] ?? ''))[0];
        if (in_array($country, ['Ireland', 'Northern Ireland', 'England', 'Scotland', 'Wales'], true)) $out[$id] = $url;
    }
    return $out;
}

/** Trad sessions in a page's lines: [[day 0-6, time or null, the words], ...]. Needs "trad" or "Irish" music and a weekly day together. */
function session_read(array $lines): array
{
    $names = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    $day = '(mon|tues|wednes|thurs|fri|satur|sun)day';
    $what = '/\b(trad(itional)?(?!\s+(sunday|roast|food|fare|pub|breakfast))|irish)\b[^.|]{0,30}\b(sessions?|music)\b|\bseisi(ú|u)n\b|\btrad\b[^.|]{0,20}\b(nights?|every)\b|\bsessions?\b[^.|]{0,20}\btrad\b/iu';
    $out = [];
    foreach ($lines as $i => $s) {
        if (mb_strlen($s) > 600 || !preg_match($what, $s)) continue;
        foreach (preg_match("/\\b{$day}s?\\b|every night|nightly|(7|seven) (nights|days)/i", $s) ? [$s] : array_filter([$lines[$i - 1] ?? '', $lines[$i + 1] ?? ''], fn($n) => mb_strlen($n) < 60) as $near) {
            $all = $near === $s ? $s : "$near: $s";
            // One sentence at a time, so "Quiz on Monday. Trad session every Thursday" is only Thursday.
            foreach ($near === $s ? preg_split('/(?<=[.!?])\s+|\s[|•]\s/u', $s) : [$all] as $bit) {
                if (!preg_match($what, $bit)) continue;
                // A named date is a one-off, not every week.
                if (preg_match("/\\b{$day}s?,?\\s+(the\\s+)?\\d{1,2}(st|nd|rd|th)?\\b(?!\\s*([:.]\\d\\d|\\s*(am|pm|-|–|to)))|\\b\\d{1,2}(st|nd|rd|th)\\b/i", $bit)) continue;
                if (preg_match('/\b(first|second|third|last|1st|2nd|3rd) ' . $day . '|monthly|once a month|fortnight|every (other|second)|alternat/i', $bit)) continue;
                $days = [];
                if (preg_match('/\b(every night|nightly|(7|seven) (nights|days))\b/i', $bit)) $days = range(0, 6);
                elseif (preg_match("/\\b($day)s?\\s*(to|-|–|through|until)\\s*($day)s?\\b/i", $bit, $m)) {
                    for ($d = (int)array_search(strtolower($m[1]), $names, true), $to = (int)array_search(strtolower($m[4]), $names, true), $n = 0; $n < 7; $n++) { $days[] = ($d + $n) % 7; if (($d + $n) % 7 === $to) break; }
                } elseif (preg_match_all("/\\b($day)s?\\b/i", $bit, $m)) $days = array_map(fn($x) => (int)array_search(strtolower($x), $names, true), $m[1]);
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

/** Looks through some pubs' websites for weekly trad sessions. Run every 10 minutes by cron; each pub is looked at once a month. */
function sessions_find(callable $log, int $seconds = 240, int $max = 60): int
{
    foreach (json_decode((string)@file_get_contents(__DIR__ . '/session-finds.json'), true)['finds'] ?? [] as [$pid, $dow, $time, $line, $url]) {
        if (isset(live_pubs()[$pid])) session_save($pid, (int)$dow, $time, $line, $url);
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
            $pages = [page_get($url)];
            $x = page_dom($pages[0][1]);
            $host = preg_replace('/^www\./', '', strtolower((string)parse_url($pages[0][0], PHP_URL_HOST)));
            $more = [];
            foreach ($x->query('//a[@href]') as $a) {
                $to = preg_replace('/#.*$/', '', page_url($a->getAttribute('href'), $pages[0][0]));
                if ($to === '' || $to === $pages[0][0] || preg_replace('/^www\./', '', strtolower((string)parse_url($to, PHP_URL_HOST))) !== $host) continue;
                if (preg_match('/music|trad|session|what-?s-?on|entertainment|events?\b|gigs?\b|live/i', parse_url($to, PHP_URL_PATH) . ' ' . $a->textContent)) $more[$to] = 1;
            }
            foreach (array_slice(array_keys($more), 0, 3) as $to) {
                if (!session_allowed($to, $robots)) continue;
                try { $pages[] = page_get($to); } catch (RuntimeException) {}
                usleep(300000);
            }
            foreach ($pages as [$at, $html]) {
                $d = page_dom($html);
                foreach (iterator_to_array($d->query('//script|//style|//noscript')) as $s) $s->parentNode->removeChild($s);
                $body = $d->query('//body')->item(0);
                foreach ($body ? session_read(array_column(page_lines($body, $at), 0)) : [] as [$dow, $time, $line]) {
                    if (session_save($pid, $dow, $time, $line, $at)) $log("$pid: " . DAYS[$dow] . " $time $line");
                }
            }
        } catch (RuntimeException) {
        } catch (Throwable $e) { error_log("sessions: $pid: " . $e->getMessage()); }
    }
    return $n;
}

/** Keeps a find for the admin. One that's already approved and still on the pub's site counts as checked today. */
function session_save(string $pid, int $dow, ?string $time, string $line, string $url): bool
{
    $was = q('SELECT * FROM session_finds WHERE pub_id = ? AND dow = ?', [$pid, $dow])->fetch();
    if ($was) {
        if ($was['status'] === 'yes' && $was['found_at'] < now() - 86400 && $line === $was['line'] && $url === $was['url'] && !in_array($url, array_column(json_decode((string)@file_get_contents(__DIR__ . '/session-finds.json'), true)['finds'] ?? [], 4), true)) {
            q("UPDATE regulars SET checked_at = ? WHERE pub_id = ? AND dow = ? AND kind = 'trad'", [now(), $pid, $dow]);
            q('UPDATE session_finds SET found_at = ? WHERE id = ?', [now(), $was['id']]);
        }
        return false;
    }
    if (q("SELECT 1 FROM regulars WHERE pub_id = ? AND dow = ? AND kind = 'trad' AND checked_at >= ?", [$pid, $dow, fresh_since()])->fetch()) return false;
    q("INSERT INTO session_finds (pub_id, dow, time, line, url, status, found_at) VALUES (?, ?, ?, ?, ?, 'new', ?)", [$pid, $dow, $time, $line, $url, now()]);
    return true;
}

/** What shows under an approved session: every start time when there are several that day. */
function session_note(string $line): string
{
    return preg_match('/start at (.+ and .+?)\.$/', $line, $m) ? "Starts at $m[1]. From the pub's website." : "Found on the pub's website. Worth ringing ahead.";
}

/** Admin: GET the finds waiting, POST {id, ok, dow, time} adds one to the site (ok true) or turns it down. */
function session_finds_api(string $method): void
{
    $u = need_user();
    if (!is_admin($u)) fail('Only the admin account can do that.', 403);
    if ($method === 'GET') {
        $pubs = live_pubs();
        $out = [];
        foreach (q("SELECT * FROM session_finds WHERE status = 'new' ORDER BY pub_id, dow") as $r) {
            if (!isset($pubs[$r['pub_id']])) continue;
            $p = $pubs[$r['pub_id']];
            $out[] = ['id' => (int)$r['id'], 'pubId' => $r['pub_id'], 'pub' => $p['name'], 'town' => $p['town'] ?? '', 'dow' => (int)$r['dow'], 'time' => $r['time'], 'line' => $r['line'], 'url' => $r['url']];
        }
        $all = session_pubs();
        $done = array_flip(q('SELECT pub_id FROM session_checks')->fetchAll(PDO::FETCH_COLUMN));
        out(['finds' => $out, 'pubs' => count($all), 'searched' => count(array_intersect_key($all, $done)), 'added' => (int)q("SELECT COUNT(*) FROM session_finds WHERE status = 'yes'")->fetchColumn()]);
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
    if (!q("SELECT 1 FROM regulars WHERE pub_id = ? AND kind = 'trad' AND dow = ? AND checked_at >= ?", [$r['pub_id'], $dow, fresh_since()])->fetch()) {
        q('INSERT INTO regulars (pub_id, user_id, kind, title, dow, time, details, created_at, checked_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$r['pub_id'], $u['id'], 'trad', EVENT_KINDS['trad'], $dow, $time ?: null, session_note($r['line']), now(), now()]);
    }
    q("UPDATE session_finds SET status = 'yes' WHERE id = ?", [$r['id']]);
    audit('session-approved', $u, $r['pub_id'], ['dow' => $dow]);
    out(['ok' => true]);
}
