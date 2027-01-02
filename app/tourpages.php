<?php
declare(strict_types=1);

// Gigs from the bands' own websites. deploy/fetch-tours.php, once a day, looks up the website of every act on the
// list (on Wikidata, free and open), finds the tour page on it, reads the dates, venues and towns, and adds the
// UK and Ireland ones to "Irish acts on tour" next to the Ticketmaster and Skiddle dates. Found this way, only
// dates it's sure of go up (page_sure). On /setup-gigs/ the admin sees what was found, can check the unsure ones,
// and can give a page's address, or paste its dates, for a band it missed. All kept in data/tour-pages.json.

const PAGE_SOURCE = "Band's site";
const PAGE_READER = 5; // raise this when the reading gets better, and every band's page is read again
const PAGE_MAX_BYTES = 4_000_000;
const PAGE_MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
const PAGE_MON = '(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)';
const PAGE_DAY = '(?:(mon|tue|wed|thu|fri|sat|sun)(?:s|rs?|nes|ur)?(?:day)?\b[\s,.]*)?';
// Words on a line that are never the venue or the town.
const PAGE_NOISE = '/^(buy|book|get|more|view|see|all|info|information|details|tickets?|now|here|vip|sold out|house full|limited|few|last|final|on sale|off sale|free( entry)?|rsvp|notify me|share|follow|map|directions|date|time|venue|city|town|location|country|event|events|artist|support|doors?|show|shows|live|tour|gigs?|upcoming|past|add to calendar|google calendar|ics|box ?office|ticketmaster|eventbrite|low tickets|new|date added|extra date|cancelled|postponed|rescheduled|read more|learn more|view event|view details|event details|ticket information|website|facebook|instagram|load more|show more)$/i';
const PAGE_VENUE = '/\b(hall|theatre|theater|arena|hotel|cent(re|er)|academy|inn|bar|club|festival|fest|fleadh|park|street st|opera|house|church|cathedral|abbey|castle|arts?|o2|inec|pavilion|ballroom|barrowlands?|playhouse|auditorium|stadium|marquee|pub|lounge|rooms?|university|college|school|apollo|empire|palace|guildhall|olympia|brewery|warehouse|cinema|museum|vicar street|big top|racecourse|showgrounds|complex|venue|tent|square|studios?)\b/i';
// Countries and how they get written, as ours (GB/IE) or not ours ('').
const PAGE_COUNTRIES = [
    'GB' => ['uk', 'u k', 'united kingdom', 'great britain', 'gb', 'england', 'scotland', 'wales', 'northern ireland', 'n ireland', 'ni', 'isle of man'],
    'IE' => ['ireland', 'republic of ireland', 'ie', 'irl', 'roi', 'eire'],
    '' => ['usa', 'us', 'u s a', 'u s', 'united states', 'united states of america', 'canada', 'australia', 'aus', 'new zealand', 'nz', 'germany', 'de', 'deutschland', 'france', 'fr', 'spain', 'es', 'italy', 'netherlands', 'the netherlands', 'holland', 'nl', 'belgium', 'be', 'denmark', 'dk', 'norway', 'no', 'sweden', 'se', 'finland', 'switzerland', 'ch', 'austria', 'at', 'poland', 'czech republic', 'czechia', 'portugal', 'luxembourg', 'japan', 'uae', 'united arab emirates', 'iceland', 'hungary', 'greece', 'croatia', 'estonia', 'mexico', 'brazil', 'singapore', 'south africa', 'china', 'ontario', 'quebec', 'nova scotia', 'british columbia', 'alberta', 'nsw', 'qld', 'vic', 'queensland', 'new south wales', 'western australia', 'south australia', 'tasmania'],
];
const PAGE_STATES = 'AL|AK|AZ|AR|CA|CO|CT|DE|FL|GA|HI|ID|IL|IN|IA|KS|KY|LA|ME|MD|MA|MI|MN|MS|MO|MT|NE|NV|NH|NJ|NM|NY|NC|ND|OH|OK|OR|PA|RI|SC|SD|TN|TX|UT|VT|VA|WA|WV|WI|WY|DC|ON|QC|BC|AB|MB|SK|NS|NB|PEI|NL|NSW|QLD|VIC|TAS|ACT';
// Towns bands play that the pub list may not have (or only has abroad).
const PAGE_TOWNS = [
    'GB' => 'London,Glasgow,Edinburgh,Aberdeen,Dundee,Perth,Inverness,Stirling,Paisley,Ayr,Falkirk,Dunfermline,Kilmarnock,Motherwell,Greenock,Dumfries,Oban,Fort William,Stornoway,Ullapool,Kirkcaldy,St Andrews,Birmingham,Manchester,Salford,Liverpool,Leeds,Sheffield,Bradford,Halifax,Huddersfield,Wakefield,Hull,York,Scarborough,Harrogate,Hebden Bridge,Holmfirth,Saltaire,Newcastle,Newcastle upon Tyne,Gateshead,Sunderland,Durham,Middlesbrough,Stockton,Stockton-on-Tees,Darlington,Carlisle,Kendal,Lancaster,Blackpool,Preston,Southport,Bolton,Bury,Oldham,Rochdale,Stockport,Warrington,Wigan,St Helens,Chester,Crewe,Stoke,Stoke-on-Trent,Derby,Nottingham,Leicester,Lincoln,Northampton,Coventry,Warwick,Leamington Spa,Wolverhampton,Dudley,Bilston,Worcester,Shrewsbury,Telford,Hereford,Cheltenham,Gloucester,Stroud,Oxford,Reading,Milton Keynes,Luton,Bedford,St Albans,Watford,Cambridge,Norwich,Ipswich,Bury St Edmunds,Colchester,Chelmsford,Southend,Southend-on-Sea,Peterborough,Canterbury,Margate,Folkestone,Tunbridge Wells,Hastings,Bexhill,Bexhill-on-Sea,Brighton,Worthing,Eastbourne,Guildford,Woking,Basingstoke,Winchester,Southampton,Portsmouth,Bournemouth,Poole,Salisbury,Bath,Bristol,Frome,Swindon,Exeter,Plymouth,Torquay,Truro,Falmouth,Penzance,Taunton,Cardiff,Swansea,Newport,Wrexham,Llandudno,Aberystwyth,Bangor,Pontardawe,Croydon,Kilburn,Cricklewood,Belfast,Derry,Londonderry,Lisburn,Newry,Armagh,Omagh,Enniskillen,Strabane,Coleraine,Ballymena,Cookstown,Dungannon,Craigavon,Lurgan,Portadown,Antrim,Larne,Magherafelt,Downpatrick,Limavady,Portrush,Portstewart,Newtownabbey,Newtownards,Warrenpoint,Rostrevor,Banbridge,Ballycastle,Douglas',
    'IE' => 'Dublin,Cork,Galway,Limerick,Waterford,Kilkenny,Wexford,Sligo,Drogheda,Dundalk,Athlone,Mullingar,Tullamore,Portlaoise,Naas,Newbridge,Navan,Cavan,Monaghan,Letterkenny,Donegal,Bundoran,Buncrana,Ballybofey,Dungloe,Castlebar,Westport,Ballina,Longford,Roscommon,Carrick-on-Shannon,Ennis,Tralee,Killarney,Dingle,Listowel,Kenmare,Clonmel,Thurles,Nenagh,Cashel,Tipperary,Carlow,Bray,Greystones,Wicklow,Arklow,Gorey,Enniscorthy,New Ross,Dungarvan,Tramore,Youghal,Midleton,Cobh,Clonakilty,Skibbereen,Bantry,Ballincollig,Mallow,Macroom,Dun Laoghaire,Dún Laoghaire,Tallaght,Swords,Malahide,Howth,Balbriggan,Maynooth,Leixlip,Kells,Trim,Ballinasloe,Tuam,Loughrea,Clifden,Salthill,Oranmore,Lisdoonvarna,Doolin,Shannon,Kilrush,Birr,Roscrea,Virginia,Ballinamore,Claremorris,Ballyshannon,Bunratty,Adare',
];

/* ---------- fetching a page ---------- */

/** Public web addresses only: never the server itself or its private network. Returns [host, port, ip]. */
function page_host(string $url): array
{
    $p = parse_url($url);
    $host = strtolower(trim((string)($p['host'] ?? ''), '[]'));
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($p['user'])) throw new RuntimeException('That doesn\'t look like a web address.');
    // For local testing only (app/config.php): hosts that may point at this machine.
    if (in_array("$host:$port", cfg('tour_page_test_hosts', []), true)) return [$host, $port, '127.0.0.1'];
    if (!in_array($port, [80, 443], true) || !str_contains($host, '.')) throw new RuntimeException('That doesn\'t look like a web address.');
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (!$ips) throw new RuntimeException("There's no website at $host. Check the spelling.");
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
            || (ip2long($ip) & 0xFFC00000) === ip2long('100.64.0.0')) throw new RuntimeException('That address can\'t be used.');
    }
    return [$host, $port, $ips[0]];
}

/** Joins a link on a page to the page's address. */
function page_url(string $href, string $base): string
{
    $href = trim($href);
    if (preg_match('#^https?://#i', $href)) return $href;
    $p = parse_url($base);
    $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (str_starts_with($href, '//')) return $p['scheme'] . ':' . $href;
    if (str_starts_with($href, '/')) return $root . $href;
    if ($href === '' || $href[0] === '#' || preg_match('/^[a-z][a-z0-9+.-]*:/i', $href)) return '';
    return $root . preg_replace('#[^/]*$#', '', $p['path'] ?? '/') . $href;
}

