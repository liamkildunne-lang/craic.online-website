// The areas pubs are sorted into: Irish counties, the UK's main cities, the counties of England, Scotland and Wales
// (so a pub in Warrington is under Cheshire), then other countries, with states for the US and provinces for Canada. A pub's own `region` (Munster,
// North West England...) stays as it was for currencies and the passport; this works out the finer area from it.
// public/track/places.json says which Irish county or Canadian province each pub is in, worked out from its spot on the map.
// public/track/uk-counties.json has the county borders of England, Scotland and Wales, so a pub added later gets its county too.
import { loadCountries } from '/js/currency.js';
import { esc } from '/js/common.js';

// Same cities and distances as the gig search (GIG_CITIES in app/places.php): name => [lat, lon, km, a region that's all in it].
const CITIES = {
  Aberdeen: [57.1497, -2.0943, 15], Belfast: [54.5973, -5.9301, 14], Birmingham: [52.4862, -1.8904, 15], Brighton: [50.8225, -0.1372, 10],
  Bristol: [51.4545, -2.5879, 13], Cardiff: [51.4816, -3.1791, 12], Coventry: [52.4068, -1.5197, 10], Derry: [54.9966, -7.3086, 12],
  Edinburgh: [55.9533, -3.1883, 14], Glasgow: [55.8642, -4.2518, 16], Leeds: [53.8008, -1.5491, 11], Leicester: [52.6369, -1.1398, 12],
  Liverpool: [53.4084, -2.9916, 14], London: [51.5074, -0.1278, 26, 'london'], Manchester: [53.4808, -2.2426, 16, 'manchester'], Newcastle: [54.9783, -1.6178, 11],
  Nottingham: [52.9548, -1.1581, 12], Sheffield: [53.3811, -1.4701, 12], Southampton: [50.9097, -1.4044, 11], Swansea: [51.6214, -3.9436, 13],
};
const REPUBLIC = ['dublin', 'leinster', 'munster', 'connacht', 'ulster'];
const NORTH = ['antrim', 'ni'];
const ENGLAND = ['manchester', 'london', 'northwest', 'yorkshire', 'northeast', 'westmids', 'eastmids', 'east', 'southeast', 'southwest'];
const NATION = { ...Object.fromEntries(ENGLAND.map((r) => [r, 'England'])), scotland: 'Scotland', wales: 'Wales' };
const ONE_COUNTY = { dublin: 'Dublin', antrim: 'Antrim' };
// Counties that are the same place as one of the cities above, so the city stands in for them.
const CITY_COUNTY = { 'Greater London': 'London', 'Greater Manchester': 'Manchester', Bristol: 'Bristol', Edinburgh: 'Edinburgh', Glasgow: 'Glasgow', Cardiff: 'Cardiff', Swansea: 'Swansea' };
const CITY_IN = { London: 'England', Manchester: 'England', Bristol: 'England', Edinburgh: 'Scotland', Glasgow: 'Scotland', Cardiff: 'Wales', Swansea: 'Wales' };
const SPLIT = { 'w-ca': 'Canada' }; // countries on the list as one region, split up here
const SHORT = { 'United States': 'USA' };
// Other things people might type.
const ALSO = { 'n:United States': 'us america states', 'c:uk': 'united kingdom great britain', 'c:ireland': 'eire', 'city-derry': 'londonderry', 'co-derry': 'londonderry', 'city-brighton': 'hove',
  'city-newcastle': 'newcastle upon tyne tyneside gateshead', 'city-liverpool': 'merseyside wirral', 'city-manchester': 'greater manchester salford', 'city-birmingham': 'west midlands',
  'uk-merseyside': 'wirral', 'uk-aberdeenshire': 'aberdeen', 'uk-western-isles': 'outer hebrides', 'uk-perth-and-kinross': 'perthshire', 'uk-anglesey': 'ynys mon' };
// Areas that were in links before (the price league's ?area=).
const WAS = { manchester: 'city-manchester', london: 'city-london', dublin: 'co-dublin', antrim: 'co-antrim' };

const km = (a, b) => Math.hypot((a.lat - b.lat) * 111.32, (a.lon - b.lon) * 111.32 * Math.cos(a.lat * Math.PI / 180));
const plain = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
const slug = (s) => plain(s).replace(/ /g, '-');

