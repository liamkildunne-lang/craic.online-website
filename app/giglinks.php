<?php
declare(strict_types=1);

// Makes each gig's ticket link open that show's own page. Bands often link to a venue's front page, to every date
// they're playing, or to a page that has since gone. Every night (deploy/fetch-tours.php) those links are followed
// to look for the show itself, and a new link is only used once the page has the band and the date on it.
// app/gig-links.json holds ones found and checked by hand. What the search finds is in data/tour-links.json.
// Links the admin changes (data/tour-fixes.json) win over all of this.

/** Somewhere that never sells the ticket: maps, clips, music and social sites, and news stories. */
function gig_link_wrong(string $url): bool
{
    return (bool)preg_match('#google\.[a-z.]+/maps|maps\.(google|apple)|goo\.gl/maps|soundclip|\.(mp3|jpe?g|png|webp)(\?|$)|//([a-z0-9-]+\.)*((music|itunes|podcasts)\.(apple|amazon)|spotify|youtube|youtu|facebook|instagram|twitter|x|tiktok|soundcloud|bandcamp|deezer|tidal|wikipedia)\.[a-z.]+(/|$)|/(latest-)?news[a-z]*(\.php|/)|/(blog|press)/#i', $url);
}

/** The same link without tracking and preview bits. '' if it isn't somewhere to buy a ticket at all. */
function gig_link_clean(string $url): string
{
    if (gig_link_wrong($url)) return '';
    [$base, $query] = explode('?', $url, 2) + [1 => ''];
    if ($query === '') return rtrim($url, '?');
    $preview = (bool)preg_match('/(^|&)preview=/', $query);
    $keep = array_filter(explode('&', preg_replace('/#.*$/', '', $query)), fn($p) => $p !== '' && !preg_match('/^(utm_|_ga|_gl|fbclid|gclid|queueittoken|x-craft-|preview|presale$|presale=|platform=)/i', $p)
        && !($preview && preg_match('/^v=/', $p)) && !(str_contains($query, 'x-craft-preview') && str_starts_with($p, 'token=')));
    return $base . ($keep ? '?' . implode('&', $keep) : '');
}

/** Why a link doesn't go to the show itself: 'front' (a site's front page), 'list' (all of a band's dates), 'gone' (a dead end), or null if it looks right. */
function gig_link_vague(string $url, string $source = ''): ?string
{
    $path = trim((string)parse_url($url, PHP_URL_PATH), '/');
    $query = (string)parse_url($url, PHP_URL_QUERY);
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if (str_contains($url, '/event/unavailable/') || preg_match('#/EntaWebGateway/|/EntaWebHtmlSeatPlan/HtmlSeatPlan\.aspx$#i', $url)) return 'gone';
    if (str_contains($host, 'ticketmaster.') && !str_contains("/$path", '/event/')) return 'list';
    if ($query === '' && preg_match('#^(|home|index\.(html?|php)|en)$#i', $path)) return 'front';
    if ($source === PAGE_SOURCE) return preg_match('#(^|/)[^/]*(tour|dates|gigs?|live|concerts|shows|events)[^/]*(\.\w+)?$#i', $path) ? 'list' : null;
    return null;
}

function gig_link_key(array $e): string { return tours_norm((string)$e['act']) . '|' . $e['date']; }