/** Downloads a page, following redirects by hand so each hop is checked. Returns [address it ended at, html]. */
function page_get(string $url): array
{
    for ($hop = 0; $hop < 6; $hop++) {
        [$host, $port, $ip] = page_host($url);
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE => ["$host:$port:$ip"], CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_ENCODING => '', CURLOPT_PROXY => '',
            CURLOPT_USERAGENT => 'craic.online gigs (+https://craic.online)', CURLOPT_HTTPHEADER => ['Accept: text/html,*/*;q=0.5', 'Accept-Language: en-IE,en;q=0.8'],
            CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$body) { $body .= $chunk; return strlen($body) > PAGE_MAX_BYTES ? 0 : strlen($chunk); },
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $next = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        if (strlen($body) > PAGE_MAX_BYTES) throw new RuntimeException('That page is too big to read.');
        if ($code >= 300 && $code < 400 && $next !== '') { $url = $next; continue; }
        if (in_array($code, [401, 403, 429, 503], true)) throw new RuntimeException("$host doesn't let other websites read its pages.");
        if ($code === 404 || $code === 410) throw new RuntimeException('That page isn\'t there. Open it in your browser and copy the address again.');
        if ($code !== 200) throw new RuntimeException("$host isn't answering.");
        if ($type !== '' && !preg_match('#html|text/plain#i', $type)) throw new RuntimeException('That address is a file, not a web page.');
        if (preg_match('/charset=["\']?([\w-]+)/i', $type . ' ' . substr($body, 0, 3000), $m) && !preg_match('/^utf-?8$/i', $m[1])) {
            $conv = @iconv($m[1], 'UTF-8//IGNORE', $body);
            if ($conv !== false) $body = $conv;
        }
        return [$url, mb_scrub($body, 'UTF-8')];
    }
    throw new RuntimeException('That address keeps redirecting.');
}

function page_dom(string $html): DOMXPath
{
    $doc = new DOMDocument();
    $was = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($was);
    return new DOMXPath($doc);
}

/* ---------- reading dates ---------- */

