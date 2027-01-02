<?php
declare(strict_types=1);

// The pub list: public/track/pubs.json, plus what admins change or add on Admin -> Pubs (the pub_changes table).
// The file is never written to, so copying in a newer one keeps every change made on the site.
// Browsers fetch the file and GET /api/pub-changes, and put the two together in public/js/pubs.js.

const PUB_TRACK = __DIR__ . '/../public/track';
const PUB_EDITABLE = ['name', 'town', 'address', 'region', 'lat', 'lon', 'phone', 'website', 'honorary'];

/** Everything read once per request. pub_cache(true) forgets it after a change. */
function pub_cache(bool $reset = false): array
{
    static $c = null;
    if ($reset) return $c = [];
    if ($c) return $c;
    $read = fn($f) => json_decode((string)@file_get_contents(PUB_TRACK . "/$f.json"), true) ?: [];
    $c = ['base' => array_column($read('pubs'), null, 'id'), 'edits' => [], 'added' => [], 'gone' => []];
    foreach (q('SELECT * FROM pub_changes') as $r) {
        $data = json_decode($r['data'], true) ?: [];
        if (!$r['added']) $c['edits'][$r['pub_id']] = $data;
        else $c[$r['removed_at'] ? 'gone' : 'added'][$r['pub_id']] = ['id' => $r['pub_id'], 'kind' => 'pub', 'source' => 'Added by Craic Online'] + $data;
    }
    $c['edits'] = array_intersect_key($c['edits'], $c['base']);
    $c['live'] = $c['base'];
    foreach ($c['edits'] as $id => $e) $c['live'][$id] = $e + $c['base'][$id];
    $c['live'] += $c['added'];
    // Pubs taken off the list still have names for emails about them.
    $c['all'] = $c['live'] + $c['gone'] + array_column($read('retired'), null, 'id');
    return $c;
}

function pubs_by_id(): array { return pub_cache()['all']; }
/** Pubs on the list now (not ones taken off it). */
function live_pubs(): array { return pub_cache()['live']; }
function pub_ids(): array { return live_pubs(); }
/** "May as well be Irish": not an Irish pub, but on the map on purpose. */
function is_honorary(string $pid): bool { return !empty(live_pubs()[$pid]['honorary']); }

/** GET /api/pub-changes */
function pub_changes_out(): array
{
    $c = pub_cache();
    return ['edits' => (object)$c['edits'], 'added' => array_values($c['added']), 'gone' => array_values($c['gone'])];
}

function km_between(float $aLat, float $aLon, float $bLat, float $bLon): float
{
    $h = sin(deg2rad($bLat - $aLat) / 2) ** 2 + cos(deg2rad($aLat)) * cos(deg2rad($bLat)) * sin(deg2rad($bLon - $aLon) / 2) ** 2;
    return 12742 * asin(min(1, sqrt($h)));
}

/** The pub nearest a spot on the map, and how far away it is: [pub, km]. */
function nearest_pub(float $lat, float $lon, ?string $skip = null): array
{
    $best = [null, INF];
    foreach (live_pubs() as $id => $p) {
        if ($id === $skip) continue;
        $d = km_between($lat, $lon, (float)$p['lat'], (float)$p['lon']);
        if ($d < $best[1]) $best = [$p, $d];
    }
    return $best;
}

/** Checks the pub form and returns clean values. An area left blank is taken from the nearest pub. */
function clean_pub(array $b): array
{
    $name = clean_text($b['name'] ?? '', 100, 'name') ?? fail('Give the pub a name.');
    $lat = $b['lat'] ?? null;
    $lon = $b['lon'] ?? null;
    if (!is_numeric($lat) || !is_numeric($lon) || abs((float)$lat) > 85 || abs((float)$lon) > 180) fail('Put the pin on the map where the pub is.');
    [$lat, $lon] = [round((float)$lat, 6), round((float)$lon, 6)];
    $region = (string)($b['region'] ?? '');
    if ($region === '') $region = (string)(nearest_pub($lat, $lon)[0]['region'] ?? '');
    if (!isset(HOME_AREAS[$region]) && !isset(abroad_areas()[$region])) fail('Pick the area from the list.');
    $phone = trim((string)($b['phone'] ?? ''));
    if ($phone !== '' && !preg_match('/^[0-9+() .\/-]{6,40}$/', $phone)) fail('That phone number doesn\'t look right.');
    $website = trim((string)($b['website'] ?? ''));
    if ($website !== '' && ($website = clean_web($website)) === null) fail('The website link doesn\'t look right.');
    return ['name' => $name, 'town' => clean_text($b['town'] ?? '', 80, 'town') ?? '', 'address' => clean_text($b['address'] ?? '', 200, 'address') ?? '',
        'region' => $region, 'lat' => $lat, 'lon' => $lon, 'phone' => $phone, 'website' => $website, 'honorary' => !empty($b['honorary'])];
}

