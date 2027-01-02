<?php
declare(strict_types=1);

// Places to search the gig list by: the UK's major cities, and all 32 Irish counties. Each gig gets the keys of
// the places it's in ("city-leeds", "co-kerry"), worked out from its town's name or its spot on the map.

// Name => [lat, lon, how many km around the middle still counts]
const GIG_CITIES = [
    'Aberdeen' => [57.1497, -2.0943, 15], 'Bath' => [51.3811, -2.3590, 8], 'Belfast' => [54.5973, -5.9301, 14], 'Birmingham' => [52.4862, -1.8904, 15],
    'Blackpool' => [53.8175, -3.0357, 9], 'Bournemouth' => [50.7192, -1.8808, 12], 'Bradford' => [53.7960, -1.7594, 8], 'Brighton' => [50.8225, -0.1372, 10],
    'Bristol' => [51.4545, -2.5879, 13], 'Cambridge' => [52.2053, 0.1218, 12], 'Canterbury' => [51.2802, 1.0789, 10], 'Cardiff' => [51.4816, -3.1791, 12],
    'Carlisle' => [54.8925, -2.9329, 12], 'Chester' => [53.1934, -2.8931, 9], 'Coventry' => [52.4068, -1.5197, 10], 'Derby' => [52.9225, -1.4746, 10],
    'Derry' => [54.9966, -7.3086, 12], 'Dundee' => [56.4620, -2.9707, 12], 'Edinburgh' => [55.9533, -3.1883, 14], 'Exeter' => [50.7184, -3.5339, 12],
    'Glasgow' => [55.8642, -4.2518, 16], 'Gloucester' => [51.8642, -2.2382, 8], 'Hull' => [53.7676, -0.3274, 12], 'Inverness' => [57.4778, -4.2247, 15],
    'Lancaster' => [54.0466, -2.8007, 9], 'Leeds' => [53.8008, -1.5491, 11], 'Leicester' => [52.6369, -1.1398, 12], 'Lincoln' => [53.2307, -0.5406, 12],
    'Liverpool' => [53.4084, -2.9916, 14], 'London' => [51.5074, -0.1278, 26], 'Manchester' => [53.4808, -2.2426, 16], 'Middlesbrough' => [54.5742, -1.2350, 12],
    'Milton Keynes' => [52.0406, -0.7594, 11], 'Newcastle' => [54.9783, -1.6178, 11], 'Newport' => [51.5842, -2.9977, 8], 'Northampton' => [52.2405, -0.9027, 12],
    'Norwich' => [52.6309, 1.2974, 14], 'Nottingham' => [52.9548, -1.1581, 12], 'Oxford' => [51.7520, -1.2577, 12], 'Perth' => [56.3950, -3.4308, 12],
    'Peterborough' => [52.5695, -0.2405, 12], 'Plymouth' => [50.3755, -4.1427, 12], 'Portsmouth' => [50.8198, -1.0880, 11], 'Preston' => [53.7632, -2.7031, 11],
    'Reading' => [51.4543, -0.9781, 11], 'Sheffield' => [53.3811, -1.4701, 12], 'Southampton' => [50.9097, -1.4044, 11], 'Stirling' => [56.1165, -3.9369, 11],
    'Stoke-on-Trent' => [53.0027, -2.1794, 11], 'Sunderland' => [54.9069, -1.3838, 8], 'Swansea' => [51.6214, -3.9436, 13], 'Wolverhampton' => [52.5870, -2.1288, 8],
    'York' => [53.9600, -1.0873, 12],
];
const GIG_CITY_NAMES = ['newcastle upon tyne' => 'Newcastle', 'kingston upon hull' => 'Hull', 'stoke' => 'Stoke-on-Trent', 'stoke on trent' => 'Stoke-on-Trent', 'londonderry' => 'Derry', 'hove' => 'Brighton',
    'salford' => 'Manchester', 'croydon' => 'London', 'gateshead' => 'Newcastle', 'paisley' => 'Glasgow', 'poole' => 'Bournemouth'];