/** Every date written in some text: [[offset, length, y|null, m, d, weekday|null], ...]. Day first, unless $us. */
function page_dates(string $s, bool $us = false): array
{
    $out = [];
    $put = function (array $m, $y, $mon, $d, $wd = null) use (&$out) {
        $mon = is_numeric($mon) ? (int)$mon : (PAGE_MONTHS[strtolower(substr((string)$mon, 0, 3))] ?? 0);
        $y = $y === null || $y === '' ? null : (int)$y;
        if ($y !== null && $y < 100) $y += 2000;
        if (!checkdate($mon, (int)$d, $y ?? 2028)) return;
        foreach ($out as $o) if ($m[0][1] < $o[0] + $o[1] && $o[0] < $m[0][1] + strlen($m[0][0])) return;
        $out[] = [$m[0][1], strlen($m[0][0]), $y, $mon, (int)$d, $wd ? strtolower($wd) : null];
    };
    $each = function (string $re) use ($s) {
        preg_match_all($re, $s, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        return $all;
    };
    $g = fn($m, $i) => isset($m[$i]) && $m[$i][1] >= 0 ? $m[$i][0] : null;
    $yr2 = '(?:[\s,.\/-]+(?:\b(20\d\d)\b|[\'’]?\b(2[4-9]|3\d)\b(?![:.]\d|\s*[ap]\.?m|\s*(?:st|nd|rd|th|' . PAGE_MON . ')\b)))?';
    $yr = '(?:[\s,.\/-]*(?:\b(20\d\d)\b|[\'’](\d\d)\b))?';
    foreach ($each('/\b(20\d\d)[-\/.](\d{1,2})[-\/.](\d{1,2})(?:T[\d:.+Z-]*)?/') as $m) $put($m, $g($m, 1), $g($m, 2), $g($m, 3));
    foreach ($each('/\b' . PAGE_DAY . '(\d{1,2})(?:st|nd|rd|th)?[\s,.\/-]*(?:of\s+)?(' . PAGE_MON . ')\b\.?' . $yr2 . '/i') as $m) $put($m, $g($m, 4) ?? $g($m, 5), $g($m, 3), $g($m, 2), $g($m, 1));
    foreach ($each('/\b' . PAGE_DAY . '(' . PAGE_MON . ')\b[\s,.\/-]*(\d{1,2})(?:st|nd|rd|th)?\b(?!:)' . $yr . '/i') as $m) $put($m, $g($m, 4) ?? $g($m, 5), $g($m, 2), $g($m, 3), $g($m, 1));
    foreach ($each('/(?<![\d\/.])' . PAGE_DAY . '(\d{1,2})([\/.-])(\d{1,2})\3(20\d\d|\d\d)(?![\d\/])/i') as $m) {
        [$d, $mon] = $us ? [$g($m, 4), $g($m, 2)] : [$g($m, 2), $g($m, 4)];
        $put($m, $g($m, 5), $mon, $d, $g($m, 1));
    }
    usort($out, fn($a, $b) => $a[0] <=> $b[0]);
    return $out;
}

/** Is 01/25/2027 on the page? Then all its 1/2/27 dates are month first. */
function page_us_dates(string $s): bool
{
    preg_match_all('/(?<![\d\/.])(\d{1,2})[\/.](\d{1,2})[\/.](?:20)?\d\d(?![\d\/])/', $s, $m, PREG_SET_ORDER);
    $us = false;
    foreach ($m as $x) { if ((int)$x[1] > 12) return false; if ((int)$x[2] > 12) $us = true; }
    return $us;
}

/**
 * The full date, working out a missing year from the weekday, or else the next time that day comes round.
 * $memory keeps guessed years, so last month's gig left on a page doesn't come back as next year's.
 */
function page_full_date(array $d, string $today, array &$memory): array
{
    [, , $y, $mon, $day, $wd] = $d;
    if ($y !== null) return [sprintf('%04d-%02d-%02d', $y, $mon, $day), false];
    $key = ($wd ?? '') . sprintf('%02d-%02d', $mon, $day);
    $now = (int)substr($today, 0, 4);
    if ($wd) {
        foreach ([$now, $now + 1, $now - 1] as $try) {
            if (checkdate($mon, $day, $try) && strtolower(date('D', strtotime(sprintf('%04d-%02d-%02d', $try, $mon, $day)))) === substr($wd, 0, 3)) return [sprintf('%04d-%02d-%02d', $try, $mon, $day), false];
        }
    }
    if (isset($memory[$key]) && $memory[$key] > date('Y-m-d', strtotime("$today -300 days"))) return [$memory[$key], true];
    $date = sprintf('%04d-%02d-%02d', $now, $mon, $day);
    if ($date < $today) $date = sprintf('%04d-%02d-%02d', $now + 1, $mon, $day);
    // More than nine months off with no year given is far more likely an old date still on the page.
    if ($date > date('Y-m-d', strtotime("$today +270 days"))) $date = sprintf('%04d-%02d-%02d', (int)substr($date, 0, 4) - 1, $mon, $day);
    $memory[$key] = $date;
    return [$date, true];
}

/* ---------- reading places ---------- */

/** Town name => [country, lat, lon], from our pub list plus PAGE_TOWNS. Towns only abroad have country ''. */
function page_towns(): array
{
    static $towns = null;
    if ($towns !== null) return $towns;
    $sum = [];
    $abroad = [];
    foreach (json_decode((string)file_get_contents(__DIR__ . '/../public/track/pubs.json'), true) ?: [] as $p) {
        $t = tours_norm((string)($p['town'] ?? ''));
        if (strlen($t) < 3) continue;
        $r = (string)($p['region'] ?? '');
        if (preg_match('/^(us|eu|w)-/', $r) || $r === '' || $r === 'elsewhere') { $abroad[$t] = true; continue; }
        $c = in_array($r, ['munster', 'leinster', 'connacht', 'dublin', 'ulster'], true) ? 'IE' : 'GB';
        $sum[$t][$c][] = [$p['lat'], $p['lon']];
    }
    $towns = [];
    foreach ($abroad as $t => $_) $towns[(string)$t] = ['', null, null];
    foreach ($sum as $t => $by) {
        uasort($by, fn($a, $b) => count($b) <=> count($a));
        $c = array_key_first($by);
        $lat = array_column($by[$c], 0);
        $lon = array_column($by[$c], 1);
        sort($lat);
        sort($lon);
        $mid = intdiv(count($lat), 2);
        $towns[(string)$t] = [$c, $lat[$mid], $lon[$mid]];
    }
    foreach (PAGE_TOWNS as $c => $names) foreach (explode(',', $names) as $n) {
        $t = tours_norm($n);
        if (($towns[$t][0] ?? null) !== $c) $towns[$t] = [$c, null, null];
    }
    $towns['newcastle'] = ['GB', 54.9714, -1.6132]; // the one on Tyne, not our pubs in Newcastle, Co. Down
    return $towns;
}

/** 'GB', 'IE', '' (somewhere else) or null if the words aren't a country. */
function page_country(string $s): ?string
{
    $n = trim(preg_replace('/[^a-z]+/', ' ', strtolower($s)));
    foreach (PAGE_COUNTRIES as $c => $names) if (in_array($n, $names, true)) return $c;
    return null;
}

/** One gig's leftover words (date, time and buttons gone) => [venue, town, country|null, townFirst|null]. */
function page_place(array $bits, string $act, ?bool $townFirst = null): array
{
    $towns = page_towns();
    $country = null;
    $parts = [];
    $pieces = [];
    $me = $act !== '' ? '/(?<!\pL)' . preg_quote($act, '/') . '(?!\pL)(\s+(live\s+)?(in|at)\b)?/iu' : null;
    foreach ($bits as $bit) {
        foreach (preg_split('/\s*[|•·]\s*|\s{3,}/u', $me ? preg_replace($me, ' | ', $bit) : $bit) as $whole) {
            if (preg_match('/^(.+?)\s+@\s+(.+)$/u', $whole, $m)) { $pieces[] = $m[1]; $whole = $m[2]; } // "Band @ Venue"
            $split = preg_split('/\s*[@–—\/]\s*|\s+-\s+|\s*,\s*|\s*[()]\s*|\s+at\s+(?=[A-Z])/u', $whole);
            // "Eden Court - Empire" is one venue; "Vicar Street, Dublin" is a venue and a town.
            $placey = fn($p) => isset($towns[tours_norm($p)]) || page_country($p) !== null || preg_match('/^(' . PAGE_STATES . ')$|^(with|plus|support|feat)\b/', $p) || preg_match('/^co(unty|\.)?\s/i', $p) || preg_match('/\d$/', $p);
            $venues = count(array_filter($split, fn($p) => preg_match(PAGE_VENUE, $p)));
            if (count($split) > 1 && !array_filter($split, $placey) && ($venues > 1 || ($venues && !str_contains($whole, ',')))) $pieces[] = $whole;
            else array_push($pieces, ...$split);
        }
    }
    foreach ([$pieces] as $bit) {
        foreach ($bit as $p) {
            $p = preg_replace('/^[\s.:;*"“”→›»>\-–—]+|[\s:;*"“”→›»>\-–—]+$/u', '', $p);
            $p = trim(preg_replace('/\b(tickets?|buy now|sold out|house full|on sale( now)?|more info|limited)\b/i', ' ', $p));
            $p = preg_replace('/\s+/', ' ', $p);
            if (mb_strlen($p) < 2 || preg_match(PAGE_NOISE, $p) || !preg_match('/\pL{2}/u', $p)) continue;
            if (preg_match('/^(' . PAGE_STATES . ')(\s+\d{5})?$/', $p) && $parts) { $country = ''; continue; }
            if (preg_match('/^(.{3,})\s(' . PAGE_STATES . ')$/', $p, $m) && $m[2] !== 'ME') { $country = ''; $p = $m[1]; }
            if (($c = page_country($p)) !== null) { $country ??= $c; continue; }
            if (tours_norm($p) === tours_norm($act) || preg_match('/^(\+|with|w\/|plus|feat|featuring|support|special guests?|an evening with|presented by|doors|ages?|over \d)/i', $p)) continue;
            if (preg_match('/^co(unty|\.)?\s+\pL+$/iu', $p) || preg_match('/^[A-Z]{1,2}\d[A-Z\d]? ?\d[A-Z]{2}$|^[A-Z]\d[\dW] ?[A-Z\d]{4}$/', $p)) continue; // county, postcode, Eircode
            if (mb_strlen($p) > 90 || in_array($p, $parts, true)) continue;
            $parts[] = $p;
        }
    }
    if (!$parts) return ['', '', $country, null];
    // The town is the part that is exactly a town we know; "Dublin 8" counts as Dublin.
    $at = null;
    $known = null;
    foreach ($parts as $i => $p) {
        $t = $towns[tours_norm($p)] ?? $towns[tours_norm(preg_replace('/\s+\d{1,2}$/', '', $p))] ?? null;
        if (!$t) continue;
        if ($at === null || ($known[0] === '' && $t[0] !== '')) { $at = $i; $known = $t; }
    }
    if ($at !== null) {
        if ($country === null || ($country === 'IE' && $known[0] === 'GB')) $country = $known[0]; // "Belfast, Ireland" sells in the UK
        $town = preg_replace('/\s+\d{1,2}$/', '', $parts[$at]);
        $rest = $parts;
        unset($rest[$at]);
    } else {
        // "The Brook Southampton": a town on the end (or start) of the venue's name.
        foreach ($parts as $p) {
            $w = explode(' ', tours_norm($p));
            for ($n = min(4, count($w) - 1); $n > 0; $n--) {
                foreach ([array_slice($w, -$n), array_slice($w, 0, $n)] as $try) {
                    $t = $towns[implode(' ', $try)] ?? null;
                    if ($t && $t[0] !== '') {
                        $words = preg_split('/\s+/', $p);
                        $name = $try === array_slice($w, -$n) ? array_slice($words, -$n) : array_slice($words, 0, $n);
                        return [$p, trim(implode(' ', $name), ' ,'), $country === null || ($country === 'IE' && $t[0] === 'GB') ? $t[0] : $country, null, true];
                    }
                }
            }
        }
        if (count($parts) === 1) return [$parts[0], '', $country, null];
        $venueAt = null;
        foreach ($parts as $i => $p) if (preg_match(PAGE_VENUE, $p)) { $venueAt = $i; break; }
        $venueAt ??= $townFirst ? 1 : 0;
        $rest = [$venueAt => $parts[$venueAt]];
        $others = array_diff_key($parts, $rest);
        $town = (string)($townFirst ? reset($others) : ($others[$venueAt + 1] ?? reset($others)));
        return [$parts[$venueAt], $town, $country, null];
    }
    if (!$rest) return ['', $town, $country, null];
    $venue = null;
    foreach ($rest as $p) if (preg_match(PAGE_VENUE, $p)) { $venue = $p; break; }
    $venue ??= $rest[$at + 1] ?? null;
    if ($townFirst === false || !isset($venue)) $venue = $venue && preg_match(PAGE_VENUE, $venue) ? $venue : ($rest[$at - 1] ?? reset($rest));
    return [$venue, $town, $country, array_search($venue, $parts, true) > $at];
}

/* ---------- finding the gigs on a page ---------- */

/** Gigs a page spells out for search engines (schema.org Event data). */
function page_structured(DOMXPath $x, string $base): array
{
    $out = [];
    $walk = function ($n) use (&$walk, &$out, $base) {
        if (!is_array($n)) return;
        $types = array_map('strval', array_filter((array)($n['@type'] ?? []), 'is_scalar'));
        if (isset($n['startDate']) && is_string($n['startDate']) && preg_grep('/(Event|Festival)$/', $types)) {
            $loc = $n['location'] ?? [];
            if (is_array($loc) && array_is_list($loc)) $loc = $loc[0] ?? [];
            $loc = is_array($loc) ? $loc : ['name' => $loc];
            $adr = is_array($loc['address'] ?? null) ? $loc['address'] : ['streetAddress' => $loc['address'] ?? ''];
            $offer = $n['offers'] ?? [];
            if (is_array($offer) && array_is_list($offer)) $offer = $offer[0] ?? [];
            $str = fn($v) => is_string($v) ? trim(html_entity_decode(strip_tags($v), ENT_QUOTES | ENT_HTML5)) : '';
            $cty = $adr['addressCountry'] ?? '';
            $cty = $str(is_array($cty) ? ($cty['name'] ?? '') : $cty);
            preg_match('/^(\d{4}-\d\d-\d\d)(?:T(\d\d:\d\d))?/', $n['startDate'], $m);
            if ($m) {
                $venue = $str($loc['name'] ?? '');
                $town = $str($adr['addressLocality'] ?? '');
                $country = $cty !== '' ? (page_country($cty) ?? '') : null;
                if ($town === '' || $country === null) {
                    [$v, $t, $c] = page_place(array_filter([$venue, $str($adr['streetAddress'] ?? ''), $town]), '');
                    $venue = $venue ?: $v; $town = $town ?: $t; $country ??= $c;
                }
                $geo = is_array($loc['geo'] ?? null) ? $loc['geo'] : [];
                $url = $str(is_array($offer) ? ($offer['url'] ?? '') : '') ?: $str($n['url'] ?? '');
                $out[] = ['date' => $m[1], 'guessed' => false, 'time' => ($m[2] ?? '00:00') !== '00:00' ? $m[2] : null, 'venue' => $venue, 'city' => $town, 'country' => $country,
                    'lat' => is_numeric($geo['latitude'] ?? null) ? (float)$geo['latitude'] : null, 'lon' => is_numeric($geo['longitude'] ?? null) ? (float)$geo['longitude'] : null,
                    'url' => $url !== '' ? page_url($url, $base) : '', 'line' => trim($str($n['name'] ?? '') . ' · ' . $venue . ', ' . $town, ' ·,'),
                    'off' => (bool)preg_match('/Cancel/i', $str($n['eventStatus'] ?? '')), 'status' => preg_match('/Postponed/i', $str($n['eventStatus'] ?? '')) ? 'postponed' : 'onsale'];
            }
        }
        foreach ($n as $v) if (is_array($v)) $walk($v);
    };
    foreach ($x->query('//script[@type="application/ld+json"]') as $s) $walk(json_decode(trim($s->textContent), true));
    return $out;
}

/** The page as lines of text: each [words, link|null]. Blocks, table cells and <br>s each start a new line. */
function page_lines(DOMNode $root, string $base): array
{
    $lines = [['', null]];
    $block = '/^(address|article|aside|blockquote|br|button|dd|div|dl|dt|figcaption|figure|footer|form|h[1-6]|header|hr|li|main|nav|ol|p|section|table|tbody|td|th|tr|ul|time|option|summary|details)$/';
    $skip = ['script' => 1, 'style' => 1, 'noscript' => 1, 'template' => 1, 'svg' => 1, 'head' => 1, 'iframe' => 1, 'select' => 1, 'nav' => 1];
    $new = function () use (&$lines) { if (trim(end($lines)[0]) !== '') $lines[] = ['', null]; };
    $walk = function (DOMNode $n) use (&$walk, &$lines, $new, $block, $skip, $base) {
        if ($n instanceof DOMText) {
            $lines[count($lines) - 1][0] .= preg_replace('/[\s\x{00A0}]+/u', ' ', $n->data);
            return;
        }
        if (!($n instanceof DOMElement) && !($n instanceof DOMDocument)) return;
        $tag = $n instanceof DOMElement ? strtolower($n->tagName) : '';
        if (isset($skip[$tag])) return;
        $isBlock = (bool)preg_match($block, $tag);
        if ($isBlock) $new();
        if ($tag === 'a' && ($url = page_url($n->getAttribute('href'), $base)) !== '') {
            // a button with no words (an image, say) still carries its link
            if (trim($n->textContent) === '') { $new(); $lines[count($lines) - 1] = ['tickets', $url]; $new(); return; }
            if (preg_match('/ticket|book|buy|info|sold|box ?office|http|^\W*$/i', $n->textContent)) { $new(); $lines[count($lines) - 1][1] = $url; }
            else $lines[count($lines) - 1][1] ??= $url;
            foreach ($n->childNodes as $c) $walk($c);
            if (preg_match('/ticket|book|buy|info|sold|box ?office/i', $n->textContent)) $new();
            return;
        }
        foreach ($n->childNodes as $c) $walk($c);
        if ($isBlock) $new();
    };
    $walk($root);
    return array_values(array_filter(array_map(fn($l) => [trim($l[0]), $l[1]], $lines), fn($l) => $l[0] !== ''));
}

/** One gig's lines => a gig, or null. */
function page_gig(array $lines, string $act, string $today, bool $us, array &$memory, ?bool $townFirst): ?array
{
    $bits = [];
    $date = null;
    $time = null;
    $links = [];
    $all = implode(' · ', array_column($lines, 0));
    foreach ($lines as [$s, $url]) {
        // maps, clips and social pages aren't where you buy a ticket
        if ($url && !preg_match('#google\.[a-z.]+/maps|maps\.(google|apple)|goo\.gl/maps|soundclip|\.(mp3|jpe?g|png|webp)\b|(youtube|spotify|facebook|instagram)\.com#i', $url)) $links[] = [$url, $s];
        if (preg_match('/^(presale|on sale|tickets (go )?on sale)\b/i', $s)) continue;
        // blank the dates out back to front; the first one is the gig's
        $found = page_dates($s, $us);
        if ($found && !$date && mb_strlen($s) >= 140 && $found[0][0] >= 12) return null; // a sentence of news, not a listing
        if ($found && !$date) $date = $found[0];
        foreach (array_reverse($found) as $f) $s = substr_replace($s, ' | ', $f[0], $f[1]);
        $s = preg_replace_callback('/\(?\b(?:(?:doors|show|from)\b[:\s]*)?(\d{1,2})(?:[:.](\d\d))?\s*([ap])\.?m\b\.?\)?|\b([01]?\d|2[0-3]):([0-5]\d)(?::\d\d)?\b/i', function ($m) use (&$time) {
            $h = isset($m[4]) ? (int)$m[4] : (int)$m[1] % 12 + (strtolower($m[3]) === 'p' ? 12 : 0);
            $min = isset($m[4]) ? $m[5] : ($m[2] !== '' ? $m[2] : '00');
            if ($h < 24 && "$h$min" !== '000') $time ??= sprintf('%02d:%s', $h, $min);
            return ' | ';
        }, $s);
        $s = preg_replace('/\b(mon|tues?|wed(nes)?|thu(rs?)?|fri|sat(ur)?|sun)(day)?\b\.?(?=\s*(\||$|,))|\b20\d\d\b/i', ' | ', $s);
        // Prices: "€40", "From £27.50", and ones stuck on the venue with the sign lost ("Theatre Royal40").
        $s = preg_replace('/(?:\bfrom\s*)?[€£$]\s*\d+(?:[.,]\d\d?)?(?:\s*[-–\/]\s*[€£$]?\s*\d+(?:[.,]\d\d?)?)?|\b\d+(?:[.,]\d\d)?\s*(?:€|euro?s?\b)/iu', ' | ', $s);
        $s = preg_replace('/(?<=\pL)\d{2}(?:\.\d\d?)?(?=\s*(?:\||,|$))|(?<=hall|theatre|theater|church|centre|chapel|arts)\s+\d{2}(?:\.\d\d?)?(?=\s*(?:\||,|$))/iu', '', $s);
        $bits[] = $s;
    }
    if (!$date) return null;
    [$day, $guessed] = page_full_date($date, $today, $memory);
    [$venue, $town, $country, $order] = $place = page_place($bits, $act, $townFirst);
    // The ticket link: a button that says tickets, else the first link that goes off somewhere.
    $host = parse_url((string)($GLOBALS['PAGE_BASE'] ?? ''), PHP_URL_HOST);
    usort($links, fn($a, $b) => (int)(bool)preg_match('/ticket|book|buy/i', $b[1]) <=> (int)(bool)preg_match('/ticket|book|buy/i', $a[1]));
    return ['date' => $day, 'guessed' => $guessed, 'time' => $time, 'venue' => $venue, 'city' => $town, 'country' => $country, 'lat' => null, 'lon' => null,
        'url' => $links && (preg_match('/ticket|book|buy|event|info|detail/i', $links[0][1] . ' ' . $links[0][0]) || parse_url($links[0][0], PHP_URL_HOST) !== $host) ? $links[0][0] : '', 'line' => mb_substr($all, 0, 200), 'weekday' => $date[2] === null && $date[5], 'off' => (bool)preg_match('/\bcancell?ed\b/i', $all),
        'status' => preg_match('/\bpostponed\b/i', $all) ? 'postponed' : 'onsale', 'order' => $order, 'loose' => !empty($place[4])];
}

/** Gigs from plain lines: each date starts a gig (or ends one, if the page writes the date last). */
function page_from_lines(array $lines, string $act, string $today, array &$memory): array
{
    $us = page_us_dates(implode("\n", array_column($lines, 0)));
    $at = [];
    foreach ($lines as $i => [$s]) {
        // A date deep inside a long sentence is news, not a listing.
        $d = page_dates($s, $us);
        if ($d && (mb_strlen($s) < 140 || $d[0][0] < 12)) $at[] = $i;
    }
    if (!$at) return [];
    $groups = [];
    foreach ($at as $k => $i) {
        $end = min($at[$k + 1] ?? $i + 8, $i + 10, count($lines));
        $groups[] = array_slice($lines, $i, $end - $i);
    }
    // Date on a line of its own with the words above it: group each date with what came before.
    $alone = fn($i) => trim(preg_replace('/[^\pL]+/u', '', substr_replace($lines[$i][0], '', ($d = page_dates($lines[$i][0], $us)[0])[0], $d[1]))) === '';
    if (count($at) > 1 && $alone($at[0]) && $at[0] > 0 && $at[count($at) - 1] >= count($lines) - 2) {
        $before = [];
        foreach ($at as $k => $i) {
            $from = max(($at[$k - 1] ?? -1) + 1, $i - 8);
            $before[] = array_slice($lines, $from, $i - $from + 1);
        }
        $score = fn($gs) => count(array_filter($gs, function ($g) use ($act, $today, $us) { $m = []; $r = page_gig($g, $act, $today, $us, $m, null); return $r && $r['venue'] !== '' && $r['city'] !== ''; }));
        if ($score($before) > $score($groups)) $groups = $before;
    }
    return page_read_groups($groups, $act, $today, $us, $memory);
}

function page_read_groups(array $groups, string $act, string $today, bool $us, array &$memory): array
{
    $read = fn(?bool $first) => array_values(array_filter(array_map(function ($g) use ($act, $today, $us, &$memory, $first) { return page_gig($g, $act, $today, $us, $memory, $first); }, $groups)));
    $gigs = $read(null);
    // Pages are consistent: go by whether most gigs we were sure of put the town before the venue.
    $votes = array_count_values(array_map(fn($g) => $g['order'] === null ? 'x' : ($g['order'] ? 'town' : 'venue'), $gigs));
    if (($votes['town'] ?? 0) !== ($votes['venue'] ?? 0)) $gigs = $read(($votes['town'] ?? 0) > ($votes['venue'] ?? 0));
    // "Thu 4 Oct" with no year: an old news page is full of them, and each fits some year or other. If some only
    // fit long ago or far ahead, the page is old, so none of them can be trusted.
    $days = array_column(array_filter($gigs, fn($g) => $g['weekday']), 'date');
    $odd = array_filter($days, fn($d) => $d < date('Y-m-d', strtotime("$today -90 days")) || $d > date('Y-m-d', strtotime("$today +330 days")));
    foreach ($gigs as &$g) if ($g['weekday'] && ($g['date'] > date('Y-m-d', strtotime("$today +330 days")) || count($odd) > count($days) * 0.1)) $g['guessed'] = true;
    unset($g);
    return $gigs;
}

/** Gigs from a page's layout: the box around each date, up to where the next date's box begins. */
function page_from_boxes(DOMXPath $x, string $base, string $act, string $today, array &$memory): array
{
    $body = $x->query('//body')->item(0);
    if (!$body) return [];
    $us = page_us_dates($body->textContent);
    $count = new SplObjectStorage(); // how many dates are inside each element
    $own = [];
    foreach ($x->query('//body//*[not(self::script or self::style or self::noscript or self::template)]') as $el) {
        $s = preg_replace('/[\s\x{00A0}]+/u', ' ', $el->textContent);
        if (strlen($s) > 400 || !page_dates($s, $us)) continue;
        // the innermost element with the whole date in it
        foreach ($el->childNodes as $c) if ($c instanceof DOMElement && page_dates(preg_replace('/[\s\x{00A0}]+/u', ' ', $c->textContent), $us)) continue 2;
        $own[] = $el;
        for ($n = $el; $n instanceof DOMElement; $n = $n->parentNode) $count[$n] = ($count[$n] ?? 0) + 1;
    }
    $groups = [];
    $seen = new SplObjectStorage();
    foreach ($own as $el) {
        $box = $el;
        // Grow until the next step up would take in another gig's date (the same date twice in one box is fine).
        while ($box->parentNode instanceof DOMElement && $box->parentNode !== $body) {
            $up = $box->parentNode;
            if ($count[$up] > 1) {
                $days = [];
                foreach (page_dates(implode(' | ', array_column(page_lines($up, $base), 0)), $us) as $d) $days["$d[3]-$d[4]"] = 1;
                if (count($days) > 1 || $count[$up] > 3) break;
            }
            if (strlen($up->textContent) > 1500) break;
            $box = $up;
        }
        if (isset($seen[$box])) continue;
        $seen[$box] = true;
        $groups[] = page_lines($box, $base);
    }
    return page_read_groups($groups, $act, $today, $us, $memory);
}

/** "VICAR STREET" => "Vicar Street", leaving initials like INEC and TF alone. */
function page_case(string $s, bool $town = false): string
{
    if (!preg_match('/\p{Lu}{2}/u', $s) || preg_match('/\p{Ll}/u', $s) || (!$town && mb_strlen($s) < 5)) return $s;
    return preg_replace_callback('/[\pL\'’\d]+/u', fn($m) => preg_match('/^(INEC|TLT|TF|SEC|SSE|NCH|UCH|GAA|RDS|RNCM|ICC|NEC|MAC|UK|DC|[^AEIOUY]{2,4})$/', $m[0]) && $m[0] !== 'ST' ? $m[0]
        : mb_strtoupper(mb_substr($m[0], 0, 1)) . mb_strtolower(mb_substr($m[0], 1)), $s);
}

/** Tidies a list: no repeats, past gigs, cancelled gigs or other countries (those are counted, not listed). */
function page_tidy(array $gigs, string $act, string $today): array
{
    $out = ['gigs' => [], 'past' => 0, 'abroad' => 0, 'cancelled' => 0];
    usort($gigs, fn($a, $b) => strcmp($a['date'], $b['date']));
    $seen = [];
    foreach ($gigs as $g) {
        if ($g['venue'] === '' && $g['city'] === '') continue; // a date with no place isn't a gig
        $id = 'pg-' . substr(md5($g['date'] . '|' . tours_norm($g['venue'] . ' ' . $g['city'])), 0, 16);
        if (isset($seen[$id])) continue;
        $seen[$id] = true;
        if ($g['date'] < $today) { $out['past']++; continue; }
        if ($g['off']) { $out['cancelled']++; continue; }
        if ($g['country'] === '') { $out['abroad']++; continue; }
        if ($g['date'] > (string)((int)substr($today, 0, 4) + 3)) continue;
        if (!preg_match('#^https?://#i', $g['url']) || strlen($g['url']) > 600) $g['url'] = '';
        $g['url'] = preg_replace('#^http://#i', 'https://', $g['url']);
        [$g['venue'], $g['city']] = [page_case($g['venue']), page_case($g['city'], true)];
        $g['venue'] = trim(preg_replace('/\s*\b(box office|(extra |second |new )?(show|date)s? added)\b\s*/i', ' ', $g['venue']));
        unset($g['off'], $g['order'], $g['weekday']);
        $out['gigs'][] = ['id' => $id] + $g;
    }
    return $out;
}

/** How good a reading is: gigs with both a venue and a town count most. */
function page_score(array $gigs): int
{
    $n = 0;
    foreach ($gigs as $g) $n += $g['venue'] !== '' && $g['city'] !== '' ? 3 : ($g['venue'] !== '' || $g['city'] !== '' ? 1 : 0);
    return $n;
}

/** Reads the gigs out of one page's HTML. */
function page_read(string $html, string $base, string $act, string $today, array &$memory): array
{
    $GLOBALS['PAGE_BASE'] = $base; // so a gig's links can be told from ones to the band's other pages
    $x = page_dom($html);
    $best = page_structured($x, $base);
    // The page's own data only lists some gigs on some sites, so take whichever reading finds most.
    foreach (['page_from_boxes', 'lines'] as $how) {
        $m = $memory;
        $body = $x->query('//body')->item(0);
        $try = $how === 'lines' ? ($body ? page_from_lines(page_lines($body, $base), $act, $today, $m) : []) : page_from_boxes($x, $base, $act, $today, $m);
        if (page_score($try) > page_score($best)) { $best = $try; $memory = $m; }
    }
    return $best;
}

/** Reads a tour page; given a home page with a link to the tour page, reads that instead if it has more. */
function page_find(string $url, string $act, array &$memory): array
{
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) $url = 'https://' . $url;
    $today = date('Y-m-d');
    [$url, $html] = page_get($url);
    $x = page_dom($html);
    $title = '';
    foreach (['//meta[@property="og:site_name"]/@content', '//title'] as $path) if ($title === '') $title = trim((string)$x->evaluate("string($path)"));
    $act = $act !== '' ? $act : page_guess_act($title, $url);
    $gigs = page_read($html, $url, $act, $today, $memory);
    $widget = page_widget($html);
    $named = str_contains(str_replace(' ', '', tours_norm($title . ' ' . $x->evaluate('string(//body)') . ' ' . parse_url($url, PHP_URL_HOST))), str_replace(' ', '', tours_norm($act)));
    if (!$gigs || in_array(parse_url($url, PHP_URL_PATH) ?: '/', ['/', '/home', '/index.html'], true)) {
        $host = preg_replace('/^www\./', '', (string)parse_url($url, PHP_URL_HOST));
        $tried = [$url => 1]; // up to three likely links; the one with the most gigs wins
        foreach ($x->query('//a[@href]') as $a) {
            $to = preg_replace('/#.*$/', '', page_url($a->getAttribute('href'), $url));
            if ($to === '' || isset($tried[$to]) || preg_replace('/^www\./', '', (string)parse_url($to, PHP_URL_HOST)) !== $host) continue;
            if (!preg_match('#(^|[/_-])(tour|tours|gigs?|live|dates|tour-?dates|shows|concerts|events)([/_.-]|$)#i', (string)parse_url($to, PHP_URL_PATH))) continue;
            if (count($tried) > 3) break;
            $tried[$to] = 1;
            try { [$to, $html2] = page_get($to); } catch (RuntimeException) { continue; }
            $m = $memory;
            $more = page_read($html2, $to, $act, $today, $m);
            if (page_score($more) > page_score($gigs)) { $gigs = $more; $url = $to; $memory = $m; $widget = null; }
            elseif (!$gigs) $widget ??= page_widget($html2);
        }
    }
    // A link on their own site is only a ticket link if it says so; otherwise the tour page is the better place to go.
    return ['url' => $url, 'act' => $act, 'named' => $named, 'widget' => $gigs ? null : $widget] + page_tidy($gigs, $act, $today);
}