/** Saves a pub's details. For a pub from the file only what's different is kept; with nothing different, the row goes. */
function save_pub(array $u, string $pid, array $new): void
{
    $c = pub_cache();
    $json = fn($d) => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (isset($c['base'][$pid])) {
        $base = $c['base'][$pid];
        $same = fn($k, $v) => is_float($v) ? abs($v - (float)$base[$k]) < 0.0000005 : $v === ($base[$k] ?? ($k === 'honorary' ? false : ''));
        $new = array_filter($new, fn($v, $k) => !$same($k, $v), ARRAY_FILTER_USE_BOTH);
        if (!$new) q('DELETE FROM pub_changes WHERE pub_id = ?', [$pid]);
    }
    if ($new) {
        q('INSERT INTO pub_changes (pub_id, added, data, updated_by, updated_at) VALUES (?, ?, ?, ?, ?)
           ON CONFLICT(pub_id) DO UPDATE SET data = excluded.data, updated_by = excluded.updated_by, updated_at = excluded.updated_at',
            [$pid, isset($c['base'][$pid]) ? 0 : 1, $json($new), $u['id'], now()]);
    }
    // People had voted it off as "not Irish": that was the point, so it goes back on the map.
    if (!empty($new['honorary'])) q("UPDATE pub_status SET status = 'kept', by_id = ?, at = ? WHERE pub_id = ? AND status = 'hidden' AND reason = 'not-irish'", [$u['id'], now(), $pid]);
    pub_cache(true);
}

/**
 * Places matching a name, address or postcode. A UK postcode goes to postcodes.io, anything else to Photon (free OpenStreetMap
 * search, the same one the app uses), or to OpenStreetMap's own search (Nominatim) when Photon isn't answering.
 */
function find_place(string $text): array
{
    $code = preg_match('/\b([A-Z]{1,2}\d[A-Z\d]?)\s*(\d[A-Z]{2})\b/i', $text, $m) ? strtoupper("$m[1] $m[2]") : '';
    $only = $code !== '' && trim(str_replace($m[0], '', $text), ' ,') === '';
    $spot = $code !== '' ? find_postcode($code) : null;
    if ($only && $spot) return [$spot];
    $out = find_photon($text) ?? find_nominatim($text);
    // The postcode is still a good start when the name isn't known.
    if ($spot) $out = [...($out ?? []), $spot];
    if ($out === null) fail('The address search isn\'t answering. Try just its postcode, or put the pin on the map by hand.', 502);
    return $out;
}

/** JSON from an address service, or null if it isn't answering. */
function find_ask(string $url): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_USERAGENT => 'craic.online (+https://craic.online)']);
    $raw = curl_exec($ch);
    $d = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 ? json_decode((string)$raw, true) : null;
    return is_array($d) ? $d : null;
}

/** One found place, as the pub form wants it. $p has Photon's names for the parts of an address. */
function find_row(array $p, float $lat, float $lon): array
{
    $town = (string)($p['city'] ?? $p['town'] ?? $p['village'] ?? $p['county'] ?? '');
    $near = (string)($p['district'] ?? $p['locality'] ?? '');
    $street = trim(($p['housenumber'] ?? '') . ' ' . ($p['street'] ?? ''));
    return ['name' => (string)($p['name'] ?? ''), 'lat' => $lat, 'lon' => $lon, 'town' => $town, 'near' => $near !== $town ? $near : '',
        'address' => implode(', ', array_unique(array_filter([$street, $near, $town, $p['postcode'] ?? '']))), 'country' => (string)($p['country'] ?? '')];
}

function find_postcode(string $code): ?array
{
    $r = find_ask(cfg('postcodes_url', 'https://api.postcodes.io/postcodes/') . rawurlencode($code))['result'] ?? null;
    if (!is_numeric($r['latitude'] ?? null) || !is_numeric($r['longitude'] ?? null)) return null;
    // The parish is the village or town (Lymm); cities don't have one ("Manchester, unparished area").
    $parish = (string)($r['parish'] ?? '');
    $district = (string)($r['admin_district'] ?? '');
    $town = $parish !== '' && !str_contains($parish, 'unparished') ? $parish : $district;
    return ['code' => true] + find_row(['city' => $town, 'postcode' => $code, 'country' => $r['country'] ?? ''], (float)$r['latitude'], (float)$r['longitude']);
}

