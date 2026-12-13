<?php
declare(strict_types=1);

// "Irish acts on tour": upcoming UK and Ireland gigs for the acts in app/irish-acts.json, from the
// Ticketmaster Discovery API (free key from developer.ticketmaster.com, 5,000 calls a day).
// deploy/fetch-tours.php runs this once a day from cron and writes data/tours.json, which /api/tours serves.

const TOURS_COUNTRIES = ['GB', 'IE'];
// Ticketmaster lists add-ons as their own events: leave them out.
const TOURS_NOT_A_GIG = '/\b(parking|car park|vip|upgrade|package|meet\s*(&|and)?\s*greet|hospitality|soundcheck|merch|fast\s*track|cloakroom|camping|shuttle|coach)\b/i';

function tours_dir(): string
{
    return dirname(cfg('db_path'));
}
function tours_acts(): array
{
    return json_decode((string)file_get_contents(__DIR__ . '/irish-acts.json'), true);
}
function tm_key(): ?string
{
    $f = tours_dir() . '/ticketmaster.json';
    $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    $k = $j['key'] ?? cfg('ticketmaster_key');
    return $k ? (string)$k : null;
}
function tm_save_key(string $key): void
{
    $file = tours_dir() . '/ticketmaster.json';
    $old = umask(0077);
    $ok = file_put_contents($file, json_encode(['key' => $key, 'at' => time()])) !== false;
    umask($old);
    if (!$ok) throw new RuntimeException('Couldn\'t save the key on the server.');
    @chmod($file, 0600);
}

/** One Ticketmaster call, at most 4 a second, retrying when rate-limited. Never logs the key. */
function tm_get(string $path, array $params, string $key): array
{
    static $last = 0.0;
    $url = cfg('ticketmaster_url', 'https://app.ticketmaster.com/discovery/v2/') . $path . '?' . http_build_query($params + ['apikey' => $key]);
    for ($try = 0; $try < 4; $try++) {
        $wait = 0.26 - (microtime(true) - $last);
        if ($wait > 0) usleep((int)($wait * 1e6));
        $last = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'craic.online tours']);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($code === 200) return json_decode((string)$body, true) ?: [];
        if ($code === 401 || $code === 403) throw new RuntimeException('Ticketmaster didn\'t accept the API key. Check it\'s the "Consumer Key" from developer.ticketmaster.com.');
        if ($code === 429 || $code >= 500 || $code === 0) { sleep(2 + 2 * $try); continue; }
        throw new RuntimeException("Ticketmaster answered $code for $path.");
    }
    throw new RuntimeException('Ticketmaster kept refusing (too many requests). It will try again tomorrow.');
}

function tours_norm(string $s): string
{
    $s = mb_strtolower($s);
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', '&' => ' and ', '’' => "'"]);
    $s = preg_replace('/^the\s+/', '', $s);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

/** The act's Ticketmaster artist: an exact name match (pinned with "tm" in irish-acts.json if needed). Cached for 30 days. */
function tm_attraction(array $act, string $key, array &$cache): ?string
{
    if (!empty($act['tm'])) return (string)$act['tm'];
    $name = $act['name'];
    if (isset($cache[$name]) && $cache[$name]['at'] > time() - 30 * 86400) return $cache[$name]['id'];
    $r = tm_get('attractions.json', ['keyword' => $name, 'size' => 20, 'locale' => '*'], $key);
    $want = tours_norm($name);
    $best = null;
    foreach ($r['_embedded']['attractions'] ?? [] as $a) {
        if (tours_norm((string)($a['name'] ?? '')) !== $want) continue;
        $n = (int)($a['upcomingEvents']['_total'] ?? 0);
        if (!$best || $n > $best[1]) $best = [(string)$a['id'], $n];
    }
    $cache[$name] = ['id' => $best[0] ?? null, 'at' => time()];
    return $best[0] ?? null;
}

/** Fetch every act's dates and write data/tours.json. Returns a short summary. */
function tours_fetch(?callable $log = null): array
{
    $key = tm_key();
    if (!$key) throw new RuntimeException('No Ticketmaster key yet. Add it at craic.online/setup-gigs/.');
    $log ??= fn() => null;
    $dir = tours_dir();
    $cacheFile = "$dir/tm-attractions.json";
    $cache = is_file($cacheFile) ? (json_decode((string)file_get_contents($cacheFile), true) ?: []) : [];
    $list = tours_acts();
    $from = gmdate('Y-m-d\TH:i:s\Z');
    $to = ((int)gmdate('Y') + 1) . '-12-31T23:59:59Z'; // through the end of next year
    $events = [];
    $missing = [];
    $seen = [];
    foreach ($list['acts'] as $act) {
        $id = tm_attraction($act, $key, $cache);
        if (!$id) { $missing[] = $act['name']; continue; }
        $page = 0;
        do {
            $r = tm_get('events.json', ['attractionId' => $id, 'size' => 200, 'page' => $page, 'sort' => 'date,asc',
                'startDateTime' => $from, 'endDateTime' => $to, 'locale' => '*'], $key);
            foreach ($r['_embedded']['events'] ?? [] as $ev) {
                $v = $ev['_embedded']['venues'][0] ?? [];
                $cc = $v['country']['countryCode'] ?? '';
                if (!in_array($cc, TOURS_COUNTRIES, true)) continue;
                $status = $ev['dates']['status']['code'] ?? 'onsale';
                $date = $ev['dates']['start']['localDate'] ?? null;
                if (!$date || $status === 'cancelled' || preg_match(TOURS_NOT_A_GIG, (string)($ev['name'] ?? ''))) continue;
                $dup = $act['name'] . '|' . ($v['id'] ?? $v['name'] ?? '') . '|' . $date;
                if (isset($seen[$dup])) continue;
                $seen[$dup] = true;
                $time = $ev['dates']['start']['localTime'] ?? null;
                $events[] = [
                    'id' => (string)$ev['id'],
                    'act' => $act['name'],
                    'style' => $act['style'],
                    'title' => (string)($ev['name'] ?? $act['name']),
                    'date' => $date,
                    'time' => $time ? substr($time, 0, 5) : null,
                    'venue' => (string)($v['name'] ?? ''),
                    'city' => (string)($v['city']['name'] ?? ''),
                    'country' => $cc,
                    'lat' => isset($v['location']['latitude']) ? round((float)$v['location']['latitude'], 5) : null,
                    'lon' => isset($v['location']['longitude']) ? round((float)$v['location']['longitude'], 5) : null,
                    'url' => (string)($ev['url'] ?? ''),
                    'status' => $status,
                ];
            }
            $page++;
        } while ($page < (int)($r['page']['totalPages'] ?? 1) && $page < 4);
        $log("{$act['name']}: " . count(array_filter($events, fn($e) => $e['act'] === $act['name'])));
    }
    usort($events, fn($a, $b) => [$a['date'], $a['time'] ?? '', $a['act']] <=> [$b['date'], $b['time'] ?? '', $b['act']]);
    $out = ['updated' => time(), 'styles' => $list['styles'], 'events' => $events];
    tours_write("$dir/tours.json", $out);
    tours_write($cacheFile, $cache);
    $summary = ['ok' => true, 'at' => time(), 'gigs' => count($events), 'acts' => count($list['acts']),
        'actsWithGigs' => count(array_unique(array_column($events, 'act'))), 'notOnTicketmaster' => $missing];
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