/** The gig box some bands use, which fills in after the page loads, so there's nothing in the page to read. */
function page_widget(string $html): ?string
{
    foreach (['bandsintown' => 'Bandsintown', 'songkick' => 'Songkick', 'seated.com' => 'Seated'] as $k => $name) {
        if (preg_match('#<(script|iframe)[^>]+' . preg_quote($k, '#') . '|class=["\'][^"\']*(bit-widget|songkick-widget)|seated-[a-z0-9-]*-?(artist|events)#i', $html) && stripos($html, $k) !== false) return $name;
    }
    return null;
}

/** The band's name from the page's title, matched to one on the list if it can be. */
function page_guess_act(string $title, string $url): string
{
    $acts = array_column(tours_acts()['acts'], 'name');
    usort($acts, fn($a, $b) => strlen($b) <=> strlen($a));
    $t = ' ' . tours_norm($title) . ' ';
    foreach ($acts as $a) if (str_contains($t, ' ' . tours_norm($a) . ' ')) return $a;
    $h = preg_replace('/[^a-z0-9]/', '', strtolower((string)parse_url($url, PHP_URL_HOST)));
    foreach ($acts as $a) if (strlen($k = str_replace(' ', '', tours_norm($a))) > 4 && str_contains($h, $k)) return $a;
    foreach (preg_split('/\s*[|•·–—:]\s*|\s+-\s+/u', $title) as $p) {
        if ($p !== '' && mb_strlen($p) <= 60 && !preg_match('/\b(tour|dates|gigs?|live|home|official|shows|events|tickets|welcome|website)\b/i', $p)) return $p;
    }
    return '';
}

