<?php
declare(strict_types=1);

// "Irish acts on tour": upcoming UK and Ireland gigs for the acts in app/irish-acts.json, from two free
// ticket APIs: Ticketmaster Discovery (developer.ticketmaster.com, 5,000 calls a day) and Skiddle
// (skiddle.com/api/join.php). Either key is enough; with both, the same gig from each is merged into one
// listing with both ticket links. deploy/fetch-tours.php runs this once a day from cron and writes
// data/tours.json, which /api/tours serves. Gigs from bands' own tour pages are added by app/tourpages.php.

const TOURS_COUNTRIES = ['GB', 'IE'];
const TOURS_SOURCES = ['ticketmaster' => 'Ticketmaster', 'skiddle' => 'Skiddle'];
// Ticket sites list add-ons as their own events: leave them out.
const TOURS_NOT_A_GIG = '/\b(parking|car park|vip|upgrade|package|meet\s*(&|and)?\s*greet|hospitality|soundcheck|merch|fast\s*track|cloakroom|camping|shuttle|coach|gift voucher)\b/i';

function tours_dir(): string
{
    return dirname(cfg('db_path'));
}
/**
 * The acts to look for. app/irish-acts.json is the starting list; once the admin adds or removes a band on
 * /setup-gigs/, the edited list lives in data/irish-acts.json and is used instead.
 */
function tours_acts_file(): string
{
    return tours_dir() . '/irish-acts.json';
}
function tours_acts(): array
{
    $f = tours_acts_file();
    $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    return is_array($d) && isset($d['acts']) ? $d : json_decode((string)file_get_contents(__DIR__ . '/irish-acts.json'), true);
}
function tours_save_acts(array $acts): void
{
    $base = tours_acts();
    usort($acts, fn($a, $b) => strcasecmp(preg_replace('/^the /i', '', $a['name']), preg_replace('/^the /i', '', $b['name'])));
    tours_write(tours_acts_file(), ['about' => 'Edited on craic.online/setup-gigs/', 'styles' => $base['styles'], 'acts' => array_values($acts)]);
}
/** Possible matches for a name on each ticket site with a key, to pick the right artist when adding a band. */
function tours_lookup(string $name): array
{
    $out = [];
    if ($key = tours_key('ticketmaster')) {
        try {
            $r = tm_get('attractions.json', ['keyword' => $name, 'size' => 8, 'locale' => '*'], $key);
            $out['ticketmaster'] = array_map(fn($a) => [
                'id' => (string)$a['id'], 'name' => (string)($a['name'] ?? ''), 'upcoming' => (int)($a['upcomingEvents']['_total'] ?? 0),
                'genre' => $a['classifications'][0]['genre']['name'] ?? null, 'url' => $a['url'] ?? null,
                'exact' => tours_norm((string)($a['name'] ?? '')) === tours_norm($name),
            ], $r['_embedded']['attractions'] ?? []);
        } catch (RuntimeException $e) { $out['errors']['ticketmaster'] = $e->getMessage(); }
    }
    if ($key = tours_key('skiddle')) {
        try {
            $r = sk_get('artists/', ['name' => $name], $key);
            $out['skiddle'] = array_slice(array_map(fn($a) => [
                'id' => (string)($a['id'] ?? $a['artistid'] ?? ''), 'name' => (string)($a['name'] ?? ''), 'upcoming' => null, 'genre' => null, 'url' => null,
                'exact' => tours_norm((string)($a['name'] ?? '')) === tours_norm($name),
            ], $r['results'] ?? []), 0, 8);
        } catch (RuntimeException $e) { $out['errors']['skiddle'] = $e->getMessage(); }
    }
    return $out;
}

/* ---------- keys (kept only on the server, in data/<source>.json) ---------- */