/** County borders as [{ name, rings, box }]. In the file each ring is a list of steps, in thousandths of a degree. */
const borders = (by) => Object.entries(by || {}).map(([name, rings]) => {
  const box = [Infinity, Infinity, -Infinity, -Infinity];
  return { name, box, rings: rings.map((steps) => {
    const pts = []; let x = 0, y = 0;
    for (let i = 0; i < steps.length; i += 2) {
      x += steps[i]; y += steps[i + 1]; pts.push([x / 1000, y / 1000]);
      box[0] = Math.min(box[0], x / 1000); box[1] = Math.min(box[1], y / 1000); box[2] = Math.max(box[2], x / 1000); box[3] = Math.max(box[3], y / 1000);
    }
    return pts;
  }) };
});
/** The county a spot is in, or the nearest one for a pub on a pier or just past a smoothed-off border. */
function countyAt(list, { lat, lon }) {
  for (const { name, rings, box } of list) {
    if (lon < box[0] || lat < box[1] || lon > box[2] || lat > box[3]) continue;
    let inside = false;
    for (const r of rings) for (let i = 0, j = r.length - 1; i < r.length; j = i++) {
      const [ax, ay] = r[i], [bx, by] = r[j];
      if ((ay > lat) !== (by > lat) && lon < (bx - ax) * (lat - ay) / (by - ay) + ax) inside = !inside;
    }
    if (inside) return name;
  }
  const k = Math.cos(lat * Math.PI / 180);
  let best = null, d = Infinity;
  for (const { name, rings } of list) for (const r of rings) for (let i = 0, j = r.length - 1; i < r.length; j = i++) {
    const ax = (r[j][0] - lon) * k, ay = r[j][1] - lat, dx = (r[i][0] - r[j][0]) * k, dy = r[i][1] - r[j][1];
    const t = Math.max(0, Math.min(1, -(ax * dx + ay * dy) / (dx * dx + dy * dy || 1)));
    const x = Math.hypot(ax + t * dx, ay + t * dy);
    if (x < d) { d = x; best = name; }
  }
  return best;
}

/**
 * Sorts the pubs into areas. Gives { list, get(key), has(pub, key), of(pub), label(key) }:
 * list = every area with pubs in it, [{ key, label, group, n, lat, lon, find, parent }]; of(pub) = the one area it's best known by.
 */
export async function loadAreas(pubs) {
  const get = (u) => fetch(u).then((r) => r.json()).catch(() => ({}));
  const [places, uk, countries] = await Promise.all([get('/track/places.json'), get('/track/uk-counties.json'), loadCountries()]);
  const counties = { England: borders(uk.england), Scotland: borders(uk.scotland), Wales: borders(uk.wales) };
  const abroad = new Map(countries.map((c) => [c.key, c]));
  const known = {}; // region => pub id => county or province
  for (const [r, by] of Object.entries(places)) { known[r] = new Map(); for (const [name, ids] of Object.entries(by)) for (const id of ids) known[r].set(id, name); }
  const spots = {};
  for (const p of pubs) { const c = known[p.region]?.get(p.id); if (c) (spots[p.region] ||= []).push([p, c]); }
  /** The county or province. Pubs added since the list was made go with the nearest pub we know. */
  const within = (p) => {
    if (ONE_COUNTY[p.region]) return ONE_COUNTY[p.region];
    const c = known[p.region]?.get(p.id);
    if (c || !spots[p.region]) return c || null;
    let best = null, d = Infinity;
    for (const [q, name] of spots[p.region]) { const x = km(p, q); if (x < d) { d = x; best = name; } }
    return best;
  };

  const all = new Map();
  const add = (key, label, group, p, parent = null) => {
    const a = all.get(key) || all.set(key, { key, label, group, parent, n: 0, lat: 0, lon: 0 }).get(key);
    a.n++; a.lat += p.lat; a.lon += p.lon;
    return key;
  };
  const inside = new Map(); // pub id => area keys, the one it's best known by first
  const sort = (p) => {
    const irish = REPUBLIC.includes(p.region), north = NORTH.includes(p.region), nation = NATION[p.region];
    const out = [];
    if (irish || north) { const c = within(p); if (c) out.push([`co-${slug(c)}`, `Co. ${c}`, 'county']); }
    if (north || nation) for (const [c, [lat, lon, r, reg]] of Object.entries(CITIES)) if (p.region === reg || km({ lat, lon }, p) <= r) out.push([`city-${slug(c)}`, c, 'city']);
    if (nation) {
      const c = countyAt(counties[nation], p), city = CITY_COUNTY[c];
      if (!city && c) out.push([`uk-${slug(c)}`, c, 'ukcounty', `c:${slug(nation)}`]);
      else if (city && !out.some(([k]) => k === `city-${slug(city)}`)) out.push([`city-${slug(city)}`, city, 'city']);
    }
    if (irish || north) out.push(['c:ireland', 'All of Ireland', 'whole']);
    if (north) out.push(['c:ni', 'Northern Ireland', 'whole']);
    if (nation) out.push([`c:${slug(nation)}`, `All of ${nation}`, 'whole']);
    if (north || nation) out.push(['c:uk', 'All of the UK', 'whole']);
    const a = abroad.get(p.region);
    if (a) {
      const country = a.country || SPLIT[p.region];
      const part = a.country ? a.label : country && within(p);
      if (country) {
        if (part) out.push([a.country ? a.key : `${a.key}-${slug(part)}`, part, 'part', `n:${country}`]);
        out.push([`n:${country}`, SHORT[country] || country, 'country']);
      } else out.push([a.key, a.label, 'country']);
    }
    return out;
  };
  const keysOf = (p) => { if (!inside.has(p.id)) inside.set(p.id, sort(p).map((x) => x[0])); return inside.get(p.id); };
  for (const p of pubs) inside.set(p.id, sort(p).map(([key, label, group, parent]) => add(key, label, group, p, parent)));
  for (const a of all.values()) {
    a.lat /= a.n; a.lon /= a.n;
    a.full = a.parent && a.group !== 'ukcounty' ? `${a.label}, ${all.get(a.parent)?.label || ''}` : a.label;
    a.find = plain(`${a.full} ${ALSO[a.key] || ''}${/county$/.test(a.group) ? ' county' : ''}`);
  }
  const order = ['whole', 'county', 'city', 'ukcounty', 'country', 'part'];
  const wholes = ['c:ireland', 'c:ni', 'c:uk', 'c:england', 'c:scotland', 'c:wales'];
  const list = [...all.values()].sort((a, b) => order.indexOf(a.group) - order.indexOf(b.group)
    || (a.group === 'whole' ? wholes.indexOf(a.key) - wholes.indexOf(b.key) : a.group === 'country' ? b.n - a.n : 0) || a.label.localeCompare(b.label));
  return {
    list, total: pubs.length,
    get: (key) => all.get(WAS[key] || key),
    has: (p, key) => key === 'all' || keysOf(p).includes(key),
    of: (p) => keysOf(p)[0] || '',
    label: (key) => (key === 'all' ? 'Everywhere' : all.get(key)?.full || key),
  };
}