/* ---------- where each venue is ---------- */

/**
 * Fills in where each gig is, so "Near me" and "Pint nearby" work: the venue itself from Photon (free
 * OpenStreetMap search), or else the town. Answers are kept in data/tour-places.json. Stops after $seconds.
 */
function page_locate(array $gigs, float $seconds): array
{
    $file = tours_dir() . '/tour-places.json';
    $cache = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $stop = microtime(true) + $seconds;
    $towns = page_towns();
    $asked = false;
    $fails = 0;
    foreach ($gigs as &$g) {
        if ($g['lat'] !== null || $g['country'] === '') continue;
        $town = $towns[tours_norm($g['city'])] ?? null;
        if ($town && $g['country'] && $town[0] !== $g['country']) $town = null;
        $key = tours_norm($g['venue'] . ' ' . $g['city']) . '|' . ($g['country'] ?? '');
        $hit = $cache[$key] ?? null;
        if ((!$hit || $hit['at'] < time() - 120 * 86400) && $fails < 2 && microtime(true) < $stop) {
            if ($asked) usleep(300000);
            $asked = true;
            $hit = page_ask_place($g, $town);
            if ($hit === null) $fails++;
            else $cache[$key] = $hit + ['at' => time()];
        }
        if (!empty($hit['country'])) $g['country'] ??= $hit['country'];
        elseif (isset($hit['country']) && $hit['found'] && $g['country'] === null) $g['country'] = '';
        if (!empty($hit['venue'])) $g['placed'] = true;
        if (!empty($hit['lat'])) { $g['lat'] = $hit['lat']; $g['lon'] = $hit['lon']; }
        elseif ($town && $town[1] !== null) { $g['lat'] = round($town[1], 5); $g['lon'] = round($town[2], 5); }
    }
    unset($g);
    if ($asked) tours_write($file, $cache);
    return $gigs;
}

/** One question to Photon; null if it isn't answering. */
function page_ask_place(array $g, ?array $town): ?array
{
    $place = ['GB' => 'United Kingdom', 'IE' => 'Ireland'][$g['country'] ?? ''] ?? '';
    $none = ['found' => false, 'country' => null, 'lat' => null, 'lon' => null];
    foreach (array_unique([trim("{$g['venue']}, {$g['city']}", ', '), $g['city']]) as $i => $words) {
        if ($words === '') continue;
        $ch = curl_init(cfg('photon_url', 'https://photon.komoot.io/api/') . '?' . http_build_query(['q' => trim("$words, $place", ', '), 'limit' => 5, 'lang' => 'en']));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_USERAGENT => 'craic.online']);
        $d = json_decode((string)curl_exec($ch), true);
        $ok = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($ch);
        if (!$ok || !is_array($d)) return null;
        foreach ($d['features'] ?? [] as $f) {
            $p = $f['properties'] ?? [];
            [$lon, $lat] = ($f['geometry']['coordinates'] ?? []) + [null, null];
            if (!is_numeric($lat) || !is_numeric($lon)) continue;
            $c = strtoupper((string)($p['countrycode'] ?? ''));
            $c = in_array($c, TOURS_COUNTRIES, true) ? $c : '';
            if ($g['country'] && $c !== $g['country']) continue;
            // It has to be in the right town, or the search has found a namesake somewhere else.
            $near = $town && $town[1] !== null ? hypot(($lat - $town[1]) * 111.32, ($lon - $town[2]) * 111.32 * cos(deg2rad((float)$lat))) < 25
                : in_array(tours_norm($g['city']), array_map(fn($k) => tours_norm((string)($p[$k] ?? '')), ['city', 'town', 'village', 'county', 'district', 'locality', 'name']), true);
            if (!$near) continue;
            return ['found' => true, 'venue' => $i === 0 && tours_norm((string)($p['name'] ?? '')) !== tours_norm($g['city']), 'country' => $c, 'lat' => $c ? round((float)$lat, 5) : null, 'lon' => $c ? round((float)$lon, 5) : null];
        }
        if ($i === 0) usleep(300000);
    }
    return $none;
}

/* ---------- searching for a band's website ---------- */