// The six in Northern Ireland come under both the UK and the counties.
const GIG_COUNTIES = [
    'Antrim' => 'Antrim,Belfast,Ballymena,Ballycastle,Bushmills,Carrickfergus,Cushendall,Glenavy,Larne,Lisburn,Newtownabbey,Portrush,Ballymoney,Ballyclare,Crumlin,Randalstown',
    'Armagh' => 'Armagh,Craigavon,Lurgan,Portadown,Crossmaglen,Camlough,Newtownhamilton,Meigh,Keady,Culloville',
    'Carlow' => 'Carlow,Borris,Tullow,Bagenalstown,Muine Bheag,Hacketstown',
    'Cavan' => 'Cavan,Arvagh,Bailieborough,Ballyconnell,Ballyjamesduff,Blacklion,Cootehill,Killashandra,Kingscourt,Virginia,Belturbet,Killygarry,Bellananagh,Redhills',
    'Clare' => 'Ennis,Bunratty,Ballyvaughan,Corofin,Doolin,Kilfenora,Kilkee,Killaloe,Kilrush,Lahinch,Liscannor,Lisdoonvarna,Milltown Malbay,Miltown Malbay,Mountshannon,Newmarket-on-Fergus,Shannon,Feakle,Ennistymon,Spanish Point,Quin',
    'Cork' => 'Cork,Ballincollig,Ballycotton,Ballydehob,Baltimore,Bandon,Bantry,Buttevant,Carrigaline,Carrigtwohill,Castletownbere,Clonakilty,Cobh,Crosshaven,Douglas,Dunmanway,Fermoy,Glengarriff,Kinsale,Macroom,Mallow,Midleton,Millstreet,Mitchelstown,Rosscarbery,Schull,Skibbereen,Youghal,Kanturk,Newmarket,Charleville,Shanagarry,Blarney,Union Hall,Coachford,Glanmire',
    'Derry' => 'Derry,Londonderry,Claudy,Coleraine,Limavady,Maghera,Magherafelt,Portstewart,Dungiven,Castlerock,Bellaghy',
    'Donegal' => 'Donegal,Annagary,Ardara,Ballybofey,Ballyshannon,Bundoran,Buncrana,Burtonport,Carndonagh,Crolly,Culdaff,Dungloe,Dunfanaghy,Glenties,Gweedore,Gaoth Dobhair,Kilcar,Killybegs,Letterkenny,Moville,Ramelton,Rathmullan,Stranorlar,Falcarragh,Glencolmcille,Milford',
    'Down' => 'Banbridge,Bangor,Castlewellan,Donaghadee,Downpatrick,Dromore,Hilltown,Holywood,Newcastle,Newry,Newtownards,Rostrevor,Warrenpoint,Ballynahinch,Comber,Hillsborough,Kilkeel',
    'Dublin' => 'Dublin,Balbriggan,Ballyboughal,Blackrock,Blanchardstown,Clondalkin,Clontarf,Dalkey,Donabate,Dun Laoghaire,Dún Laoghaire,Dundrum,Howth,Lucan,Lusk,Malahide,Monkstown,Portmarnock,Rathcoole,Rathfarnham,Rathmines,Rush,Skerries,Swords,Tallaght,Saggart,Citywest',
    'Fermanagh' => 'Enniskillen,Derrygonnelly,Lisnaskea,Irvinestown,Belleek,Kesh',
    'Galway' => 'Galway,Athenry,Ballinasloe,Clifden,Gort,Headford,Inishbofin,Kinvara,Kinvarra,Letterfrack,Loughrea,Moycullen,Oranmore,Oughterard,Portumna,Roundstone,Salthill,Spiddal,Tuam,Bearna,Barna,Furbo,Mountbellew,Carraroe',
    'Kerry' => 'Tralee,Annascaul,Ballybunion,Ballyheigue,Cahersiveen,Castlegregory,Castleisland,Castlemaine,Dingle,Kenmare,Killarney,Killorglin,Listowel,Rathmore,Sneem,Waterville,Valentia Island,Ballyvourney',
    'Kildare' => 'Kildare,Athy,Ballymore Eustace,Celbridge,Clane,Kilcock,Kilcullen,Leixlip,Maynooth,Monasterevin,Naas,Newbridge,Sallins,Straffan,The Curragh',
    'Kilkenny' => 'Kilkenny,Ballyhale,Ballyragget,Bennettsbridge,Callan,Castlecomer,Gowran,Graiguenamanagh,Thomastown,Urlingford,Mullinavat,Inistioge',
    'Laois' => 'Portlaoise,Abbeyleix,Borris-in-Ossory,Durrow,Mountmellick,Mountrath,Rathdowney,Stradbally',
    'Leitrim' => 'Carrick-on-Shannon,Ballinamore,Drumkeeran,Drumshanbo,Drumsna,Manorhamilton,Mohill,Dromahair,Kinlough,Tullaghan',
    'Limerick' => 'Limerick,Abbeyfeale,Adare,Caherconlish,Castletroy,Croom,Kilmallock,Newcastle West,Rathkeale,Pallaskenry,Annacotty,Dromcollogher,Glin',
    'Longford' => 'Longford,Ballymahon,Granard,Ballinamuck,Edgeworthstown,Lanesborough',
    'Louth' => 'Dundalk,Ardee,Carlingford,Castlebellingham,Collon,Drogheda,Dunleer,Termonfeckin,Omeath,Ravensdale',
    'Mayo' => 'Castlebar,Achill,Ballina,Ballinrobe,Ballyhaunis,Belmullet,Charlestown,Claremorris,Cong,Crossmolina,Foxford,Kiltimagh,Knock,Louisburgh,Mulranny,Newport,Swinford,Westport',
    'Meath' => 'Navan,Ashbourne,Dunboyne,Dunshaughlin,Kells,Laytown,Oldcastle,Ratoath,Slane,Trim,Bettystown,Duleek,Enfield,Athboy',
    'Monaghan' => 'Monaghan,Ballybay,Carrickmacross,Castleblayney,Clones,Emyvale,Inniskeen,Scotstown',
    'Offaly' => 'Tullamore,Banagher,Birr,Clara,Daingean,Edenderry,Ferbane,Geashill,Kilcormac,Shannonbridge',
    'Roscommon' => 'Roscommon,Ballaghaderreen,Boyle,Castlerea,Elphin,Strokestown,Frenchpark,Monksland',
    'Sligo' => 'Sligo,Ballymote,Enniscrone,Gorteen,Gurteen,Rosses Point,Strandhill,Tobercurry,Tubbercurry,Cliffoney,Grange,Collooney',
    'Tipperary' => 'Tipperary,Borrisoleigh,Cahir,Carrick-on-Suir,Cashel,Clonmel,Cloughjordan,Fethard,Nenagh,Roscrea,Templemore,Thurles,Ballina-Killaloe',
    'Tyrone' => 'Omagh,Castlederg,Cookstown,Dungannon,Gortin,Strabane,Fintona,Coalisland,Carrickmore,Pomeroy',
    'Waterford' => 'Waterford,Ardmore,Dungarvan,Dunmore East,Kilmeadan,Lismore,Ring,Tramore,Cappoquin,Portlaw',
    'Westmeath' => 'Mullingar,Athlone,Kilbeggan,Kinnegad,Moate,Rochfortbridge,Tyrrellspass,Castlepollard',
    'Wexford' => 'Wexford,Bunclody,Courtown,Duncannon,Enniscorthy,Ferns,Gorey,Kilmore Quay,New Ross,Rosslare,Camolin,Taghmon',
    'Wicklow' => 'Wicklow,Arklow,Aughrim,Blessington,Bray,Baltinglass,Greystones,Newtownmountkennedy,Redcross,Roundwood,Rathdrum,Enniskerry,Glendalough',
];
const GIG_NI_COUNTIES = ['Antrim', 'Armagh', 'Derry', 'Down', 'Fermanagh', 'Tyrone'];