/* ---------- the picker ---------- */
/** The button that shows which area is picked. */
export const areaButton = (areas, key, attrs = '') =>
  `<button type="button" class="area-btn${key === 'all' ? '' : ' on'}" ${attrs} aria-haspopup="dialog" aria-label="Area: ${esc(areas.label(key))}"><span>${esc(key === 'all' ? 'Everywhere' : areas.get(key)?.label || key)}</span></button>`;

let townList = null;
/** Every town, village and suburb in Ireland and the UK, with its county's key: public/track/towns.json has [towns, villages and suburbs] for each. */
const loadTowns = () => townList ||= fetch('/track/towns.json').then((r) => r.json())
  .then((by) => Object.entries(by).flatMap(([key, lists]) => lists.flatMap((l, village) => (l ? l.split('|').map((t) => [plain(t), t, key, village]) : []))))
  .catch(() => { townList = null; return []; });

const NEAR_KM = 120;
/** Opens the list of areas. here = { lat, lon } or null; locate() asks the phone where it is and resolves to the same. Resolves to a key, or null. */
export function pickArea(areas, { current = 'all', here = null, locate = null } = {}) {
  return new Promise((done) => {
    const d = document.createElement('dialog');
    d.className = 'dlg area-dlg';
    d.setAttribute('aria-label', 'Pick an area');
    d.innerHTML = `<div class="area-top"><div class="area-head"><h3>Pick an area</h3><button type="button" class="linkish" data-close>Close</button></div>
      <input type="search" placeholder="Type a town, county or country" aria-label="Search areas" autocomplete="off"></div><div class="area-list"></div>`;
    document.body.append(d);
    const box = d.querySelector('.area-list'), q = d.querySelector('input');
    let open = null; // the country whose states are showing
    let picked = null;
    let towns = null; // [name as typed, name, area key, is a village], fetched when the list opens
    loadTowns().then((t) => { towns = t; if (q.value.trim()) draw(); });
    const row = (a, label = a.label) => `<button type="button" class="area-row${a.key === current ? ' on' : ''}" data-area="${esc(a.key)}"${a.key === current ? ' aria-current="true"' : ''}><span>${esc(label)}</span><i>${a.n.toLocaleString('en-GB')}</i></button>`;
    const group = (title, rows) => (rows.length ? `<h4>${title}</h4><div class="area-rows">${rows.join('')}</div>` : '');
    const g = (...names) => areas.list.filter((a) => names.includes(a.group));
    const total = { key: 'all', label: 'Everywhere', n: areas.total };
    const draw = () => {
      const words = plain(q.value).split(' ').filter((w) => w && w !== 'co');
      if (words.length) {
        // Every word has to start a word of the area's name. Names that start with what you typed come first.
        const hits = areas.list.filter((a) => words.every((w) => ` ${a.find}`.includes(` ${w}`)));
        const starts = (a) => (plain(a.label).replace(/^(co|all of) /, '').startsWith(words.join(' ')) ? 0 : 1);
        hits.sort((a, b) => starts(a) - starts(b));
        // Then the county of a town or village of that name, so "Guildford" finds Surrey. Whole names first, and towns before villages.
        const typed = words.join(' ');
        const found = typed.length < 3 ? [] : (towns || []).filter(([t, , key]) => t.startsWith(typed) && !hits.some((a) => a.key === key));
        found.sort((a, b) => (a[0] !== typed) - (b[0] !== typed) || a[3] - b[3]);
        const seen = new Set();
        const inTown = found.filter(([, , key]) => areas.get(key) && !seen.has(key) && seen.add(key)).map(([, t, key]) => [areas.get(key), t]);
        // A place in a county with no pubs yet.
        const empty = found.find(([t, , key, village]) => !areas.get(key) && (t === typed && !village || !hits.length && !inTown.length));
        const note = empty ? `<p class="muted area-none">There are no pubs on the map yet in the county ${esc(empty[1])} is in.</p>` : '';
        box.innerHTML = hits.length || inTown.length ? `<div class="area-rows">${hits.slice(0, 40).map((a) => row(a, a.full)).join('')}${inTown.slice(0, 10).map(([a, t]) => row(a, `${a.full} (has ${t})`)).join('')}</div>${note}`
          : note || '<p class="muted area-none">No area with pubs matches that. To find a street or a pub, use the pub search.</p>';
        return;
      }
      if (open) {
        const c = areas.get(open);
        box.innerHTML = `<button type="button" class="linkish area-back" data-back>← All areas</button><div class="area-rows">${row(c, `All of ${c.key === 'n:United States' ? 'the USA' : c.label}`)}${g('part').filter((a) => a.parent === open).map((a) => row(a)).join('')}</div>`;
        return;
      }
      const near = here ? g('county', 'city', 'ukcounty', 'part').map((a) => [a, Math.hypot((a.lat - here.lat) * 111.32, (a.lon - here.lon) * 111.32 * Math.cos(here.lat * Math.PI / 180))])
        .filter(([, x]) => x < NEAR_KM).sort((a, b) => a[1] - b[1]).slice(0, 4).map(([a]) => row(a)) : [];
      const kids = new Set(g('part').map((a) => a.parent));
      box.innerHTML = `<div class="area-rows">${row(total)}</div>
        ${near.length ? group('Nearest you', near) : !here && locate ? '<button type="button" class="btn small area-near" data-near>Show my nearest areas</button>' : ''}
        ${group('Ireland', [...areas.list.filter((a) => ['c:ireland', 'c:ni'].includes(a.key)), ...g('county')].map((a) => row(a)))}
        ${group('UK cities', [...areas.list.filter((a) => a.key === 'c:uk'), ...g('city')].map((a) => row(a)))}
        ${['England', 'Scotland', 'Wales'].map((n) => group(n, [...areas.list.filter((a) => a.key === `c:${slug(n)}`), ...g('ukcounty', 'city').filter((a) => a.parent === `c:${slug(n)}` || CITY_IN[a.label] === n).sort((a, b) => a.label.localeCompare(b.label))].map((a) => row(a)))).join('')}
        ${group('Rest of the world', g('country').map((a) => (kids.has(a.key) ? `<button type="button" class="area-row more" data-open="${esc(a.key)}"><span>${esc(a.label)} <small>pick a ${a.label === 'Canada' ? 'province' : 'state'}</small></span><i>${a.n.toLocaleString('en-GB')}</i></button>` : row(a))))}`;
    };
    d.addEventListener('click', async (e) => {
      if (e.target === d || e.target.closest('[data-close]')) return d.close();
      const b = e.target.closest('button');
      if (!b) return;
      if (b.dataset.area) { picked = b.dataset.area; return d.close(); }
      if (b.dataset.open) { open = b.dataset.open; draw(); box.scrollTop = 0; }
      if (b.hasAttribute('data-back')) { open = null; draw(); }
      if (b.hasAttribute('data-near')) { b.disabled = true; b.textContent = 'Finding you…'; here = await locate().catch(() => null); if (!here) locate = null; draw(); }
    });
    q.addEventListener('input', draw);
    q.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); const first = q.value.trim() && box.querySelector('[data-area]'); if (first) { picked = first.dataset.area; d.close(); } } });
    d.addEventListener('close', () => { d.remove(); done(picked); });
    draw();
    d.showModal();
    // On a phone the keyboard would hide the list, so only computers start in the box.
    if (matchMedia('(pointer: coarse)').matches) d.querySelector('[data-close]').focus(); else q.focus();
  });
}