function page_wikidata(array $params): array
{
    for ($try = 0; $try < 4; $try++) {
        $wait = 0;
        $ch = curl_init(cfg('wikidata_url', 'https://www.wikidata.org/w/api.php') . '?' . http_build_query($params + ['format' => 'json', 'maxlag' => 5]));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'craic.online gigs (+https://craic.online)',
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$wait) { if (preg_match('/^retry-after:\s*(\d+)/i', $h, $m)) $wait = (int)$m[1]; return strlen($h); }]);
        $d = json_decode((string)curl_exec($ch), true);
        $ok = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($ch);
        if ($ok && is_array($d) && !isset($d['error'])) { usleep(500000); return $d; }
        if (!$wait || $wait > 60) break;
        sleep($wait + 2 * $try); // busy: wait as long as it asks
    }
    throw new RuntimeException('The website search isn\'t answering.');
}
/** A band's official website, or null. The name has to match and it has to be a music act, Irish ones first. */
function page_search_site(string $name): ?string
{
    // Ones already looked up are in the starting list.
    foreach (json_decode((string)file_get_contents(__DIR__ . '/irish-acts.json'), true)['acts'] as $a) if ($a['name'] === $name && !empty($a['site'])) return $a['site'];
    $want = tours_norm($name);
    $ids = [];
    foreach (array_unique([$name, preg_replace('/^the\s+/i', '', $name)]) as $try) {
        $r = page_wikidata(['action' => 'wbsearchentities', 'search' => $try, 'language' => 'en', 'uselang' => 'en', 'type' => 'item', 'limit' => 15]);
        foreach ($r['search'] ?? [] as $s) {
            if (tours_norm((string)($s['label'] ?? '')) !== $want && tours_norm((string)($s['match']['text'] ?? '')) !== $want) continue;
            $about = (string)($s['description'] ?? '');
            if (!preg_match('/\b(band|group|music\w*|singer\w*|songwriter|folk|fiddler|duo|trio|vocal\w*|guitarist|accordion\w*|ensemble|dance|dancing|show)\b/i', $about)
                || preg_match('/\b(album|song|single|ep|film|episode|series|record label|genre)\b/i', $about)) continue;
            $ids[$s['id']] = preg_match('/\b(irish|ireland|northern irish|celtic)\b/i', $about) ? 1 : 0;
        }
    }
    if (!$ids) return null;
    arsort($ids);
    $r = page_wikidata(['action' => 'wbgetentities', 'ids' => implode('|', array_slice(array_keys($ids), 0, 10)), 'props' => 'claims']);
    foreach ($ids as $id => $_) {
        $sites = array_filter($r['entities'][$id]['claims']['P856'] ?? [], fn($c) => ($c['rank'] ?? '') !== 'deprecated' && empty($c['qualifiers']['P582'])); // not ones that have ended
        usort($sites, fn($a, $b) => ($b['rank'] === 'preferred') <=> ($a['rank'] === 'preferred'));
        $url = (string)($sites[0]['mainsnak']['datavalue']['value'] ?? '');
        // A Facebook or Bandcamp address isn't a website we can read dates from.
        if (preg_match('#^https?://#i', $url) && !preg_match('#(facebook|instagram|twitter|x|youtube|myspace|bandcamp|soundcloud|spotify)\.com#i', (string)parse_url($url, PHP_URL_HOST))) return $url;
    }
    return null;
}

/** Sure enough to go up without anyone checking: a full date, and a venue in a UK or Irish town we know. */
function page_sure(array $g): bool
{
    $town = page_towns()[tours_norm(preg_replace('/\s+\d{1,2}$/', '', $g['city']))] ?? null;
    // The town is one we know, or the map search found the venue there. ("Hotel Kilmore" alone isn't proof it's in Kilmore.)
    $known = !empty($g['placed']) || ($town && $town[0] === $g['country'] && empty($g['loose']));
    return !$g['guessed'] && $g['city'] !== '' && $known && in_array($g['country'], TOURS_COUNTRIES, true)
        && mb_strlen($g['venue']) > 2 && mb_strlen($g['venue']) <= 70 && str_word_count($g['venue']) <= 9
        && preg_match('/^[\p{Lu}\d]/u', $g['venue']) && !preg_match('/https?|www\.|\bhere\b|\btb[ac]\b|\blink\b|\bshop\b|highlight|click|\.\s*$/i', $g['venue'])
        && !preg_match('/\b(album|single|ep|video|release[ds]?|announc\w+|on sale|presale|competition|livestream|radio|newsletter|posted|we|our|you)\b/i', $g['venue'])
        && !preg_match('/\b(new album|new single|out now|release date|competition|live ?stream|posted (on|by))\b/i', $g['line']);
}

/* ---------- saved pages ---------- */