/** Checked by hand: [key => url]. */
function gig_link_known(): array
{
    static $known = null;
    if ($known === null) {
        $known = [];
        foreach (json_decode((string)file_get_contents(__DIR__ . '/gig-links.json'), true)['links'] as [$act, $date, $url]) $known[gig_link_key(['act' => $act, 'date' => $date])] = $url;
    }
    return $known;
}
/** What the nightly search found: [key => ['url' => found or '', 'from' => the link it started from, 'at' => time]]. */
function gig_link_found(): array
{
    $f = tours_dir() . '/tour-links.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}

/** Puts the best links on a list of gigs. A gig left with a link that isn't the show's own page gets 'vague'. */
function gig_links_apply(array $events): array
{
    $known = gig_link_known();
    $found = gig_link_found();
    $sites = array_column(array_map(fn($act, $p) => [$act, $p['url'] ?? ''], array_keys($all = pages_all()), $all), 1, 0);
    $times = gig_times();
    foreach ($events as &$e) {
        $e['time'] = $e['time'] ?? $times[gig_link_key($e)]['time'] ?? null;
        $tickets = ($e['tickets'] ?? []) ?: (($e['url'] ?? '') !== '' ? [['source' => page_ticket_name($e['url']), 'url' => $e['url']]] : []);
        $good = $poor = [];
        foreach ($tickets as $t) {
            if (($t['url'] = gig_link_clean((string)$t['url'])) === '') continue;
            $why = gig_link_vague($t['url'], (string)$t['source']);
            if ($why) $poor[] = $t + ['vague' => $why]; else $good[] = $t;
        }
        // Nowhere to buy a ticket: the band's own list of dates is the next best thing.
        if (!$good && !$poor && str_starts_with($sites[$e['act']] ?? '', 'https://')) $poor[] = ['source' => PAGE_SOURCE, 'url' => $sites[$e['act']], 'vague' => 'list'];
        $k = gig_link_key($e);
        $better = $known[$k] ?? gig_link_clean($found[$k]['url'] ?? '');
        if (!$good && $better !== '') $good[] = ['source' => page_ticket_name($better), 'url' => $better];
        if (!$good && $poor) {
            // Say where it goes rather than promise tickets.
            foreach ($poor as &$t) if ($t['vague'] !== 'list' && $t['source'] === 'Box office') $t['source'] = "Venue's site";
            unset($t);
            $e['vague'] = $poor[0]['vague'];
        }
        $e['tickets'] = array_map(fn($t) => ['source' => $t['source'], 'url' => $t['url']], $good ?: $poor);
        $e['url'] = $e['tickets'][0]['url'] ?? '';
    }
    return $events;
}

/** Nightly: looks for the show's own page for every gig without one. Ones it can't find are tried again after three days. */
function gig_links_refresh(callable $log, int $seconds = 420): void
{
    $stop = time() + $seconds;
    $events = json_decode((string)@file_get_contents(tours_dir() . '/tours.json'), true)['events'] ?? [];
    $today = date('Y-m-d');
    $keys = array_map('gig_link_key', $events);
    $all = array_intersect_key(gig_link_found(), array_flip($keys));
    $pages = [];
    foreach (gig_links_apply($events) as $i => $e) {
        $k = $keys[$i];
        if (empty($e['vague']) || $e['date'] < $today || ($all[$k]['at'] ?? 0) > time() - 3 * 86400) continue;
        if (time() > $stop) break;
        $url = '';
        foreach ($e['tickets'] as $t) {
            try { $url = (string)gig_link_search($t['url'], $e, $pages); } catch (Throwable $x) { error_log("gig links: {$e['act']}: " . $x->getMessage()); }
            if ($url !== '') break;
        }
        $all[$k] = ['url' => $url, 'from' => $e['url'], 'at' => time()];
        tours_write(tours_dir() . '/tour-links.json', $all);
        $log("link for {$e['act']} {$e['date']}: " . ($url ?: 'not found'));
    }
}

/** Start times read off the shows' own pages: data/tour-times.json, [key => ['time' => '19:30' or null, 'at' => looked]]. */
function gig_times(): array
{
    $f = tours_dir() . '/tour-times.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}

/** Nightly: opens the page of each gig that has no start time and looks for one. Tried again every two weeks. */
function gig_times_refresh(callable $log, int $seconds = 300): void
{
    $stop = time() + $seconds;
    $events = json_decode((string)@file_get_contents(tours_dir() . '/tours.json'), true)['events'] ?? [];
    $all = array_intersect_key(gig_times(), array_flip(array_map('gig_link_key', $events)));
    $pages = [];
    foreach (gig_links_apply($events) as $e) {
        $k = gig_link_key($e);
        if ($e['time'] || $e['date'] < date('Y-m-d') || $e['url'] === '' || !empty($e['vague']) || ($all[$k]['at'] ?? 0) > time() - 14 * 86400) continue;
        if (time() > $stop) break;
        $time = null;
        try {
            if ($page = gig_link_page($e['url'], $pages)) $time = gig_time_on($page[1], $page[0], $e);
        } catch (Throwable $x) { error_log("gig times: {$e['act']}: " . $x->getMessage()); }
        $all[$k] = ['time' => $time, 'at' => time()];
        tours_write(tours_dir() . '/tour-times.json', $all);
        if ($time) $log("time for {$e['act']} {$e['date']}: $time");
    }
}

/** The start time a page gives for this gig, or null. Never a guess: it has to go with the right day. */
function gig_time_on(string $html, string $at, array $e): ?string
{
    foreach (gig_link_events($html) as [$date, , , $start]) {
        if ($date !== $e['date'] || !preg_match('/T(\d\d):(\d\d)/', $start, $m)) continue;
        // "Z" is often written for local time, but by the rules it's an hour out in summer.
        $t = str_ends_with($start, 'Z') ? (new DateTime($start))->setTimezone(new DateTimeZone('Europe/London'))->format('H:i') : "$m[1]:$m[2]";
        if ($t >= '11:00') return $t;
    }
    $memory = [];
    foreach (page_read($html, $at, $e['act'], date('Y-m-d'), $memory) as $g) if ($g['date'] === $e['date'] && ($g['time'] ?? '') >= '11:00') return $g['time'];
    return null;
}

/** A page's [address, html], read once a run; null if it can't be. */
function gig_link_page(string $url, array &$pages): ?array
{
    if (!array_key_exists($url, $pages)) {
        try { $pages[$url] = page_get($url); } catch (RuntimeException) { $pages[$url] = null; }
    }
    return $pages[$url];
}

/** Follows a link that isn't the show's own page to one that is, or null. */
function gig_link_search(string $url, array $e, array &$pages): ?string
{
    $p = parse_url($url);
    if (empty($p['host'])) return null;
    $https = fn(string $u) => preg_replace('#^http://#i', 'https://', $u);
    $starts = [$url];
    if (gig_link_vague($url) === 'gone') return null;
    $day = date('d-m-Y', strtotime($e['date']));
    $act = str_replace(' ', '', tours_norm($e['act']));
    $site = preg_replace('/^www\./', '', strtolower($p['host']));
    $tried = 0;
    $seen = $lists = [];
    while ($starts) {
        $page = gig_link_page(array_shift($starts), $pages);
        if (!$page) continue;
        [$at, $html] = $page;
        // Ticketmaster puts the day in the address of most shows, and the rest are in the page's event data.
        if (str_contains($site, 'ticketmaster.')) {
            if (preg_match('#https?:(?:\\\\?/){2}www\.ticketmaster\.(?:ie|co\.uk)\\\\?/[a-z0-9-]*' . $day . '\\\\?/event\\\\?/[0-9A-Z]{12,20}#i', $html, $m)) return $https(stripslashes($m[0]));
        }
        foreach (gig_link_events($html) as [$date, $link, $name]) {
            if ($date === $e['date'] && $link !== '' && str_contains(str_replace(' ', '', tours_norm($name)), $act) && !gig_link_vague($link = $https(page_url($link, $at)))) return $link;
        }
        if (str_contains($site, 'ticketmaster.')) return null;
        $x = page_dom($html);
        $mine = [];
        foreach ($x->query('//a[@href]') as $a) {
            $to = preg_replace('/#.*$/', '', page_url($a->getAttribute('href'), $at));
            if ($to === '' || isset($seen[$to])) continue;
            $h = preg_replace('/^www\./', '', strtolower((string)parse_url($to, PHP_URL_HOST)));
            $words = str_replace(' ', '', tours_norm($a->textContent . ' ' . $a->getAttribute('title') . ' ' . $a->getAttribute('aria-label') . ' ' . rawurldecode((string)parse_url($to, PHP_URL_PATH))));
            if (str_contains($words, $act)) { $seen[$to] = 1; if (!preg_match('#/(news|latest-news|blog|press|tag|category)/#i', $to)) $mine[] = $to; }
            elseif ($h === $site && count($lists) < 4 && preg_match('#(^|[/_-])(whats-?on|what-s-on|events?|shows?|gigs?|concerts?|calendar|programme|box-?office|all-events-listing|upcoming[a-z-]*)([/_.-]|$)#i', (string)parse_url($to, PHP_URL_PATH))) {
                $seen[$to] = 1;
                $lists[] = $to;
                $starts[] = $to;
            }
        }
        foreach ($mine as $to) {
            if (++$tried > 8) return null;
            if (gig_link_wrong($to) || gig_link_vague($https($to)) || preg_match('#/([a-z]+-)?(tour|tour-?dates|dates|gigs?|live|concerts?|shows?|events?)(\.\w+)?/?$#i', (string)parse_url($to, PHP_URL_PATH))) continue; // another list of dates
            if (gig_check_link($https($to), $e)['ok']) return $https($to);
        }
        // Most small venues' sites can be searched for the band's name.
        if (!isset($seen['search'])) { $seen['search'] = 1; $starts[] = "{$p['scheme']}://{$p['host']}/?s=" . rawurlencode($e['act']); }
    }
    return null;
}

/** The shows in a page's event data: [[date, address, name], ...]. */
function gig_link_events(string $html): array
{
    $out = [];
    preg_match_all('#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#is', $html, $m);
    foreach ($m[1] as $json) {
        $walk = function ($v) use (&$walk, &$out) {
            if (!is_array($v)) return;
            if (is_string($v['startDate'] ?? null)) {
                $who = array_filter(array_map(fn($p) => is_array($p) ? ($p['name'] ?? '') : '', isset($v['performer']['name']) ? [$v['performer']] : (array)($v['performer'] ?? [])), 'is_string');
                $out[] = [substr($v['startDate'], 0, 10), is_string($v['url'] ?? null) ? $v['url'] : '', (is_string($v['name'] ?? null) ? $v['name'] : '') . ' ' . implode(' ', $who), $v['startDate']];
            }
            foreach ($v as $x) $walk($x);
        };
        $walk(json_decode(trim($json), true));
    }
    return $out;
}