function tours_key(string $source): ?string
{
    $f = tours_dir() . "/$source.json";
    $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    $k = $j['key'] ?? cfg($source . '_key');
    return $k ? (string)$k : null;
}
function tours_save_key(string $source, string $key): void
{
    $file = tours_dir() . "/$source.json";
    $old = umask(0077);
    $ok = file_put_contents($file, json_encode(['key' => $key, 'at' => time()])) !== false;
    umask($old);
    if (!$ok) throw new RuntimeException('Couldn\'t save the key on the server.');
    @chmod($file, 0600);
}
function tours_any_key(): bool
{
    return (bool)(tours_key('ticketmaster') || tours_key('skiddle'));
}
/** Checks a key with one small request; throws with a plain message if it's refused. */
function tours_check_key(string $source, string $key): void
{
    if ($source === 'ticketmaster') tm_get('attractions.json', ['keyword' => 'Riverdance', 'size' => 1], $key);
    else sk_get('artists/', ['name' => 'Kingfishr'], $key);
}

/* ---------- HTTP ---------- */

/** GET some JSON, at most about 4 calls a second per source, retrying when rate-limited. Never logs the key. */
function tours_http(string $source, string $url): array
{
    static $last = [];
    for ($try = 0; $try < 4; $try++) {
        $wait = 0.26 - (microtime(true) - ($last[$source] ?? 0.0));
        if ($wait > 0) usleep((int)($wait * 1e6));
        $last[$source] = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'craic.online gigs']);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $json = json_decode((string)$body, true);
        $name = TOURS_SOURCES[$source];
        // Skiddle answers 200 with error=1 for a bad key.
        if ($source === 'skiddle' && is_array($json) && !empty($json['error']) && in_array((int)($json['errorcode'] ?? 0), [998, 999, 997], true))
            throw new RuntimeException("Skiddle didn't accept the API key. Check it's the key from skiddle.com/api/join.php.");
        if ($code === 200) return is_array($json) ? $json : [];
        if ($code === 401 || $code === 403) throw new RuntimeException("$name didn't accept the API key. " . ($source === 'ticketmaster'
            ? 'Check it\'s the "Consumer Key" from developer.ticketmaster.com.' : 'Check it\'s the key from skiddle.com/api/join.php.'));
        if ($code === 429 || $code >= 500 || $code === 0) { sleep(2 + 2 * $try); continue; }
        throw new RuntimeException("$name answered $code.");
    }
    throw new RuntimeException(TOURS_SOURCES[$source] . ' kept refusing (too many requests). It will try again tomorrow.');
}
function tm_get(string $path, array $params, string $key): array
{
    return tours_http('ticketmaster', cfg('ticketmaster_url', 'https://app.ticketmaster.com/discovery/v2/') . $path . '?' . http_build_query($params + ['apikey' => $key]));
}
function sk_get(string $path, array $params, string $key): array
{
    return tours_http('skiddle', cfg('skiddle_url', 'https://www.skiddle.com/api/v1/') . $path . '?' . http_build_query($params + ['api_key' => $key]));
}