function pages_all(): array
{
    $f = tours_dir() . '/tour-pages.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}
/** Changes the saved pages with nobody else writing at the same time. */
function pages_change(callable $fn): void
{
    $lock = fopen(tours_dir() . '/tour-pages.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Couldn\'t save on the server.');
    $all = pages_all();
    $fn($all);
    tours_write(tours_dir() . '/tour-pages.json', $all);
    flock($lock, LOCK_UN);
    fclose($lock);
}

/** What the admin chose for a gig: their wording if they changed it, or null if they left it out. */
function page_apply(array $g, array $page): ?array
{
    if (in_array($g['id'], $page['skip'] ?? [], true)) return null;
    $fix = $page['fix'][$g['id']] ?? null;
    if ($fix) {
        if ($fix['venue'] !== $g['venue'] || $fix['city'] !== $g['city'] || $fix['country'] !== $g['country']) $g['lat'] = $g['lon'] = null;
        $g = $fix + $g;
    }
    return $g;
}

/** Bands never read yet (new ones, or the last run was cut short or the search was busy), at most once an hour. */
function pages_unfinished(): bool
{
    if (!class_exists('DOMDocument')) return false; // needs the php-xml package: deploy/setup.sh installs it
    $tried = tours_dir() . '/tour-pages-' . PAGE_READER . '.now';
    if (is_file($tried) && filemtime($tried) > time() - 3600) return false;
    return (bool)array_diff(array_column(tours_acts()['acts'], 'name'), array_map('strval', array_keys(array_filter(pages_all(), 'page_current'))));
}
/** Read by this version of the reader, or not to be read at all. */
function page_current(array $page): bool
{
    return !empty($page['off']) || ($page['reader'] ?? 1) === PAGE_READER;
}

/**
 * Reads every band's page, first searching for the website of any band without one. A page that can't be read, or
 * suddenly has nothing, keeps the gigs it had. Bands done in the last few hours are left alone.
 */
function pages_refresh(?callable $log = null): void
{
    $log ??= fn() => null;
    $today = date('Y-m-d');
    $down = 0;
    if (!class_exists('DOMDocument')) { $log('PHP\'s xml package isn\'t installed, so the bands\' pages can\'t be read.'); return; }
    // Which band is being read, so if one ever brings the whole run down it's passed over next time.
    $now = tours_dir() . '/tour-pages-' . PAGE_READER . '.now';
    $stuck = is_file($now) ? trim((string)file_get_contents($now)) : '';
    if ($stuck !== '') pages_change(function (array &$all) use ($stuck) {
        $all[$stuck] = ['reader' => PAGE_READER, 'checked' => time(), 'error' => 'Their website couldn\'t be read last time.'] + ($all[$stuck] ?? ['url' => '', 'auto' => true, 'searched' => time(), 'gigs' => [], 'at' => microtime(true)]);
    });
    file_put_contents($now, '');
    $seeded = array_filter(array_column(json_decode((string)file_get_contents(__DIR__ . '/irish-acts.json'), true)['acts'], 'site', 'name'));
    foreach (array_column(tours_acts()['acts'], 'name') as $act) {
        $page = pages_all()[$act] ?? null;
        $current = $page && page_current($page);
        if (!empty($page['off']) || ($current && ($page['checked'] ?? 0) > time() - 6 * 3600)) continue;
        file_put_contents($now, $act);
        $url = $page['url'] ?? '';
        $auto = $page ? !empty($page['auto']) : true;
        // A site we found that has stopped working: look for a new address once a month.
        if ($auto && !empty($page['error']) && ($page['searched'] ?? 0) < time() - 30 * 86400) $url = '';
        $new = ['searched' => $page['searched'] ?? null];
        $error = $gigs = null;
        $unsure = 0;
        $memory = $page['years'] ?? [];
        try {
            if ($url === '') {
                // Look for the website; ask again once a month if there wasn't one.
                if (($down > 2 && !isset($seeded[$act])) || ($current && ($page['searched'] ?? 0) > time() - 30 * 86400)) continue;
                try { $url = (string)page_search_site($act); } catch (RuntimeException $e) { $down++; $log("$act: " . $e->getMessage()); continue; }
                $new['searched'] = time();
                $auto = true;
            }
            if ($url !== '') {
                $r = page_find($url, $act, $memory);
                if ($auto && empty($r['named'])) { $url = ''; throw new RuntimeException('The website found for them doesn\'t seem to be theirs.'); }
                $url = $r['url'];
                $all = [];
                foreach ($r['gigs'] as $g) if ($g = page_apply($g, $page ?? [])) $all[] = $g;
                $all = page_locate($all, 120);
                $ok = fn($g) => page_sure($g) || isset($page['fix'][$g['id']]) || in_array($g['id'], $page['yes'] ?? [], true);
                $gigs = array_values(array_filter($all, $ok));
                $unsure = count(array_filter($all, fn($g) => $g['country'] !== '')) - count($gigs);
                $nothing = !$r['gigs'] && !$r['past'] && !$r['abroad'];
                if ($nothing) {
                    $error = $r['widget'] ? "Their dates sit inside a {$r['widget']} box, which can't be read." : 'No gig dates could be read on their website.';
                    if ($current && array_filter($page['gigs'] ?? [], fn($g) => $g['date'] >= $today)) $gigs = null; // keep what was there
                }
            }
        } catch (RuntimeException $e) { $error = $e->getMessage(); }
        // One odd page mustn't stop the rest of the bands.
        catch (Throwable $e) { $gigs = null; $error = 'Something on their website couldn\'t be read.'; error_log("gigs: $act: " . $e->getMessage()); }
        pages_change(function (array &$all) use ($act, $page, $gigs, $memory, $error, $url, $auto, $new, $unsure) {
            if (($all[$act]['at'] ?? null) !== ($page['at'] ?? null) || !empty($all[$act]['off'])) return; // changed on the setup page meanwhile
            $was = $all[$act] ?? ['gigs' => [], 'at' => microtime(true)];
            // Dates pasted in by hand stay: they aren't on the page.
            if ($gigs !== null) {
                $ids = array_column($gigs, 'id');
                foreach ($was['gigs'] as $g) if (!empty($g['pasted']) && !in_array($g['id'], $ids, true)) $gigs[] = $g;
            }
            $all[$act] = $new + ['reader' => PAGE_READER, 'url' => $url, 'auto' => $auto, 'gigs' => $gigs ?? $was['gigs'], 'years' => $memory, 'unsure' => $unsure, 'checked' => time(), 'error' => $error] + $was;
        });
        if ($gigs) tours_publish(); // show them as they're found: a full run takes a while
        $log("$act (own site " . ($url ?: 'not found') . '): ' . ($error ?? count($gigs ?? []) . " gigs, $unsure unsure"));
        sleep(1);
    }
    file_put_contents($now, '');
}

/** What the ticket button says for a link on a band's page. */
function page_ticket_name(string $url): string
{
    $h = strtolower((string)parse_url($url, PHP_URL_HOST));
    foreach (['ticketmaster' => 'Ticketmaster', 'skiddle' => 'Skiddle', 'eventbrite' => 'Eventbrite', 'seetickets' => 'See Tickets', 'dice.fm' => 'Dice', 'ticketweb' => 'TicketWeb', 'wegottickets' => 'WeGotTickets', 'gigantic' => 'Gigantic', 'ents24' => 'Ents24'] as $k => $n) if (str_contains($h, $k)) return $n;
    return 'Box office';
}

/** data/tours.json = the ticket sites' gigs (data/tours-sites.json) with the bands' own pages laid over them. */
function tours_publish(): array
{
    $dir = tours_dir();
    $read = fn($f) => is_file("$dir/$f") ? json_decode((string)file_get_contents("$dir/$f"), true) : null;
    // First time: everything already published came from the ticket sites.
    $base = $read('tours-sites.json') ?? $read('tours.json') ?? ['styles' => tours_acts()['styles'], 'events' => []];
    $events = $base['events'] ?? [];
    $style = array_column(tours_acts()['acts'], 'style', 'name');
    foreach (pages_all() as $act => $page) {
        $act = (string)$act;
        if (!isset($style[$act])) continue;
        foreach ($page['gigs'] as $g) {
            // Far-off dates from before a better reader came along may be old ones misread: hold them till it's read again.
            if (!page_current($page) && $g['date'] > date('Y-m-d', strtotime('+330 days'))) continue;
            $mine = $page['url'] ?? '';
            $ticket = $g['url'] !== '' && tours_norm($g['url']) !== tours_norm($mine) && parse_url($g['url'], PHP_URL_HOST) !== parse_url($mine, PHP_URL_HOST)
                ? ['source' => page_ticket_name($g['url']), 'url' => $g['url']]
                : (($link = $g['url'] ?: $mine) !== '' ? ['source' => PAGE_SOURCE, 'url' => $link] : null);
            foreach ($events as &$e) {
                // A band is only in one town on a night, so the same day near the same place is the same gig.
                if ($e['act'] !== $act || $e['date'] !== $g['date'] || !(tours_same_gig($e, $g) || tours_norm($e['city']) === tours_norm($g['city']))) continue;
                if ($ticket && $ticket['source'] !== PAGE_SOURCE && !in_array($ticket['source'], array_column($e['tickets'] ?? [], 'source'), true)) $e['tickets'][] = $ticket;
                foreach (['lat', 'lon', 'time'] as $f) $e[$f] ??= $g[$f];
                continue 2;
            }
            unset($e);
            $events[] = ['id' => 'pg-' . substr(md5(tours_norm($act) . $g['id']), 0, 16), 'act' => $act, 'style' => $style[$act], 'title' => $act, 'date' => $g['date'], 'time' => $g['time'], 'venue' => $g['venue'],
                'city' => $g['city'], 'country' => $g['country'], 'lat' => $g['lat'], 'lon' => $g['lon'], 'status' => $g['status'] ?? 'onsale',
                'tickets' => $ticket ? [$ticket] : [], 'url' => $ticket['url'] ?? ''];
        }
        unset($e);
    }
    usort($events, fn($a, $b) => [$a['date'], $a['time'] ?? '', $a['act']] <=> [$b['date'], $b['time'] ?? '', $b['act']]);
    if (!is_file("$dir/tours-sites.json")) tours_write("$dir/tours-sites.json", $base);
    tours_write("$dir/tours.json", ['updated' => time(), 'styles' => $base['styles'] ?? tours_acts()['styles'], 'events' => $events]);
    return $events;
}

/* ---------- links the admin has put right, and gigs they've taken off ---------- */

/** Kept by band, day and town, so a fix holds when the lists are read again: data/tour-fixes.json. */
function gig_fix_key(array $e): string
{
    return tours_norm((string)$e['act']) . '|' . $e['date'] . '|' . tours_norm((string)$e['city']);
}
function gig_fixes(): array
{
    $f = tours_dir() . '/tour-fixes.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}
function gig_fixes_change(callable $fn): void
{
    $lock = fopen(tours_dir() . '/tour-fixes.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Couldn\'t save on the server.');
    $all = array_filter(gig_fixes(), fn($x) => $x['date'] >= date('Y-m-d', strtotime('-7 days')));
    $fn($all);
    tours_write(tours_dir() . '/tour-fixes.json', $all);
    flock($lock, LOCK_UN);
    fclose($lock);
}
function gig_fixes_apply(array $events): array
{
    $fixes = gig_fixes();
    $out = [];
    foreach ($events as $e) {
        $x = $fixes[gig_fix_key($e)] ?? null;
        if (!empty($x['hide'])) continue;
        if (!empty($x['url'])) { $e['tickets'] = [['source' => page_ticket_name($x['url']), 'url' => $x['url']]]; $e['url'] = $x['url']; unset($e['vague']); }
        if (!empty($x['time'])) $e['time'] ??= $x['time'];
        $out[] = $e;
    }
    return $out;
}

/** Opens a link and looks for the gig on it: ['ok' => bool, 'say' => what we found, 'time' => start time if it gives one]. */
function gig_check_link(string $url, array $e): array
{
    try { [$at, $html] = page_get($url); }
    catch (RuntimeException $x) { return ['ok' => false, 'say' => rtrim($x->getMessage(), '.') . ', so we couldn\'t check it.']; }
    $x = page_dom($html);
    foreach (iterator_to_array($x->query('//script[not(@type="application/ld+json")]|//style')) as $n) $n->parentNode->removeChild($n);
    $text = preg_replace('/[\s\x{00A0}]+/u', ' ', $x->evaluate('string(//title)') . ' | ' . implode(' | ', array_column(page_lines($x->query('//body')->item(0) ?? $x->document, $at), 0)) . ' | ' . $x->evaluate('string(//script[@type="application/ld+json"])'));
    $norm = ' ' . tours_norm($text) . ' ';
    $act = str_contains($norm, ' ' . tours_norm($e['act']) . ' ');
    $day = false;
    $days = [];
    foreach (page_dates($text, page_us_dates($text)) as [, , $y, $mon, $d]) {
        if ($y !== null && $y !== (int)substr($e['date'], 0, 4)) continue;
        $this_ = sprintf('%02d-%02d', $mon, $d);
        if ($this_ === substr($e['date'], 5)) $day = true;
        elseif ($y !== null && sprintf('%04d-%s', $y, $this_) >= date('Y-m-d')) $days[sprintf('%04d-%s', $y, $this_)] = 1;
    }
    $when = date('j F', strtotime($e['date']));
    if ($act && $day) {
        $memory = [];
        $time = null;
        foreach (page_read($html, $at, $e['act'], date('Y-m-d'), $memory) as $g) if ($g['date'] === $e['date']) $time ??= $g['time'];
        return ['ok' => true, 'say' => "That page has {$e['act']} on $when.", 'time' => $time];
    }
    if ($act) {
        ksort($days);
        return ['ok' => false, 'say' => "That page mentions {$e['act']}, but not $when." . ($days ? ' The dates on it are ' . implode(', ', array_map(fn($d) => date('j M', strtotime($d)), array_slice(array_keys($days), 0, 3))) . (count($days) > 3 ? ' and more' : '') . '.' : '')];
    }
    return ['ok' => false, 'say' => "That page doesn't mention {$e['act']}."];
}

/** POST /api/tours/gig (admin): {id, url} changes a gig's ticket link, {id, hide} takes it off. GET lists the changes; {key, undo} undoes one. */
function gig_fix_api(array $u, string $method): void
{
    if ($method === 'GET') {
        $out = [];
        foreach (gig_fixes() as $k => $x) if ($x['date'] >= date('Y-m-d')) $out[] = ['key' => $k] + $x;
        usort($out, fn($a, $b) => strcmp($a['date'], $b['date']));
        // Gigs whose link doesn't open the show itself, for the admin to put right.
        $d = json_decode((string)@file_get_contents(tours_dir() . '/tours.json'), true) ?: [];
        $on = array_column(tours_acts()['acts'], 'name');
        $check = [];
        foreach (gig_fixes_apply(gig_links_apply($d['events'] ?? [])) as $e) {
            if ($e['date'] < date('Y-m-d') || !in_array($e['act'], $on, true) || (empty($e['vague']) && $e['url'] !== '')) continue;
            $check[] = ['id' => $e['id'], 'act' => $e['act'], 'date' => $e['date'], 'venue' => $e['venue'], 'city' => $e['city'], 'url' => $e['url'], 'why' => $e['vague'] ?? 'none'];
        }
        out(['fixes' => $out, 'check' => $check]);
    }
    if ($method !== 'POST') fail('Use POST.', 405);
    $b = body();
    if (!empty($b['undo'])) {
        $key = (string)($b['key'] ?? '');
        if (!isset(gig_fixes()[$key])) fail('That change isn\'t there any more.');
        gig_fixes_change(function (array &$all) use ($key) { unset($all[$key]); });
        audit('gig-fix-undone', $u, $key);
        out(['ok' => true]);
    }
    $d = json_decode((string)@file_get_contents(tours_dir() . '/tours.json'), true) ?: [];
    $e = null;
    foreach ($d['events'] ?? [] as $x) if ((string)$x['id'] === (string)($b['id'] ?? '') && (string)$x['act'] === (string)($b['act'] ?? $x['act'])) { $e = $x; break; }
    if (!$e) fail('That gig isn\'t on the list any more. Reload the page.', 404);
    $fix = ['act' => $e['act'], 'date' => $e['date'], 'venue' => $e['venue'], 'city' => $e['city'], 'at' => time()];
    if (!empty($b['hide'])) {
        gig_fixes_change(function (array &$all) use ($e, $fix) { $all[gig_fix_key($e)] = ['hide' => true] + $fix; });
        audit('gig-taken-off', $u, $e['act'], ['date' => $e['date'], 'venue' => $e['venue']]);
        out(['ok' => true]);
    }
    $url = trim((string)($b['url'] ?? ''));
    if ($url === '') fail('Paste the right link first.');
    if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) $url = 'https://' . $url;
    $url = preg_replace('#^http://#i', 'https://', $url);
    if (!preg_match('#^https://[^\s"<>]{4,600}$#', $url)) fail('That doesn\'t look like a web address.');
    if (rate_limited('giglink:' . $u['id'], 60, 3600)) fail('Lots of links: wait a few minutes.', 429);
    try { page_host($url); } catch (RuntimeException $x) { fail($x->getMessage()); }
    $r = gig_check_link($url, $e);
    if (!$r['ok'] && empty($b['anyway'])) out(['ok' => false, 'say' => $r['say']]);
    gig_fixes_change(function (array &$all) use ($e, $fix, $url, $r) { $all[gig_fix_key($e)] = ['url' => $url, 'time' => $r['time'] ?? null, 'checked' => $r['ok']] + $fix; });
    audit('gig-link-changed', $u, $e['act'], ['date' => $e['date'], 'was' => $e['url'] ?? '', 'now' => $url]);
    out(['ok' => true, 'say' => $r['say'], 'url' => $url]);
}

/* ---------- the setup page's requests: /api/tours/pages/... (admin only, checked by the caller) ---------- */

function pages_api(array $u, string $method, string $do): void
{
    if ($method === 'GET' && $do === '') {
        $out = [];
        $on = array_column($acts = tours_acts()['acts'], 'name');
        foreach (pages_all() as $act => $p) {
            if (!in_array((string)$act, $on, true)) continue;
            $out[] = ['act' => (string)$act, 'url' => $p['url'] ?? '', 'auto' => !empty($p['auto']), 'off' => !empty($p['off']), 'unsure' => $p['unsure'] ?? 0, 'checked' => $p['checked'] ?? null, 'error' => $p['error'] ?? null,
                'gigs' => count(array_filter($p['gigs'], fn($g) => $g['date'] >= date('Y-m-d')))];
        }
        usort($out, fn($a, $b) => strcasecmp($a['act'], $b['act']));
        out(['pages' => $out, 'left' => count($acts) - count($out)]);
    }
    if ($method !== 'POST') fail('Use POST.', 405);
    $b = body();
    $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string)($b['name'] ?? ''))), 0, 80);
    $list = tours_acts();
    $listed = null;
    foreach ($list['acts'] as $a) if ($name !== '' && tours_norm($a['name']) === tours_norm($name)) $listed = $a;
    if ($listed) $name = $listed['name'];

    if ($do === 'find') {
        $url = trim((string)($b['url'] ?? ''));
        $text = trim(mb_substr((string)($b['text'] ?? ''), 0, 60000));
        if ($url === '' && $text === '') fail('Paste the address of the band\'s tour page.');
        if (rate_limited('tourpage:' . $u['id'], 60, 3600)) fail('Lots of pages: wait a few minutes.', 429);
        $memory = [];
        $today = date('Y-m-d');
        if ($text !== '') {
            $lines = array_values(array_filter(array_map(fn($l) => [trim(preg_replace('/\t+/', ' | ', $l)), null], preg_split('/\R/u', $text)), fn($l) => $l[0] !== ''));
            $r = ['url' => '', 'act' => $name, 'widget' => null] + page_tidy(page_from_lines($lines, $name, $today, $memory), $name, $today);
            if (!$r['gigs'] && !$r['past'] && !$r['abroad']) fail('No dates in that. Copy the part of the page with the dates and venues and paste it again.');
        } else {
            try { $r = page_find(mb_substr($url, 0, 500), $name, $memory); }
            catch (RuntimeException $e) { out(['gigs' => [], 'problem' => $e->getMessage(), 'act' => $name, 'url' => (preg_match('#^https?://#i', $url) ? '' : 'https://') . mb_substr($url, 0, 500)]); }
        }
        $r['gigs'] = page_locate($r['gigs'], 20);
        $abroad = count($r['gigs']);
        $r['gigs'] = array_values(array_filter($r['gigs'], fn($g) => $g['country'] !== ''));
        $r['abroad'] += $abroad - count($r['gigs']);
        $was = $r['act'] !== '' ? (pages_all()[$r['act']] ?? null) : null;
        foreach ($r['gigs'] as &$g) {
            $g['on'] = $g['venue'] !== '' && $g['city'] !== '' && $g['country'] !== null;
            if ($was) { $x = page_apply($g, $was); if (!$x) $g['on'] = false; else $g = $x; }
        }
        unset($g);
        foreach ($list['acts'] as $a) if ($r['act'] !== '' && tours_norm($a['name']) === tours_norm($r['act'])) { $listed = $a; $r['act'] = $a['name']; }
        $problem = null;
        if (!$r['gigs'] && !$r['past'] && !$r['abroad'] && !$r['cancelled']) $problem = $r['widget']
            ? "The dates on that page sit inside a {$r['widget']} box, which can't be read from here."
            : 'No gig dates could be read on that page.';
        out(['gigs' => $r['gigs'], 'url' => $r['url'], 'act' => $r['act'], 'style' => $listed['style'] ?? null, 'past' => $r['past'], 'abroad' => $r['abroad'],
            'cancelled' => $r['cancelled'], 'problem' => $problem, 'years' => (object)$memory]);
    }

    if ($do === 'save') {
        $style = (string)($b['style'] ?? '');
        if (mb_strlen($name) < 2) fail('Type the band\'s name.');
        if (!$listed && !isset($list['styles'][$style])) fail("$name isn't on the bands list yet, so pick a style for them.");
        $url = trim((string)($b['url'] ?? ''));
        if ($url !== '') {
            try { page_host($url); } catch (RuntimeException $e) { fail($e->getMessage()); }
            if (strlen($url) > 500) fail('That address is too long.');
        }
        $gigs = $skip = $fix = [];
        foreach (array_slice((array)($b['gigs'] ?? []), 0, 300) as $g) {
            if (!is_array($g) || !preg_match('/^pg-[0-9a-f]{16}$/', (string)($g['id'] ?? ''))) fail('Something went wrong reading those gigs. Find them again.');
            if (empty($g['on'])) { $skip[] = $g['id']; continue; }
            $date = (string)($g['date'] ?? '');
            if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) fail('One of the gigs has no date.');
            $when = date('j M', strtotime($date));
            $clean = fn($k) => mb_substr(trim(preg_replace('/\s+/', ' ', (string)($g[$k] ?? ''))), 0, 120);
            [$venue, $city] = [$clean('venue'), $clean('city')];
            if ($venue === '' || $city === '') fail("Fill in the venue and the town for $when, or untick it.");
            if (!in_array($g['country'] ?? null, TOURS_COUNTRIES, true)) fail("Pick UK or Ireland for $when, or untick it.");
            $link = (string)($g['url'] ?? '');
            $num = fn($k, $max) => is_numeric($g[$k] ?? null) && abs((float)$g[$k]) <= $max ? round((float)$g[$k], 5) : null;
            $one = ['id' => $g['id'], 'date' => $date, 'time' => preg_match('/^\d\d:\d\d$/', (string)($g['time'] ?? '')) ? $g['time'] : null, 'venue' => $venue, 'city' => $city, 'country' => $g['country'],
                'lat' => $num('lat', 90), 'lon' => $num('lon', 180), 'url' => preg_match('#^https://[^\s"<>]{4,600}$#', $link) ? $link : '',
                'status' => ($g['status'] ?? '') === 'postponed' ? 'postponed' : 'onsale'];
            if (!empty($g['edited'])) {
                $fix[$g['id']] = ['date' => $date, 'venue' => $venue, 'city' => $city, 'country' => $g['country']];
                $one['lat'] = $one['lon'] = null;
            }
            $gigs[] = $one;
        }
        if (!$gigs && $url === '') fail('Tick at least one gig.');
        $gigs = page_locate($gigs, 15);
        $years = array_filter(array_slice((array)($b['years'] ?? []), 0, 400), fn($v) => is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/', $v));
        if (!$listed) {
            $list['acts'][] = ['name' => $name, 'style' => $style];
            tours_save_acts($list['acts']);
            audit('gigs-act-added', $u, $name, ['style' => $style]);
            act_request_added($name);
            touch(tours_dir() . '/tours.refresh');
        }
        pages_change(function (array &$all) use ($name, $url, $gigs, $skip, $fix, $years) {
            $old = $all[$name] ?? null;
            if ($url === '' && $old) {
                // Pasted dates add to what's there, and leave a followed page alone.
                $ids = array_column($gigs, 'id');
                $gigs = array_map(fn($g) => $g + ['pasted' => true], $gigs);
                $gigs = [...array_filter($old['gigs'], fn($g) => !in_array($g['id'], $ids, true)), ...$gigs];
                unset($old['off']);
                $all[$name] = ['gigs' => array_values($gigs), 'at' => microtime(true)] + $old;
                return;
            }
            if ($url === '') $gigs = array_map(fn($g) => $g + ['pasted' => true], $gigs);
            // Ones ticked by hand stay up. A site we found ourselves goes on being read the careful way.
            $yes = array_values(array_unique([...($old['yes'] ?? []), ...array_column($gigs, 'id')]));
            $all[$name] = ['reader' => PAGE_READER, 'url' => $url, 'auto' => $url === '' || (!empty($old['auto']) && ($old['url'] ?? '') === $url), 'yes' => $yes, 'unsure' => 0, 'searched' => $old['searched'] ?? null, 'gigs' => $gigs, 'skip' => array_values(array_unique([...array_diff($old['skip'] ?? [], array_column($gigs, 'id')), ...$skip])),
                'fix' => $fix + ($old['fix'] ?? []), 'years' => $years, 'at' => microtime(true), 'checked' => time(), 'error' => null];
        });
        tours_publish();
        audit('gigs-page-saved', $u, $name, ['url' => $url, 'count' => count($gigs)]);
        out(['ok' => true, 'act' => $name, 'gigs' => count($gigs)]);
    }

    if ($do === 'remove') {
        if (!isset(pages_all()[$name])) fail('That page isn\'t saved.');
        // Remembered as off, so the nightly search doesn't put it straight back.
        pages_change(function (array &$all) use ($name) { $all[$name] = ['off' => true, 'gigs' => [], 'url' => $all[$name]['url'] ?? '', 'at' => microtime(true)]; });
        tours_publish();
        audit('gigs-page-removed', $u, $name);
        out(['ok' => true]);
    }
    fail('Not found.', 404);
}