function gig_place_key(string $kind, string $name): string
{
    return $kind . '-' . str_replace(' ', '-', tours_norm($name));
}

/** Everything there is to pick from: [{key, name, kind: 'city'|'county'}]. */
function gig_places(): array
{
    $out = [];
    foreach (array_keys(GIG_CITIES) as $c) $out[] = ['key' => gig_place_key('city', $c), 'name' => $c, 'kind' => 'city'];
    foreach (array_keys(GIG_COUNTIES) as $c) $out[] = ['key' => gig_place_key('co', $c), 'name' => $c, 'kind' => 'county'];
    return $out;
}

/** County by town name, and towns we have a spot on the map for: [[county, lat, lon], ...]. */
function gig_county_towns(): array
{
    static $both = null;
    if ($both !== null) return $both;
    $names = $spots = [];
    $known = page_towns();
    foreach (GIG_COUNTIES as $county => $towns) foreach (explode(',', $towns) as $t) {
        $n = tours_norm($t);
        $names[$n] ??= $county;
        $k = $n === 'newcastle' ? null : ($known[$n] ?? null);
        if ($k && $k[1] !== null && $k[0] === (in_array($county, GIG_NI_COUNTIES, true) ? 'GB' : 'IE')) $spots[] = [$county, $k[1], $k[2]];
    }
    return $both = [$names, $spots];
}