function tours_norm(string $s): string
{
    $s = mb_strtolower($s);
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', '&' => ' and ', '’' => "'"]);
    $s = preg_replace('/^the\s+/', '', $s);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

/** Finds an act's id on a ticket site by exact name (or the id pinned in irish-acts.json). Cached for 30 days. */
function tours_artist_id(string $source, array $act, string $key, array &$cache): ?string
{
    $pin = $act[$source === 'ticketmaster' ? 'tm' : 'skiddle'] ?? null;
    if ($pin) return (string)$pin;
    $name = $act['name'];
    $c = $cache[$source][$name] ?? null;
    if ($c && $c['at'] > time() - 30 * 86400) return $c['id'];
    $want = tours_norm($name);
    $best = null;
    if ($source === 'ticketmaster') {
        $r = tm_get('attractions.json', ['keyword' => $name, 'size' => 20, 'locale' => '*'], $key);
        foreach ($r['_embedded']['attractions'] ?? [] as $a) {
            if (tours_norm((string)($a['name'] ?? '')) !== $want) continue;
            $n = (int)($a['upcomingEvents']['_total'] ?? 0);
            if (!$best || $n > $best[1]) $best = [(string)$a['id'], $n];
        }
    } else {
        $r = sk_get('artists/', ['name' => $name], $key);
        foreach ($r['results'] ?? [] as $a) {
            if (tours_norm((string)($a['name'] ?? '')) === $want) { $best = [(string)($a['id'] ?? $a['artistid'] ?? ''), 0]; break; }
        }
    }
    $id = $best[0] ?? null;
    $cache[$source][$name] = ['id' => $id ?: null, 'at' => time()];
    return $id ?: null;
}

/* ---------- each source's gigs, in one shape ---------- */

function tm_events(string $id, string $key, string $from, string $to): array
{
    $out = [];
    $page = 0;
    do {
        $r = tm_get('events.json', ['attractionId' => $id, 'size' => 200, 'page' => $page, 'sort' => 'date,asc',
            'startDateTime' => $from . 'T00:00:00Z', 'endDateTime' => $to . 'T23:59:59Z', 'locale' => '*'], $key);
        foreach ($r['_embedded']['events'] ?? [] as $ev) {
            $v = $ev['_embedded']['venues'][0] ?? [];
            $time = $ev['dates']['start']['localTime'] ?? null;
            $out[] = [
                'title' => (string)($ev['name'] ?? ''),
                'date' => $ev['dates']['start']['localDate'] ?? null,
                'time' => $time ? substr($time, 0, 5) : null,
                'venue' => (string)($v['name'] ?? ''),
                'city' => (string)($v['city']['name'] ?? ''),
                'country' => (string)($v['country']['countryCode'] ?? ''),
                'lat' => isset($v['location']['latitude']) ? round((float)$v['location']['latitude'], 5) : null,
                'lon' => isset($v['location']['longitude']) ? round((float)$v['location']['longitude'], 5) : null,
                'url' => (string)($ev['url'] ?? ''),
                'status' => $ev['dates']['status']['code'] ?? 'onsale',
                'id' => 'tm-' . $ev['id'],
            ];
        }
        $page++;
    } while ($page < (int)($r['page']['totalPages'] ?? 1) && $page < 4);
    return $out;
}

function sk_events(string $id, string $key, string $from, string $to): array
{
    $out = [];
    $offset = 0;
    do {
        $r = sk_get('events/search/', ['a' => $id, 'minDate' => $from, 'maxDate' => $to, 'limit' => 100, 'offset' => $offset, 'description' => 1], $key);
        $results = $r['results'] ?? [];
        foreach ($results as $ev) {
            $v = $ev['venue'] ?? [];
            $start = (string)($ev['startdate'] ?? '');
            $time = preg_match('/T(\d\d:\d\d)/', $start, $m) ? $m[1] : (($ev['openingtimes']['doorsopen'] ?? '') ?: null);
            $country = strtoupper((string)($v['country'] ?? 'GB'));
            $out[] = [
                'title' => html_entity_decode((string)($ev['eventname'] ?? ''), ENT_QUOTES),
                'date' => $ev['date'] ?? (substr($start, 0, 10) ?: null),
                'time' => $time && $time !== '00:00' ? substr($time, 0, 5) : null,
                'venue' => html_entity_decode((string)($v['name'] ?? ''), ENT_QUOTES),
                'city' => (string)($v['town'] ?? ''),
                'country' => $country === 'UK' ? 'GB' : ($country ?: 'GB'),
                'lat' => isset($v['latitude']) && $v['latitude'] !== '' ? round((float)$v['latitude'], 5) : null,
                'lon' => isset($v['longitude']) && $v['longitude'] !== '' ? round((float)$v['longitude'], 5) : null,
                'url' => (string)($ev['link'] ?? ''),
                'status' => !empty($ev['cancelled']) && $ev['cancelled'] !== '0' ? 'cancelled' : 'onsale',
                'id' => 'sk-' . ($ev['id'] ?? md5($start . ($v['name'] ?? ''))),
            ];
        }
        $offset += 100;
    } while (count($results) === 100 && $offset < 400);
    return $out;
}

/** The same gig on both sites: same act, same day, venues within 1.5 km or with the same name. */
function tours_same_gig(array $a, array $b): bool
{
    if ($a['date'] !== $b['date']) return false;
    if (tours_norm($a['venue']) !== '' && tours_norm($a['venue']) === tours_norm($b['venue'])) return true;
    if ($a['lat'] === null || $b['lat'] === null) return tours_norm($a['city']) === tours_norm($b['city']);
    $km = hypot(($a['lat'] - $b['lat']) * 111.32, ($a['lon'] - $b['lon']) * 111.32 * cos(deg2rad($a['lat'])));
    return $km < 1.5;
}

/** Fetch every act's dates from each site with a key and write data/tours.json. Returns a short summary. */
function tours_fetch(?callable $log = null): array
{
    $keys = array_filter(['ticketmaster' => tours_key('ticketmaster'), 'skiddle' => tours_key('skiddle')]);
    if (!$keys) throw new RuntimeException('No ticket site keys yet. Add one at craic.online/setup-gigs/.');
    $log ??= fn() => null;
    $dir = tours_dir();
    $cacheFile = "$dir/tours-artists.json";
    $cache = is_file($cacheFile) ? (json_decode((string)file_get_contents($cacheFile), true) ?: []) : [];
    $list = tours_acts();
    $from = date('Y-m-d');
    $to = ((int)date('Y') + 1) . '-12-31'; // through the end of next year
    $events = [];
    $found = array_fill_keys(array_keys($keys), 0);
    $missing = [];
    $errors = [];
    foreach ($list['acts'] as $act) {
        $mine = [];
        $onAny = false;
        foreach ($keys as $source => $key) {
            if (isset($errors[$source])) continue;
            try {
                $id = tours_artist_id($source, $act, $key, $cache);
                if (!$id) continue;
                $onAny = true;
                $gigs = $source === 'ticketmaster' ? tm_events($id, $key, $from, $to) : sk_events($id, $key, $from, $to);
            } catch (RuntimeException $e) {
                // A refused key stops that site for this run; the other site carries on.
                $errors[$source] = $e->getMessage();
                continue;
            }
            foreach ($gigs as $g) {
                if (!$g['date'] || $g['status'] === 'cancelled' || !in_array($g['country'], TOURS_COUNTRIES, true)) continue;
                if (preg_match(TOURS_NOT_A_GIG, $g['title'])) continue;
                $ticket = ['source' => TOURS_SOURCES[$source], 'url' => $g['url']];
                $same = null;
                foreach ($mine as $i => $m) if (tours_same_gig($m, $g)) { $same = $i; break; }
                if ($same !== null) {
                    // Already listed (from the other site, or twice on this one): add the ticket link if it's new.
                    if ($g['url'] && !in_array($ticket['source'], array_column($mine[$same]['tickets'], 'source'), true)) $mine[$same]['tickets'][] = $ticket;
                    foreach (['lat', 'lon', 'time'] as $f) $mine[$same][$f] ??= $g[$f];
                    continue;
                }
                $found[$source]++;
                $mine[] = [
                    'id' => $g['id'], 'act' => $act['name'], 'style' => $act['style'], 'title' => $g['title'] ?: $act['name'],
                    'date' => $g['date'], 'time' => $g['time'], 'venue' => $g['venue'], 'city' => $g['city'], 'country' => $g['country'],
                    'lat' => $g['lat'], 'lon' => $g['lon'], 'status' => $g['status'],
                    'tickets' => $g['url'] ? [$ticket] : [],
                ];
            }
        }
        if (!$onAny) $missing[] = $act['name'];
        foreach ($mine as &$m) $m['url'] = $m['tickets'][0]['url'] ?? ''; // the app's 0.7.0 reads one link
        unset($m);
        array_push($events, ...$mine);
        $log("{$act['name']}: " . count($mine));
    }
    if (count($errors) === count($keys)) throw new RuntimeException(implode(' ', $errors));
    usort($events, fn($a, $b) => [$a['date'], $a['time'] ?? '', $a['act']] <=> [$b['date'], $b['time'] ?? '', $b['act']]);
    tours_write("$dir/tours-sites.json", ['updated' => time(), 'styles' => $list['styles'], 'events' => $events]);
    tours_write($cacheFile, $cache);
    $events = tours_publish();
    $summary = ['ok' => true, 'at' => time(), 'gigs' => count($events), 'acts' => count($list['acts']),
        'actsWithGigs' => count(array_unique(array_column($events, 'act'))), 'bySource' => $found,
        'notFound' => $missing, 'errors' => $errors];
    tours_write("$dir/tours-status.json", $summary);
    return $summary;
}

function tours_write(string $file, array $data): void
{
    $tmp = $file . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    rename($tmp, $file);
}

function tours_status(): array
{
    $f = tours_dir() . '/tours-status.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}