function find_photon(string $text): ?array
{
    $d = find_ask(cfg('photon_url', 'https://photon.komoot.io/api/') . '?' . http_build_query(['q' => $text, 'limit' => 6, 'lang' => 'en']));
    if (!$d) return null;
    $out = [];
    foreach ($d['features'] ?? [] as $f) {
        [$lon, $lat] = ($f['geometry']['coordinates'] ?? []) + [null, null];
        if (is_numeric($lat) && is_numeric($lon)) $out[] = find_row($f['properties'] ?? [], (float)$lat, (float)$lon);
    }
    return $out;
}

/** Only ever asked when the admin presses Search, which is what Nominatim's rules allow. */
function find_nominatim(string $text): ?array
{
    $d = find_ask(cfg('nominatim_url', 'https://nominatim.openstreetmap.org/search') . '?' . http_build_query(['q' => $text, 'format' => 'jsonv2', 'addressdetails' => 1, 'limit' => 6, 'accept-language' => 'en']));
    if ($d === null) return null;
    $out = [];
    foreach ($d as $f) {
        if (!is_array($f) || !is_numeric($f['lat'] ?? null) || !is_numeric($f['lon'] ?? null)) continue;
        $a = $f['address'] ?? [];
        $out[] = find_row(array_filter(['name' => $f['name'] ?? '', 'housenumber' => $a['house_number'] ?? '', 'street' => $a['road'] ?? '', 'district' => $a['suburb'] ?? $a['neighbourhood'] ?? '',
            'city' => $a['city'] ?? $a['town'] ?? $a['village'] ?? $a['hamlet'] ?? '', 'county' => $a['county'] ?? '', 'postcode' => $a['postcode'] ?? '', 'country' => $a['country'] ?? '']), (float)$f['lat'], (float)$f['lon']);
    }
    return $out;
}

/** The parts of /api/admin/pubs that change the list itself. Returns if the request isn't one of them. */
function admin_pub_details(array $u, string $method, string $pid, string $sub): void
{
    $row = fn($id) => array_values(array_filter(admin_pub_rows(), fn($r) => $r['id'] === $id))[0];
    if ($method === 'GET' && $pid === 'find') {
        $text = trim((string)($_GET['q'] ?? ''));
        if (mb_strlen($text) < 3) out(['places' => []]);
        out(['places' => find_place(mb_substr($text, 0, 200))]);
    }
    if ($method === 'POST' && $pid === 'add') {
        $b = body();
        $new = clean_pub($b);
        [$p, $d] = nearest_pub($new['lat'], $new['lon']);
        $norm = fn($s) => preg_replace('/^the|[^a-z0-9]/', '', mb_strtolower($s));
        if (empty($b['force']) && $p && $d < 0.25 && ($d < 0.03 || $norm($p['name']) === $norm($new['name']))) {
            fail("{$p['name']} is already on the map right there.", 409);
        }
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $new['name']))), '-');
        $id = 'a-' . substr($slug ?: 'pub', 0, 40) . '-' . bin2hex(random_bytes(3));
        save_pub($u, $id, $new);
        audit('pub-added', $u, $id, ['name' => $new['name'], 'honorary' => $new['honorary']]);
        out(['pub' => $row($id)]);
    }
    if (!isset(live_pubs()[$pid])) return;
    if ($method === 'POST' && $sub === 'details') {
        $new = clean_pub(body());
        save_pub($u, $pid, $new);
        audit('pub-details-changed', $u, $pid, ['name' => $new['name'], 'town' => $new['town']]);
        out(['pub' => $row($pid)]);
    }
    if ($method === 'POST' && $sub === 'honorary') {
        $on = !empty(body()['on']);
        $now = array_intersect_key(live_pubs()[$pid], array_flip(PUB_EDITABLE));
        save_pub($u, $pid, ['honorary' => $on] + $now);
        audit($on ? 'pub-may-as-well-be-irish' : 'pub-not-honorary', $u, $pid);
        out(['pub' => $row($pid)]);
    }
    if ($method === 'POST' && $sub === 'reset' && isset(pub_cache()['edits'][$pid])) {
        q('DELETE FROM pub_changes WHERE pub_id = ? AND added = 0', [$pid]);
        pub_cache(true);
        audit('pub-details-reset', $u, $pid);
        out(['pub' => $row($pid)]);
    }
    // Only pubs added here can be deleted. The row stays, so visits and ratings people logged keep the pub's name.
    if ($method === 'DELETE' && $sub === '') {
        if (!isset(pub_cache()['added'][$pid])) fail('Only pubs you added can be deleted. Take this one off the map instead.');
        q('UPDATE pub_changes SET removed_at = ?, updated_by = ? WHERE pub_id = ? AND added = 1', [now(), $u['id'], $pid]);
        pub_cache(true);
        audit('pub-deleted', $u, $pid);
        out(['ok' => true]);
    }
}
