<?php
declare(strict_types=1);

// ONE-OFF: downloads Irish-named pubs and bars across Europe from OpenStreetMap (Overpass), for the Craic Track
// pub list. Run from cron every 15 minutes until it has every box, then it stops for good. The server does this
// because the public Overpass servers turn away the build machine. The result is public OpenStreetMap data
// (ODbL), written to public/osm-export/europe-irish.json for the app build to collect; delete it afterwards.
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../app/bootstrap.php';

$dir = dirname(cfg('db_path')) . '/europe-osm';
$tiles = "$dir/tiles";
$export = __DIR__ . '/../public/osm-export/europe-irish.json';
@mkdir($tiles, 0775, true);
if (is_file("$dir/done")) exit(0);
$lock = fopen("$dir/lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

const NAME = <<<'RE'
irish|ireland|dublin|galway|kilkenny|killarney|connemara|tipperary|donegal|limerick|wexford|kerry|sligo|shamrock|clover|leprechaun|craic|ceol|ceili|céilí|sl[aá]inte|f[aá]ilte|t[ií]r na|blarney|liffey|shannon|temple bar|molly mal|finnegan|fiddler|mulligan|paddy|patrick|hibernian|emerald|celtic|guinness|harp|joyce|oscar wilde|danny boy|wild rover|gaelic|o['’ ][a-z]{3,}|mc[a-z]{2,}|murphy|kelly|doyle|walsh|quinn|ryan|byrne|flanagan|flannery|brennan|gallagher|duffy|hogan|kennedy|clancy|delaney|keane|kavanagh|hennessy|maguire|fitzgerald|fitzpatrick|molloy|nolan|costello|devlin|rafferty|hegarty|brady|kearney|lynch|sweeney|mooney|dempsey|moloney|tobin|feeney|keogh|reilly|doherty|whelan|foley|casey|kitty|grady|dubliner|scruffy|molly|biddy|nelly|nellie|sheridan
RE;
$hosts = getenv('OVERPASS_HOSTS') ? explode(',', getenv('OVERPASS_HOSTS')) : ['https://overpass-api.de/api/interpreter', 'https://maps.mail.ru/osm/tools/overpass/api/interpreter'];
$log = fn(string $s) => file_put_contents("$dir/log.txt", date('c') . " $s\n", FILE_APPEND);

function eu_query(array $b): string
{
    $bb = implode(',', $b);
    $n = str_replace('"', '\\"', NAME);
    return "[out:json][timeout:170];(nwr[\"amenity\"~\"^(pub|bar|biergarten|restaurant|nightclub)$\"][\"name\"~\"$n\",i]($bb);"
        . "nwr[\"amenity\"~\"^(pub|bar|restaurant)$\"][\"cuisine\"~\"irish\",i]($bb);nwr[\"amenity\"~\"^(pub|bar)$\"][\"theme\"~\"irish\",i]($bb);"
        . "nwr[\"amenity\"~\"^(pub|bar)$\"][\"description\"~\"irish\",i]($bb););out center tags;";
}
function eu_get(array $b, array $hosts): ?array
{
    foreach ([0, 1, 0, 1] as $i => $h) {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 200, 'ignore_errors' => true,
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nUser-Agent: craic.online pub list (one-off)\r\n",
            'content' => http_build_query(["data" => eu_query($b)])]]);
        $r = @file_get_contents($hosts[$h % count($hosts)], false, $ctx);
        $code = isset($http_response_header[0]) && preg_match('/ (\d{3})/', $http_response_header[0], $m) ? (int)$m[1] : 0;
        $j = $r !== false && $code === 200 ? json_decode($r, true) : null;
        if (is_array($j) && isset($j['elements']) && !preg_match('/error|timed out|out of memory/i', (string)($j['remark'] ?? ''))) return $j;
        sleep(getenv("OVERPASS_HOSTS") ? 0 : 15 + $i * 20);
    }
    return null;
}
function eu_box(array $b, array $hosts, string $tiles, callable $log, int $depth = 0): bool
{
    $f = $tiles . '/' . implode('_', array_map(fn($v) => number_format($v, 2, '.', ''), $b)) . '.json';
    if (is_file($f)) return true;
    $j = eu_get($b, $hosts);
    if ($j) { file_put_contents($f, json_encode(['elements' => $j['elements']])); $log(basename($f) . ': ' . count($j['elements'])); return true; }
    if ($depth >= 2) { $log(basename($f) . ': FAILED'); return false; }
    [$s, $w, $n, $e] = $b;
    $ms = ($s + $n) / 2; $mw = ($w + $e) / 2;
    $ok = true;
    foreach ([[$s, $w, $ms, $mw], [$s, $mw, $ms, $e], [$ms, $w, $n, $mw], [$ms, $mw, $n, $e]] as $q) $ok = eu_box($q, $hosts, $tiles, $log, $depth + 1) && $ok;
    return $ok;
}

$all = true;
$started = time();
for ($s = 34; $s < 72; $s += 4) {
    for ($w = -25; $w < 41; $w += 4) {
        if (time() - $started > 50 * 60) exit(0); // carry on at the next run
        $all = eu_box([$s, $w, $s + 4, $w + 4], $hosts, $tiles, $log) && $all;
    }
}
if (!$all) exit(0); // some boxes failed: the next run tries those again
$els = [];
foreach (glob("$tiles/*.json") as $f) foreach (json_decode((string)file_get_contents($f), true)['elements'] as $e) $els[$e['type'] . $e['id']] = $e;
@mkdir(dirname($export), 0775, true);
file_put_contents($export, json_encode(['elements' => array_values($els), 'at' => time()]));
touch("$dir/done");
$log('DONE: ' . count($els));