/** The keys of the places a gig is in. */
function gig_in(array $e): array
{
    $out = [];
    $km = fn($lat, $lon) => hypot(($e['lat'] - $lat) * 111.32, ($e['lon'] - $lon) * 111.32 * cos(deg2rad((float)$e['lat'])));
    $town = tours_norm(preg_replace('/\s+\d{1,2}$/', '', (string)$e['city']));
    $there = isset($e['lat'], $e['lon']);
    $ni = $there && $e['country'] === 'GB' && $e['lat'] > 54.0 && $e['lat'] < 55.35 && $e['lon'] < -5.4 && $e['lon'] > -8.2;
    if ($e['country'] === 'GB') {
        $named = GIG_CITY_NAMES[$town] ?? null;
        foreach (GIG_CITIES as $city => [$lat, $lon, $r]) {
            if (($named ?? '') === $city || tours_norm($city) === $town || ($there && $km($lat, $lon) <= $r)) $out[] = gig_place_key('city', $city);
        }
    }
    [$names, $spots] = gig_county_towns();
    // By name first. In the UK, only for towns that can't be in Britain ("Bangor" and "Newport" could be).
    if ($e['country'] === 'IE' || $ni || (!$there && in_array($town, ['belfast', 'derry', 'londonderry', 'omagh', 'newry', 'armagh', 'enniskillen', 'lisburn', 'strabane', 'coleraine'], true))) {
        $county = $names[$town] ?? null;
        if ($county && $e['country'] === 'IE' && in_array($county, GIG_NI_COUNTIES, true)) $county = null;
        if (!$county && preg_match('/\b(?:co|county)\.?\s+(\pL+)/iu', $e['city'] . ', ' . $e['venue'], $m) && isset(GIG_COUNTIES[ucfirst(strtolower($m[1]))])) $county = ucfirst(strtolower($m[1]));
        if (!$county && $there) {
            $best = 25.0;
            foreach ($spots as [$c, $lat, $lon]) {
                if (in_array($c, GIG_NI_COUNTIES, true) !== ($e['country'] === 'GB')) continue;
                if (($d = $km($lat, $lon)) < $best) { $best = $d; $county = $c; }
            }
        }
        if ($county) $out[] = gig_place_key('co', $county);
    }
    return array_values(array_unique($out));
}
