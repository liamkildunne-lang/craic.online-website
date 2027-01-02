// Craic Track on the web: the map, the pub list, pub pages with ratings / Craic Bar / visits, and "My pubs".
import { api, me, esc, avatarHtml } from '/js/common.js';
import { loadCountries, currency, currencyCode, symbolFor, money } from '/js/currency.js';
import { shareHtml, wireShare } from '/js/share.js';
import { loadPubList, HONORARY } from '/js/pubs.js';
import { paintedMap, OSM } from '/js/paint-map.js';
import { musicPage } from '/track/music.js?v=28';
const icon = (n) => `<svg class="i" aria-hidden="true"><use href="/img/icons.svg?v=3#${n}"/></svg>`;

const MAX_CRAIC = 90;
const CRAIC_LEVELS = [
  { level: 10, label: 'Dead' },
  { level: 30, label: 'Grand' },
  { level: 55, label: 'Good' },
  { level: 75, label: 'Mighty' },
  { level: 90, label: 'Ninety' },
];
const REGIONS = [
  { key: 'all', label: 'Everywhere', center: [54.1, -4.2], zoom: 7 },
  { key: 'manchester', label: 'Greater Manchester', center: [53.48, -2.24], zoom: 11 },
  { key: 'antrim', label: 'Co. Antrim', center: [54.72, -6.15], zoom: 9 },
  { key: 'ni', label: 'Rest of Northern Ireland', center: [54.6, -6.9], zoom: 8 },
  { key: 'dublin', label: 'Dublin', center: [53.35, -6.26], zoom: 11 },
  { key: 'leinster', label: 'Leinster (outside Dublin)', center: [53.0, -7.2], zoom: 8 },
  { key: 'munster', label: 'Munster', center: [52.3, -8.9], zoom: 8 },
  { key: 'connacht', label: 'Connacht', center: [53.75, -9.0], zoom: 8 },
  { key: 'ulster', label: 'Donegal, Cavan & Monaghan', center: [54.6, -7.7], zoom: 8 },
  { key: 'london', label: 'London', center: [51.51, -0.12], zoom: 10 },
  { key: 'northwest', label: 'North West England', center: [53.75, -2.75], zoom: 8 },
  { key: 'yorkshire', label: 'Yorkshire', center: [53.7, -1.35], zoom: 8 },
  { key: 'northeast', label: 'North East England', center: [54.85, -1.6], zoom: 9 },
  { key: 'westmids', label: 'West Midlands', center: [52.48, -2.0], zoom: 9 },
  { key: 'eastmids', label: 'East Midlands', center: [52.85, -1.0], zoom: 8 },
  { key: 'east', label: 'East of England', center: [52.1, 0.4], zoom: 8 },
  { key: 'southeast', label: 'South East England', center: [51.2, -0.8], zoom: 8 },
  { key: 'southwest', label: 'South West England', center: [50.95, -3.2], zoom: 8 },
  { key: 'wales', label: 'Wales', center: [52.2, -3.6], zoom: 8 },
  { key: 'scotland', label: 'Scotland', center: [56.2, -3.8], zoom: 7 },
];
const KINDS = { music: 'Live music', trad: 'Trad session', dj: 'DJ', quiz: 'Quiz', sport: 'Sport on TV', comedy: 'Comedy', other: 'Other' };
const MUSIC = ['music', 'trad', 'dj'];
const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const SPORTS = { gaa: 'GAA', rugby: 'Rugby', football: 'Football', racing: 'Horse racing', golf: 'Golf', boxing: 'Boxing and UFC', darts: 'Darts', snooker: 'Snooker', cricket: 'Cricket', f1: 'Formula 1', nfl: 'American football' };
const FLAGS = [['closed', 'Closed down'], ['not-irish', 'Not an Irish pub'], ['wrong', 'Something else is wrong']];
const SHOW = [
  ['all', 'All pubs'],
  ['music-tonight', 'Live music tonight'],
  ['music-week', 'Live music this week'],
  ['music-any', 'Any live music coming up'],
  ['session', 'Weekly trad session'],
  ['sport', 'Shows the sport'],
  ['food', 'Serves food'],
  ['photos', 'Has photos'],
  ['rated', 'Rated by people'],
  ['honorary', HONORARY],
  ['been', "Pubs I've been to"],
  ['todo', "Pubs I haven't been to"],
];
const SCORES = [
  ['pint', 'The pint'],
  ['atmosphere', 'Atmosphere & music'],
  ['foodStaff', 'Food & staff'],
  ['craic', 'Craic'],
];

const $ = (id) => document.getElementById(id);
const state = {
  pubs: [], byId: new Map(), stats: {}, user: null,
  region: 'all', q: '', sort: 'top', show: 'all', drink: '', here: null, selected: null, tab: 'pubs',
  drinks: [], gigs: null, gigKind: 'everything', gigArea: 'all', gigMode: 'music', music: null, band: null, mview: null,
  postcards: {}, hidden: new Set(), weeklyKind: 'trad', weeklyArea: 'all', weekly: {}, match: null, matchSport: 'all', matchArea: 'all',
};
const mobile = () => matchMedia('(max-width: 820px)').matches;

/* ---------- helpers ---------- */
function km(a, b) {
  const r = (d) => (d * Math.PI) / 180;
  const h = Math.sin(r(b.lat - a.lat) / 2) ** 2 + Math.cos(r(a.lat)) * Math.cos(r(b.lat)) * Math.sin(r(b.lon - a.lon) / 2) ** 2;
  return 2 * 6371 * Math.asin(Math.sqrt(h));
}
const pctOf = (p) => state.stats[p.id]?.pct ?? null;
const pctLabel = (p) => (pctOf(p) == null ? 'Not rated yet' : `${pctOf(p)}%`);
const craicOf = (p) => state.stats[p.id]?.craic ?? null;
const been = (p) => (state.stats[p.id]?.myVisits ?? 0) > 0;
const musicOn = (p) => state.stats[p.id]?.music ?? null;
function matches(p) {
  const s = state.stats[p.id] || {};
  const m = musicOn(p);
  const ok = {
    all: true,
    'music-tonight': m === today(),
    'music-week': m != null && m <= inDays(6),
    'music-any': m != null,
    session: (s.weekly || []).some(([k]) => k === 'trad'),
    sport: (s.sports || []).length > 0 || (s.weekly || []).some(([k]) => k === 'sport'),
    food: !!s.food,
    photos: (s.photos ?? 0) > 0,
    rated: (s.ratings ?? 0) > 0,
    honorary: !!p.honorary,
    been: been(p),
    todo: !been(p),
  }[state.show];
  return ok && !state.hidden.has(p.id) && inRegion(p, state.region) && (!state.drink || (s.drinks || []).includes(state.drink));
}
const craicColour = (v) => (v >= MAX_CRAIC ? 'var(--gold)' : v >= 55 ? 'var(--green-2)' : v >= 30 ? '#8da05a' : '#9c8c74');
const fmtDay = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const today = () => ymd(new Date());
const inDays = (n) => { const d = new Date(); d.setDate(d.getDate() + n); return ymd(d); };
const drinkOptions = (sel = '', blank = 'Pick a drink') => `<option value="">${blank}</option>` + state.drinks.map((g) =>
  `<optgroup label="${esc(g.group)}">${g.items.map((d) => `<option${d === sel ? ' selected' : ''}>${esc(d)}</option>`).join('')}</optgroup>`).join('');
const dayLabel = (d) => (d === today() ? 'Tonight' : d === inDays(1) ? 'Tomorrow'
  : new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' }));
const timeLabel = (t) => { if (!t) return ''; const [h, m] = t.split(':').map(Number); return `${h % 12 || 12}${m ? ':' + String(m).padStart(2, '0') : ''}${h < 12 ? 'am' : 'pm'}`; };

/* ---------- map ---------- */
const map = L.map('map', { zoomControl: false }).setView(REGIONS[0].center, REGIONS[0].zoom);
paintedMap({ attribution: `${OSM} · pubs also from <a href="https://overturemaps.org">Overture Maps</a>` }).addTo(map);
map.attributionControl.setPrefix(false);
L.control.zoom({ position: 'bottomleft' }).addTo(map);
const markers = new Map();
// Nearby pins merge into a numbered circle until you zoom in. The open pub stays its own pin.
const cluster = L.markerClusterGroup({
  maxClusterRadius: 45, disableClusteringAtZoom: 14, showCoverageOnHover: false, spiderfyOnMaxZoom: false, chunkedLoading: true,
  iconCreateFunction: (c) => { const n = c.getChildCount(), s = n < 10 ? 30 : n < 100 ? 36 : 44; return L.divIcon({ className: '', html: `<div class="pin-cluster" style="width:${s}px;height:${s}px">${n}</div>`, iconSize: [s, s] }); },
}).addTo(map);
const solo = L.layerGroup().addTo(map);

function pinIcon(p) {
  const cls = ['pub-pin', p.honorary && 'honorary', been(p) && 'been', (craicOf(p) ?? 0) >= 75 && 'hot', state.selected === p.id && 'sel'].filter(Boolean).join(' ');
  return L.divIcon({ className: '', html: `<div class="${cls}"></div>`, iconSize: [18, 18], iconAnchor: [9, 9] });
}
function drawMarkers() {
  const grouped = [], alone = [];
  for (const p of state.pubs) {
    let m = markers.get(p.id);
    if (!m) {
      m = L.marker([p.lat, p.lon], { title: p.name });
      m.on('click', () => tapPub(p));
      markers.set(p.id, m);
    }
    m.setIcon(pinIcon(p));
    if (!(matches(p) || p.id === state.selected)) continue;
    (p.id === state.selected ? alone : grouped).push(m);
  }
  cluster.clearLayers();
  cluster.addLayers(grouped);
  solo.clearLayers();
  for (const m of alone) solo.addLayer(m);
}

/** Tapping a pub on the map brings up its postcard. Beside the map its page opens too; on a phone the card links to it. */
function tapPub(p) {
  if (!mobile()) openPub(p.id, { move: false });
  const own = state.stats[p.id]?.postcard, art = state.postcards[p.id], photo = state.stats[p.id]?.cover;
  const el = document.createElement('div');
  el.innerHTML = `<button class="postcard map-postcard" aria-label="Open ${esc(p.name)}">
    ${own ? `<img src="${esc(own)}" width="720" height="480" alt="Watercolour postcard of ${esc(p.name)}">`
      : art ? `<img src="/img/postcards/${art}-small.webp" width="720" height="480" alt="Watercolour postcard of ${esc(p.name)}">`
      : photo ? `<img src="${esc(photo)}" alt="">`
        : `<span class="no-art"><img src="/img/brand/celtic-cross.webp" alt=""><b>${esc(p.name)}</b></span>`}
    <span class="cap"><b>${esc(p.name)}</b><span>${esc([p.town, pctLabel(p)].filter(Boolean).join(' · '))}</span>${p.honorary ? `<em>${HONORARY}</em>` : ''}</span>
    <span class="go">See the pub</span></button>`;
  el.firstChild.onclick = () => { map.closePopup(); openPub(p.id); };
  L.popup({ className: 'postcard-pop', minWidth: 250, maxWidth: 250, offset: [0, -6], autoPanPaddingTopLeft: [12, mobile() ? 64 : 12], autoPanPaddingBottomRight: [12, 12] })
    .setLatLng([p.lat, p.lon]).setContent(el).openOn(map);
}

function fitRegion() {
  // Everywhere: start on Britain and Ireland (the whole world is too far out to be useful).
  if (state.region === 'all') return map.setView(REGIONS[0].center, 6);
  const pts = state.pubs.filter((p) => inRegion(p, state.region)).map((p) => [p.lat, p.lon]);
  if (pts.length) map.fitBounds(pts, { padding: [30, 30], maxZoom: 14 });
}

/* ---------- list ---------- */
function filtered() {
  const q = state.q.trim().toLowerCase();
  let list = state.pubs.filter((p) => matches(p) && (!q || `${p.name} ${p.town} ${p.address}`.toLowerCase().includes(q)));
  const by = {
    top: (a, b) => ((pctOf(b) ?? -1) - (pctOf(a) ?? -1)) || a.name.localeCompare(b.name),
    craic: (a, b) => ((craicOf(b) ?? -1) - (craicOf(a) ?? -1)) || a.name.localeCompare(b.name),
    near: (a, b) => (state.here ? km(state.here, a) - km(state.here, b) : a.name.localeCompare(b.name)),
    az: (a, b) => a.name.localeCompare(b.name),
  };
  return list.sort(by[state.sort]);
}
function renderList() {
  const list = filtered();
  $('count').textContent = `${list.length} pub${list.length === 1 ? '' : 's'}${state.sort === 'near' && !state.here ? ' · allow location to sort by distance' : ''}${state.drink ? ` · showing pubs people have said serve ${state.drink}` : ''}`;
  $('list').innerHTML = list.map((p) => {
    const c = craicOf(p);
    const dist = state.here ? ` · ${km(state.here, p).toFixed(1)} km` : '';
    return `<li tabindex="0" data-id="${esc(p.id)}">
      ${state.stats[p.id]?.cover ? `<div class="pin photo"><img src="${esc(state.stats[p.id].cover)}" alt="" loading="lazy">${been(p) ? `<span class="tick">${icon('check')}</span>` : ''}</div>`
        : `<div class="pin ${been(p) ? 'been' : ''}">${been(p) ? icon('check') : icon('pint')}</div>`}
      <div class="main"><div class="name">${esc(p.name)}</div><div class="sub">${esc(p.town || p.address)}${dist}</div>${p.honorary ? `<div class="tag honorary">${HONORARY}</div>` : ''}${musicOn(p) ? `<div class="tag">${icon('music')} ${musicOn(p) === today() ? 'Live music tonight' : 'Live music ' + esc(dayLabel(musicOn(p)).replace(/^Tomorrow$/, 'tomorrow'))}</div>` : ''}</div>
      <div class="score">${esc(pctLabel(p))}${c != null ? `<span class="c">Craic ${c}/90</span>` : ''}</div>
    </li>`;
  }).join('') || '<li class="muted">No pubs match. Try another search or area.</li>';
}
$('list').addEventListener('click', (e) => { const li = e.target.closest('li[data-id]'); if (li) openPub(li.dataset.id); });
$('list').addEventListener('keydown', (e) => { if (e.key === 'Enter') { const li = e.target.closest('li[data-id]'); if (li) openPub(li.dataset.id); } });

// Area values: an area key, 'all', a continent ('c:Europe') or a country split into states ('n:United States').
const ABROAD = new Map();
function inRegion(p, r) {
  if (r === 'all') return true;
  if (r.startsWith('c:')) return ABROAD.get(p.region)?.continent === r.slice(2);
  if (r.startsWith('n:')) return ABROAD.get(p.region)?.country === r.slice(2);
  return p.region === r;
}
// Area choices: Britain and Ireland, then each continent by country, biggest first (the US then by state).
function regionOptions(sel = null) {
  const opt = (r) => `<option value="${esc(r.key)}"${r.key === sel ? ' selected' : ''}>${esc(r.label)}</option>`;
  const abroad = [...ABROAD.values()];
  let html = REGIONS.filter((r) => !ABROAD.has(r.key)).map(opt).join('');
  for (const c of ['Europe', 'North America', 'South America', 'Asia', 'Africa', 'Oceania']) {
    const inIt = abroad.filter((a) => a.continent === c);
    if (!inIt.length) continue;
    const split = [...new Set(inIt.filter((a) => a.country).map((a) => a.country))];
    const items = [...inIt.filter((a) => !a.country).map((a) => ({ key: a.key, label: a.label, n: a.pubs })),
      ...split.map((n) => ({ key: `n:${n}`, label: `${n} (all)`, n: inIt.filter((a) => a.country === n).reduce((t, a) => t + a.pubs, 0) }))]
      .sort((a, b) => b.n - a.n || a.label.localeCompare(b.label));
    html += `<optgroup label="${esc(c)}">${opt({ key: `c:${c}`, label: `All of ${c}` })}${items.map(opt).join('')}</optgroup>`;
    for (const n of split) html += `<optgroup label="${esc(n)}">${inIt.filter((a) => a.country === n).map(opt).join('')}</optgroup>`;
  }
  return html;
}
// The filter dropdowns appear twice (above the list, and over the map on phones); both stay in step.
function drawFilters() {
  const html = `<select data-f="region" aria-label="Area">${regionOptions()}</select>
    <select data-f="show" aria-label="Show">${SHOW.map(([k, l]) => `<option value="${k}">${l}</option>`).join('')}</select>
    <select data-f="drink" aria-label="Pint served">${drinkOptions('', 'Any pint')}</select>`;
  for (const el of document.querySelectorAll('[data-filters]')) el.innerHTML = html;
  syncFilters();
}
function syncFilters() {
  for (const sel of document.querySelectorAll('[data-f]')) {
    sel.value = state[sel.dataset.f];
    sel.classList.toggle('on', !!state[sel.dataset.f] && !['all'].includes(state[sel.dataset.f]));
  }
}
document.addEventListener('change', (e) => {
  const sel = e.target.closest('[data-f]');
  if (!sel) return;
  state[sel.dataset.f] = sel.value;
  if ((sel.dataset.f === 'show' && (sel.value === 'been' || sel.value === 'todo')) && !state.user) {
    alert('Sign in to see the pubs you\'ve been to.');
  }
  syncFilters();
  drawMarkers();
  if (sel.dataset.f === 'region') fitRegion();
  renderList();
});
$('q').addEventListener('input', (e) => { state.q = e.target.value; renderList(); });
$('sort').addEventListener('change', (e) => { state.sort = e.target.value; if (state.sort === 'near' && !state.here) locate(); renderList(); });

function locate() {
  if (!navigator.geolocation) return;
  navigator.geolocation.getCurrentPosition((pos) => {
    state.here = { lat: pos.coords.latitude, lon: pos.coords.longitude };
    map.setView([state.here.lat, state.here.lon], 14);
    L.circleMarker([state.here.lat, state.here.lon], { radius: 8, color: '#fff', weight: 3, fillColor: '#2b7bff', fillOpacity: 1 }).addTo(map);
    state.sort = 'near';
    $('sort').value = 'near';
    renderList();
  }, () => alert('Couldn\'t get your location. Check your browser lets this site see it.'), { enableHighAccuracy: true, timeout: 10000 });
}
$('near').addEventListener('click', locate);
/** Just finds where you are (for "Near me" gigs), without moving the map. */
function locateMe(quiet = false) {
  return new Promise((ok, no) => {
    if (!navigator.geolocation) return no(new Error('No location'));
    navigator.geolocation.getCurrentPosition((pos) => { state.here = { lat: pos.coords.latitude, lon: pos.coords.longitude }; ok(); },
      () => { if (!quiet) alert('Couldn\'t get your location. Check your browser lets this site see it.'); no(new Error('No location')); }, { timeout: 10000 });
  });
}

/* ---------- tabs ---------- */
function setTab(tab) {
  state.tab = tab;
  for (const b of document.querySelectorAll('.side-tabs button')) b.setAttribute('aria-selected', String(b.dataset.tab === tab));
  $('p-pubs').classList.toggle('hidden', tab !== 'pubs' && tab !== 'map');
  $('p-mine').classList.toggle('hidden', tab !== 'mine');
  $('p-gigs').classList.toggle('hidden', tab !== 'gigs');
  $('p-pub').classList.toggle('hidden', tab !== 'pub');
  document.body.classList.toggle('show-map', tab === 'map');
  if (tab === 'map') document.documentElement.style.setProperty('--map-top', document.querySelector('.side-tabs').getBoundingClientRect().bottom + 'px');
  // Fit the map to the area the first time it's shown; after that it stays where you left it (e.g. back from a pub).
  if (tab === 'map') setTimeout(() => { map.invalidateSize(); if (!state.mapSeen && !state.selected && !state.here) fitRegion(); state.mapSeen = true; }, 50);
  if (tab === 'mine') renderMine();
  if (tab === 'gigs') renderGigs();
}
document.querySelector('.side-tabs').addEventListener('click', (e) => {
  const b = e.target.closest('[data-tab]');
  if (!b) return;
  const music = b.dataset.tab === 'gigs';
  if (music) { state.gigMode = 'music'; state.band = null; state.mview = null; }
  history.replaceState(null, '', music ? '/track/?tab=music' : '/track/');
  document.title = TITLE;
  state.selected = null;
  drawMarkers();
  setTab(b.dataset.tab);
});

/* ---------- pub page ---------- */
const TITLE = 'Craic Track · Irish pubs, rated and tracked';
let lastListTab = 'pubs';
let listScroll = 0;
async function openPub(id, { push = true, move = true } = {}) {
  const p = state.byId.get(id);
  if (!p) return;
  // Remember where you came from (the map, the list, What's on...) so Back returns there.
  if (state.tab !== 'pub') { lastListTab = state.tab; listScroll = window.scrollY; }
  state.selected = id;
  map.closePopup();
  drawMarkers();
  if (push) { history.pushState({ id }, '', `/track/?pub=${encodeURIComponent(id)}`); state.pushed = true; }
  document.title = `${p.name} · Craic Track`;
  setTab('pub');
  if (!mobile() && move) map.setView([p.lat, p.lon], Math.max(map.getZoom(), 15));
  const el = $('p-pub');
  el.scrollTop = 0;
  if (mobile()) window.scrollTo(0, 0);
  if (p.retired) { el.innerHTML = `${top(p)}<div class="block muted">No longer on the Irish pub list. Your own visits and ratings for it are kept.</div>`; return; }
  el.innerHTML = `${top(p)}<div class="block muted">Loading…</div>`;
  let d;
  await loadGoing();
  try { d = await api(`pubs/${encodeURIComponent(id)}`); }
  catch (err) { el.innerHTML = `${top(p)}<div class="block msg err">${esc(err.message)}</div>`; return; }
  if (state.selected !== id) return;
  renderPub(p, d);
}
function top(p, cover = null, canManage = false, site = null, card = null) {
  const links = [
    site && `<a href="${esc(site)}"><strong>Website</strong></a>`,
    !site && p.website && `<a href="${esc(p.website)}" target="_blank" rel="noopener">Website ↗</a>`,
    p.phone && `<a href="tel:${esc(p.phone)}">${esc(p.phone)}</a>`,
    `<a href="https://www.openstreetmap.org/?mlat=${p.lat}&mlon=${p.lon}#map=18/${p.lat}/${p.lon}" target="_blank" rel="noopener">Map ↗</a>`,
    `<a href="https://www.google.com/maps/dir/?api=1&destination=${p.lat},${p.lon}" target="_blank" rel="noopener">Directions ↗</a>`,
    !p.retired && `<a href="/crawl/?start=${encodeURIComponent(p.id)}">Plan a crawl from here</a>`,
  ].filter(Boolean).join('');
  const thumb = cover || (state.stats[p.id]?.cover ? { thumb: state.stats[p.id].cover } : null);
  const share = p.retired ? '' : `<div class="block share-block">${shareHtml(`${location.origin}/track/?pub=${encodeURIComponent(p.id)}`, `${p.name}${p.town ? ', ' + p.town : ''} on Craic Track`)}</div>`;
  return `<div class="top${thumb || canManage ? ' has-cover' : ''}">
    <button class="back" id="back">← Back</button>
    ${thumb ? `<button class="cover" id="cover" aria-label="Open the main photo"><img src="${esc(thumb.full || thumb.thumb)}" alt=""></button>`
      : canManage ? `<label class="cover add" aria-label="Add the main photo">${icon('camera')}<span>Add photo</span><input type="file" id="cover-file" accept="image/*" hidden></label>` : ''}
    <h2>${esc(p.name)}</h2>
    <div class="addr">${esc(p.address || p.town)}</div>
  </div>
  ${p.honorary ? `<div class="honorary-note"><b>${HONORARY}</b><span>Not an Irish pub, but you'd never complain.</span></div>` : ''}
  ${card ? `<button class="postcard pub-postcard" id="own-postcard" aria-label="Open the postcard"><img src="${esc(card.full)}" width="${card.w}" height="${card.h}" alt="Watercolour postcard of ${esc(p.name)}"></button>`
    : state.postcards[p.id] ? `<a class="postcard pub-postcard" href="/img/postcards/${state.postcards[p.id]}.webp" target="_blank" rel="noopener"><img src="/img/postcards/${state.postcards[p.id]}-small.webp" width="720" height="480" alt="Watercolour postcard of ${esc(p.name)}"></a>` : ''}
  <div class="block links">${links}</div>${share}`;
}
// A few words about the pub, always with where they came from. The pub and the admin can change or hide them.
function aboutHtml(d) {
  const a = d.about;
  if (!a && !d.canManage) return '';
  const link = /^https?:\/\//.test(a?.url || '');
  const name = a?.source ? (link ? `<a href="${esc(a.url)}" target="_blank" rel="noopener">${esc(a.source)}</a>` : esc(a.source)) : '';
  const day = a?.at ? new Date(a.at + 'T12:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
  const from = !a || a.hidden ? '' : a.quote ? `In their own words, from ${name} (${day})`
    : a.fromPub && !name ? `From the pub (${day})` : name ? `Where this is from: ${name} (${day})` : '';
  const says = a?.text ? `<p class="about-text">${a.quote ? `“${esc(a.text)}”` : esc(a.text)}</p>${from ? `<p class="small muted about-from">${from}</p>` : ''}`
    : `<p class="muted small" style="margin:0">${a?.hidden ? 'Hidden, so visitors don\'t see anything here.' : 'Nothing written about this pub yet. Only you can see this.'}</p>`;
  const edit = !d.canManage ? '' : `<details class="about-edit"><summary class="small">${a?.text ? 'Change or hide this' : 'Write something'}</summary>
    <form id="about-form">
      <label for="about-text" class="small">A few words about the pub</label>
      <textarea id="about-text" name="text" maxlength="600" rows="5">${esc(a?.text || '')}</textarea>
      <label for="about-source" class="small">Where it's from${d.iOwn ? ' (leave empty if it\'s from you)' : ''}</label>
      <input id="about-source" name="source" maxlength="80" value="${esc(a?.source || '')}" placeholder="e.g. The pub's own website">
      <label for="about-url" class="small">Link to it (optional)</label>
      <input id="about-url" name="url" inputmode="url" maxlength="400" value="${esc(a?.url || '')}" placeholder="https://">
      <div class="form-actions"><button class="btn green small" type="submit">Save</button>${a?.text ? '<button class="btn small ghost-dark" type="button" data-about="hide">Hide it</button>' : ''}${a?.edited || a?.hidden ? '<button class="btn small ghost-dark" type="button" data-about="reset">Go back to the original</button>' : ''}</div>
      <p class="small" id="about-out" role="status"></p>
    </form></details>`;
  return `<div class="block about"><h3>About the pub</h3>${says}${edit}</div>`;
}
// Does it serve food? Anyone signed in can say, until the pub does: then it's theirs to change.
function foodHtml(d, u) {
  const f = d.food;
  const says = !f ? '<p class="muted small" style="margin:0">Nobody has said if they serve food yet.</p>'
    : `<p style="margin:0">${f.serves ? `<span class="pill green">${icon('plate')} Serves food</span>` : '<span class="pill">No food</span>'}${f.fromPub ? ' <span class="pill green">From the pub</span>' : ''}</p>${f.note ? `<p style="margin:6px 0 0">${esc(f.note)}</p>` : ''}`;
  if (!u?.verified || (f?.fromPub && !d.canManage)) return says;
  if (d.canManage) return `${says}<form id="food-form" style="margin-top:10px">
      <label for="food-serves" class="small">${d.iOwn ? 'Do you serve food?' : 'Do they serve food?'}</label>
      <select id="food-serves" name="serves"><option value="">Not saying</option><option value="1"${f?.serves ? ' selected' : ''}>Yes, we serve food</option><option value="0"${f && !f.serves ? ' selected' : ''}>No food</option></select>
      <label for="food-note" class="small">Food times or what's on the menu (optional)</label>
      <input id="food-note" name="note" maxlength="120" value="${esc(f?.note || '')}" placeholder="e.g. Kitchen open 12 to 9, roasts on Sunday">
      <div class="form-actions"><button class="btn green small" type="submit">Save</button><span class="small" id="food-out"></span></div></form>`;
  return `${says}<div class="form-actions" style="margin-top:8px">${f?.serves ? '' : '<button class="btn small" data-food="1">They serve food</button>'}${f && !f.serves ? '' : '<button class="btn small" data-food="0">No food here</button>'}<span class="small" id="food-out"></span></div>`;
}
function renderPub(p, d) {
  const u = state.user;
  const c = d.craic;
  const v = c ?? 0;
  const signin = (what) => (!u
    ? `<div class="signin-note"><a href="/account/?next=${encodeURIComponent(location.pathname + location.search)}">Sign in</a> or <a href="/account/?mode=signup">create an account</a> to ${what}.</div>`
    : !u.verified ? `<div class="signin-note">Confirm your email to ${what}. Check your inbox for a link from noreply@craic.online, or <a href="/account/">resend it</a>.</div>` : '');
  const photos = d.photos.filter((ph) => ph.id !== d.postcard?.id); // the postcard is at the top already
  const mine = d.mine || { pint: 7, atmosphere: 7, foodStaff: 7, craic: 7, price: '', comment: '' };

  $('p-pub').innerHTML = `${top(p, d.cover, d.canManage, d.site, d.postcard)}
  ${d.status ? `<div class="block status-note"><b>${d.status === 'removed' ? 'Taken off the map.' : 'Being checked.'}</b> ${d.status === 'removed' ? 'This pub was reported as closed or not an Irish pub, and that was checked. Your own visits and ratings are kept.' : 'A few people have said this pub has closed or isn\'t an Irish pub, so it\'s off the map until it\'s checked.'}</div>` : ''}
  ${d.iOwn || (u && u.admin) ? `<a class="owner-stats" href="/my-pub/?id=${encodeURIComponent(p.id)}">${d.iOwn ? 'Your pub' : 'Admin'}: see how it's doing (views, rank, reviews) →</a>` : ''}
  ${u && u.admin ? `<div class="block admin-row"><a class="btn small ghost-dark" href="/admin/?pub=${encodeURIComponent(p.id)}#pubs">Edit this pub</a>
    <button class="btn small honorary-btn" id="honorary" type="button" aria-pressed="${!!p.honorary}">${HONORARY}</button></div>` : ''}
  ${aboutHtml(d)}
  <div class="block">
    <div class="pct">${d.pct == null ? '–' : d.pct + '%'}</div>
    <div class="muted small">${d.pct == null ? 'Not rated yet. Be the first!' : `overall · from ${d.ratings} rating${d.ratings === 1 ? '' : 's'}`}</div>
    ${d.avg ? `<div class="bars">${SCORES.map(([k, label]) => `<span>${label}</span><div class="bar"><i style="width:${d.avg[k] * 10}%"></i></div><b>${d.avg[k]}</b>`).join('')}</div>
` : ''}
    ${d.owners.length ? `<p class="small" style="margin:12px 0 0;display:flex;gap:8px;align-items:center">${d.owners.map((o) => avatarHtml(o, 'sm')).join('')}<span>Run by ${d.owners.map((o) => esc(o.name)).join(' & ')}</span><span class="pill green">Verified</span></p>` : ''}
    ${p.note ? `<p class="small muted" style="margin-top:10px"><i>${esc(p.note)}</i></p>` : ''}
    ${p.source ? `<p class="small muted" style="margin-top:10px">Listed from: ${/^https:\/\//.test(p.source) ? `<a href="${esc(p.source)}" target="_blank" rel="noopener">${esc(p.source.replace(/^https:\/\/(www\.)?/, '').split('/')[0])}</a>` : esc(p.source)}</p>` : ''}
    ${!d.owners.length && !d.myClaim ? `<p class="small muted" style="margin:10px 0 0">Run this pub? <a href="/account/?mode=signup">Claim it</a> to post what's on.</p>` : d.myClaim === 'pending' ? '<p class="small muted" style="margin:10px 0 0">Your claim for this pub is being checked.</p>' : ''}
  </div>

  <div class="block">
    <h3>Photos ${photos.length ? `<span class="muted small">(${photos.length})</span>` : ''}</h3>
    ${photos.length ? `<div class="gallery">${photos.map((ph, i) => `<button class="ph" data-ph="${i}" aria-label="Open photo${ph.caption ? ': ' + esc(ph.caption) : ''}"><img src="${ph.thumb}" alt="" loading="lazy">${d.cover?.id === ph.id ? '<span class="main">Main photo</span>' : ph.kind === 'poster' ? '<span>Poster</span>' : ''}</button>`).join('')}</div>`
      : '<p class="muted small">No photos yet. Add one so people can see what it\'s like.</p>'}
    ${u && u.verified ? `<form id="photo-form" class="photo-form">
      <label class="btn small ghost-dark file-btn">${icon('camera')} Add a photo<input type="file" name="file" accept="image/*" hidden></label>
      <select name="kind" aria-label="What the photo shows">${d.canManage ? '<option value="postcard">Postcard, shown big at the top</option>' : ''}<option value="place"${d.canManage && d.postcard ? ' selected' : ''}>Photo of the pub</option><option value="poster">Poster or what's on</option></select>
      <input name="caption" maxlength="120" placeholder="Caption (optional)">
      ${d.canManage ? `<label class="check-inline"><input type="checkbox" name="cover"${d.cover ? '' : ' checked'}> Make it the round main photo too</label>` : ''}
      <span class="small muted" id="photo-out"></span>
    </form>` : signin('add photos')}
  </div>

  <div class="block whats-on">
    <h3>What's on</h3>
    ${d.note ? `<p style="white-space:pre-line;margin:0 0 4px">${esc(d.note.text)}</p><p class="small muted" style="margin:0 0 10px">From the pub · ${new Date(d.note.updatedAt * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })}</p>` : ''}
    ${d.regulars.length ? `<h4 class="small" style="margin:0 0 6px">Every week</h4><div class="regulars">${d.regulars.map((r) => regularHtml(r, u)).join('')}</div>` : ''}
    ${d.events.length ? `<div class="gigs">${d.events.map((e) => gigHtml(e, false)).join('')}</div>` : d.regulars.length ? '' : '<p class="muted small">Nothing listed yet. Seen a poster? Add the gigs so everyone knows.</p>'}
    ${u && u.verified ? `<div class="form-actions" style="margin-top:10px"><button class="btn green small" id="add-gig">Add live music or an event</button><button class="btn small ghost-dark" id="add-weekly">Add a weekly night</button></div>
      <form id="weekly-form" class="weekly-form hidden">
        <div class="filter-row"><select name="kind" aria-label="What's on">${Object.entries(KINDS).map(([k, l]) => `<option value="${k}"${k === 'trad' ? ' selected' : ''}>${l}</option>`).join('')}</select>
        <select name="dow" aria-label="Day">${DAYS.map((x, i) => `<option value="${i}">Every ${x}</option>`).join('')}</select>
        <input name="time" type="time" aria-label="Start time"></div>
        <input name="title" maxlength="80" placeholder="Name (optional), e.g. Tuesday trad session">
        <div class="form-actions"><button class="btn green small" type="submit">Add it</button><span class="small" id="weekly-out"></span></div>
      </form>` : signin('add what\'s on')}
    ${d.iOwn ? `<form id="note" style="margin-top:14px"><label for="note-text" class="small">Regular notice from the pub (shown at the top)</label><textarea id="note-text" name="text" maxlength="600" placeholder="Trad session every Thursday 9pm, all matches shown, quiz Sunday…" style="min-height:70px">${esc(d.note?.text || '')}</textarea>
      <div class="form-actions"><button class="btn green small" type="submit">Update notice</button><span class="small muted" id="note-out"></span></div></form>` : ''}
  </div>

  <div class="block">
    <h3>Pints and prices</h3>
    ${d.drinks.length ? `<p class="small" style="margin:0 0 6px"><b>On here:</b></p><div class="taps">${d.drinks.map((x) => `<span class="tap">${esc(x.drink)}${x.canRemove ? `<button data-undrink="${esc(x.drink)}" aria-label="Take ${esc(x.drink)} off">×</button>` : ''}</span>`).join('')}</div>`
      : '<p class="muted small">Nobody has listed the pints here yet.</p>'}
    ${d.prices.length ? `<table class="prices"><thead><tr><th>Pint</th><th>Price</th><th></th></tr></thead><tbody>${d.prices.map((x) => `<tr><td>${esc(x.drink)}</td><td><b>${money(x.price, p)}</b></td><td class="muted small">${x.n === 1 ? '1 report' : x.n + ' reports'}${d.myPrices[x.drink] != null ? ` · you: ${money(d.myPrices[x.drink], p)}` : ''}</td></tr>`).join('')}</tbody></table>` : ''}
    ${d.avgPrice ? `<p class="small muted" style="margin:6px 0 0">Average pint here: <b>${money(d.avgPrice, p)}</b></p>` : ''}
    ${u && u.verified ? `<form id="price-form" class="price-form">
      <label for="pr-drink">What did your pint cost?</label>
      <div class="price-row"><select id="pr-drink" name="drink" required>${drinkOptions()}</select>
      <span class="money"><span>${symbolFor(p)}</span><input name="price" type="number" step="${currency(p).dp ? '0.01' : '1'}" min="${currency(p).min}" max="${currency(p).max}" inputmode="decimal" placeholder="${currency(p).example}" aria-label="Price in ${currency(p).name}"></span>
      <button class="btn green small" type="submit">Save</button></div>
      <p class="small muted" style="margin:6px 0 0">Leave the price empty to just say they have it on.</p>
      <span class="small" id="price-out"></span>
    </form>` : signin('add pints and prices')}
  </div>

  <div class="block">
    <h3>Food</h3>
    ${foodHtml(d, u)}
  </div>

  <div class="block">
    <h3>Sport on TV</h3>
    ${d.sports.length ? `<div class="taps">${d.sports.map((x) => `<span class="tap">${esc(x.label)}${x.canRemove ? `<button data-unsport="${esc(x.sport)}" aria-label="Take ${esc(x.label)} off">×</button>` : ''}</span>`).join('')}</div>`
      : '<p class="muted small">Nobody has said what sport they show yet.</p>'}
    ${u && u.verified ? `<form id="sport-form" class="price-row" style="margin-top:8px"><select name="sport" aria-label="Sport" required><option value="">They show…</option>${Object.entries(SPORTS).filter(([k]) => !d.sports.some((x) => x.sport === k)).map(([k, l]) => `<option value="${k}">${l}</option>`).join('')}</select>
      <button class="btn green small" type="submit">Add</button><span class="small" id="sport-out"></span></form>` : ''}
    <p class="small muted" style="margin:8px 0 0">A big match on here? Add it with "Add live music or an event" and pick "Sport on TV", and it shows in <a href="/track/?tab=match">Where's the match on?</a></p>
  </div>

  <div class="block">
    <h3>Craic Bar <span class="muted small" style="font-weight:600;float:right">${c == null ? 'No craic reported tonight' : `${v} / ${MAX_CRAIC}`}</span></h3>
    <div class="craic-track"><i style="width:${(v / MAX_CRAIC) * 100}%;background:${craicColour(v)}"></i></div>
    ${v >= MAX_CRAIC ? '<div class="ninety">The craic was 90!</div>' : ''}
    <p class="small muted" style="margin-top:6px">${d.craicVotes ? `${d.craicVotes} report${d.craicVotes === 1 ? '' : 's'} tonight · resets at 6am` : 'Resets every night at 6am'}</p>
    ${u && u.verified ? `<b class="small">How's the craic right now?</b>
      <div class="craic-btns" id="craic-btns">${CRAIC_LEVELS.map((l) => `<button data-l="${l.level}" aria-pressed="${d.myCraic === l.level}"><b>${l.level}</b>${l.label}</button>`).join('')}</div>` : signin('report the craic')}
  </div>

  <div class="block">
    <h3>${d.mine ? 'Your rating' : 'Rate this pub'}</h3>
    ${u && u.verified ? `<form id="rate">
      ${SCORES.map(([k, label]) => `<div class="score-row"><label for="r-${k}">${label}</label><output id="o-${k}">${mine[k]}</output>
        <input type="range" id="r-${k}" name="${k}" min="1" max="10" value="${mine[k]}"></div>`).join('')}
      <label for="r-comment">Comment (optional, others can see it)</label>
      <textarea id="r-comment" name="comment" maxlength="500" style="min-height:70px">${esc(mine.comment ?? '')}</textarea>
      <div class="form-actions"><button class="btn green" type="submit">${d.mine ? 'Update rating' : 'Save rating'}</button><span class="small muted" id="rate-out"></span></div>
    </form>` : signin('rate this pub')}
  </div>

  <div class="block">
    <h3>I've been here ${d.visits.length ? `<span class="muted small">(${d.visits.length} visit${d.visits.length === 1 ? '' : 's'})</span>` : ''}</h3>
    ${u ? `<form id="visit">
      <div class="row" style="display:flex;gap:8px"><input type="date" name="day" value="${today()}" max="${today()}" aria-label="Date of visit" style="flex:1">
      <button class="btn green small" type="submit">Log visit</button></div>
      <textarea name="note" placeholder="A note about the night (optional)" maxlength="1000" style="min-height:60px;margin-top:8px"></textarea>
    </form>
    <div style="margin-top:10px">${d.visits.map((x) => `<div class="visit"><span class="when">${esc(fmtDay(x.day))}</span>
      <button class="linkish small" data-del="${x.id}" style="float:right">Delete</button>${x.note ? `<div>${esc(x.note)}</div>` : ''}</div>`).join('')}</div>`
    : signin('log your visits')}
  </div>

  <div class="block">
    <h3>What people say</h3>
    ${d.comments.length ? d.comments.map((x) => `<div class="comment">${avatarHtml(x, 'sm')}<div>
      <span class="who">${esc(x.name)}</span>${x.owner ? ' <span class="pill green">Works here</span>' : ''}
      <div class="muted small">${[x.where, `${x.pct}%`, new Date(x.at * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })].filter(Boolean).map(esc).join(' · ')}</div>
      <div>${esc(x.comment)}</div></div></div>`).join('') : '<p class="muted small">No comments yet.</p>'}
  </div>

  <div class="block is-right">
    <h3>Is this right?</h3>
    ${d.myFlag ? `<p class="small" style="margin:0">You said: <b>${esc((FLAGS.find(([k]) => k === d.myFlag) || [, d.myFlag])[1])}</b>. Thanks, it'll be checked. <button class="linkish small" id="unflag">Take it back</button></p>`
      : u && u.verified ? `<p class="small muted" style="margin:0 0 8px">${p.honorary ? 'Closed down, or something wrong?' : 'Closed down, or not really an Irish pub?'} Tell us. When 3 people say so, it comes off the map until it's checked.</p>
      <form id="flag-form"><div class="filter-row">${FLAGS.filter(([k]) => !(p.honorary && k === 'not-irish')).map(([k, l]) => `<label class="check-inline"><input type="radio" name="reason" value="${k}" required> ${l}</label>`).join('')}</div>
      <input name="note" maxlength="300" placeholder="What's wrong? (needed for 'something else')" style="margin-top:6px">
      <div class="form-actions"><button class="btn small ghost-dark" type="submit">Send</button><span class="small" id="flag-out"></span></div></form>`
      : signin('report a closed or wrong pub')}
  </div>`;

  $('honorary')?.addEventListener('click', async (e) => {
    e.target.disabled = true;
    try {
      const { pub } = await api(`admin/pubs/${encodeURIComponent(p.id)}/honorary`, { method: 'POST', body: { on: !p.honorary } });
      p.honorary = pub.honorary;
      drawMarkers();
      renderList();
      renderPub(p, d);
    } catch (err) { alert(err.message); e.target.disabled = false; }
  });
  wireShare($('p-pub'));
  $('back').onclick = () => {
    // Opened from inside the page: step back in the browser's history too, so its back button stays in step.
    if (state.pushed && history.state?.id) { history.back(); return; }
    history.replaceState(null, '', '/track/');
    closePub();
  };

  $('craic-btns')?.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-l]');
    if (!b) return;
    try { await api(`pubs/${encodeURIComponent(p.id)}/craic`, { method: 'POST', body: { level: +b.dataset.l } }); await refresh(p.id); }
    catch (err) { alert(err.message); }
  });

  $('note')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try { await api(`pubs/${encodeURIComponent(p.id)}/note`, { method: 'POST', body: { text: e.target.elements.text.value } }); await refresh(p.id); }
    catch (err) { $('note-out').textContent = err.message; }
  });

  $('add-gig')?.addEventListener('click', () => gigForm(p.id));
  $('add-weekly')?.addEventListener('click', () => $('weekly-form').classList.toggle('hidden'));
  $('weekly-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = Object.fromEntries(new FormData(e.target));
    try { await api(`pubs/${encodeURIComponent(p.id)}/regulars`, { method: 'POST', body: { ...f, dow: +f.dow } }); state.weekly = {}; state.music = null; await refresh(p.id); }
    catch (err) { $('weekly-out').textContent = err.message; $('weekly-out').className = 'small msg err'; }
  });
  const saveAbout = async (body) => {
    try { await api(`pubs/${encodeURIComponent(p.id)}/about`, { method: 'POST', body }); toast('Saved.'); await refresh(p.id); }
    catch (err) { $('about-out').textContent = err.message; }
  };
  $('about-form')?.addEventListener('submit', (e) => { e.preventDefault(); const f = e.target.elements; saveAbout({ text: f.text.value, source: f.source.value, url: f.url.value }); });
  for (const b of $('p-pub').querySelectorAll('[data-about]')) b.onclick = () => saveAbout({ [b.dataset.about]: true });
  const saveFood = async (body) => {
    try { await api(`pubs/${encodeURIComponent(p.id)}/food`, { method: 'POST', body }); toast('Saved. Thanks.'); await refresh(p.id); }
    catch (err) { $('food-out').textContent = err.message; }
  };
  for (const b of $('p-pub').querySelectorAll('[data-food]')) b.onclick = () => saveFood({ serves: b.dataset.food === '1' });
  $('food-form')?.addEventListener('submit', (e) => { e.preventDefault(); const f = e.target.elements; saveFood({ serves: f.serves.value === '' ? null : f.serves.value === '1', note: f.note.value }); });
  $('sport-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try { await api(`pubs/${encodeURIComponent(p.id)}/sports`, { method: 'POST', body: { sport: e.target.elements.sport.value } }); state.match = null; await refresh(p.id); }
    catch (err) { $('sport-out').textContent = err.message; }
  });
  $('flag-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = Object.fromEntries(new FormData(e.target));
    try { await api(`pubs/${encodeURIComponent(p.id)}/flag`, { method: 'POST', body: f }); await refresh(p.id); }
    catch (err) { $('flag-out').textContent = err.message; $('flag-out').className = 'small msg err'; }
  });
  $('unflag')?.addEventListener('click', async () => {
    try { await api(`pubs/${encodeURIComponent(p.id)}/flag`, { method: 'POST', body: { reason: null } }); await refresh(p.id); }
    catch (err) { alert(err.message); }
  });

  const pf = $('photo-form');
  pf?.elements.file.addEventListener('change', async (e) => {
    const f = e.target.files[0];
    if (!f) return;
    $('photo-out').textContent = 'Uploading…';
    try {
      await uploadPhoto(p.id, f, pf.elements.kind.value, pf.elements.caption.value, pf.elements.cover?.checked);
      if (d.canManage) await loadStats();
      await refresh(p.id);
    } catch (err) { $('photo-out').textContent = err.message; }
  });
  $('p-pub').querySelector('.gallery')?.addEventListener('click', (e) => {
    const b = e.target.closest('[data-ph]');
    const ph = b && d.photos.filter((x) => x.id !== d.postcard?.id)[+b.dataset.ph];
    if (ph) showPhoto(ph, () => refresh(p.id), d.canManage ? { pubId: p.id, isCover: d.cover?.id === ph.id } : null);
  });
  $('own-postcard')?.addEventListener('click', () => showPhoto(d.postcard, async () => { await loadStats(); await refresh(p.id); }, d.canManage ? { pubId: p.id, isCover: d.cover?.id === d.postcard.id, isCard: true } : null));
  $('cover-file')?.addEventListener('change', async (e) => {
    const f = e.target.files[0];
    if (!f) return;
    const lbl = e.target.closest('.cover');
    lbl.classList.add('busy');
    lbl.querySelector('span').textContent = 'Uploading…';
    try { await uploadPhoto(p.id, f, 'place', '', true); await loadStats(); await refresh(p.id); }
    catch (err) { alert(err.message); lbl.classList.remove('busy'); lbl.querySelector('span').textContent = 'Add photo'; }
  });
  $('cover')?.addEventListener('click', () => {
    const c = d.cover || { full: state.stats[p.id]?.cover };
    showPhoto(c, () => refresh(p.id), d.canManage && d.cover ? { pubId: p.id, isCover: true } : null);
  });

  $('price-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target.elements;
    if (!f.drink.value) { $('price-out').textContent = 'Pick the drink first.'; return; }
    try {
      if (f.price.value === '') await api(`pubs/${encodeURIComponent(p.id)}/drinks`, { method: 'POST', body: { drink: f.drink.value } });
      else await api(`pubs/${encodeURIComponent(p.id)}/price`, { method: 'POST', body: { drink: f.drink.value, price: +f.price.value } });
      await refresh(p.id);
    } catch (err) { $('price-out').textContent = err.message; }
  });

  const rate = $('rate');
  if (rate) {
    for (const [k] of SCORES) $(`r-${k}`).addEventListener('input', (e) => { $(`o-${k}`).textContent = e.target.value; });
    rate.addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = Object.fromEntries(new FormData(rate));
      const body = { pint: +f.pint, atmosphere: +f.atmosphere, foodStaff: +f.foodStaff, craic: +f.craic, price: mine.price ?? null, comment: f.comment };
      try { await api(`pubs/${encodeURIComponent(p.id)}/rating`, { method: 'POST', body }); await refresh(p.id); }
      catch (err) { $('rate-out').textContent = err.message; }
    });
  }

  const visit = $('visit');
  if (visit) {
    visit.addEventListener('submit', async (e) => {
      e.preventDefault();
      try { await api(`pubs/${encodeURIComponent(p.id)}/visits`, { method: 'POST', body: Object.fromEntries(new FormData(visit)) }); await refresh(p.id); }
      catch (err) { alert(err.message); }
    });
  }
}
// one listener for the "Delete" buttons on visits, whichever pub is open
$('p-pub').addEventListener('click', async (e) => {
  const un = e.target.closest('[data-undrink]');
  if (un) {
    if (!confirm(`Take ${un.dataset.undrink} off the list?`)) return;
    try { await api(`pubs/${encodeURIComponent(state.selected)}/drinks`, { method: 'POST', body: { drink: un.dataset.undrink, remove: true } }); await refresh(state.selected); }
    catch (err) { alert(err.message); }
    return;
  }
  const us = e.target.closest('[data-unsport]');
  if (us) {
    try { await api(`pubs/${encodeURIComponent(state.selected)}/sports`, { method: 'POST', body: { sport: us.dataset.unsport, remove: true } }); state.match = null; await refresh(state.selected); }
    catch (err) { alert(err.message); }
    return;
  }
  if (await regularAction(e, () => refresh(state.selected))) return;
  if (await gigAction(e, () => refresh(state.selected))) return;
  const b = e.target.closest('[data-del]');
  if (!b || !confirm('Delete this visit?')) return;
  try { await api(`visits/${b.dataset.del}`, { method: 'DELETE' }); await refresh(state.selected); }
  catch (err) { alert(err.message); }
});
async function refresh(id) {
  await loadStats();
  const scroll = $('p-pub').scrollTop;
  const pageScroll = window.scrollY;
  const d = await api(`pubs/${encodeURIComponent(id)}`);
  renderPub(state.byId.get(id), d);
  $('p-pub').scrollTop = scroll;
  window.scrollTo(0, pageScroll);
}

/* ---------- live music: gig cards, the add form, photos ---------- */
// "I'm going": saved to your passport (it counts as been once the date has passed); friends see it too.
function goingHtml(key) {
  if (!state.user) return `<a class="btn small" href="/account/?next=${encodeURIComponent(location.pathname + location.search)}" aria-label="Sign in to say you're going">I'm going</a>`;
  const on = state.going?.mine.has(key);
  const friends = state.going?.friends[key] || [];
  const who = friends.length ? `<span class="going-who">${esc(friends[0].name)}${friends.length > 1 ? ` and ${friends.length - 1} more` : ''} going</span>` : '';
  return `<button class="btn small going-btn${on ? ' on' : ''}" data-going="${esc(key)}" aria-pressed="${on}">${on ? icon('check') + ' Going' : 'I\'m going'}</button>${who}`;
}
async function loadGoing() {
  if (!state.user || state.going) return;
  try { const d = await api('going'); state.going = { mine: new Set(d.mine), friends: d.friends || {} }; } catch { state.going = { mine: new Set(), friends: {} }; }
}
/* ---------- weekly nights ---------- */
function regularHtml(r, u, showPub = false) {
  const p = state.byId.get(r.pubId);
  const checked = Math.round((Date.now() / 1000 - r.checked) / 86400);
  return `<div class="regular" data-reg="${r.id}">
    <div class="when"><b>${showPub ? '' : 'Every '}${esc(r.day)}</b>${r.time ? ` · ${esc(timeLabel(r.time))}` : ''}</div>
    <div class="what"><b>${esc(r.title)}</b>${r.title !== KINDS[r.kind] ? ` <span class="pill">${esc(KINDS[r.kind] || r.kind)}</span>` : ''}${r.fromPub ? ' <span class="pill green">From the pub</span>' : ''}
      ${showPub && p ? `<div class="small"><button class="linkish" data-open="${esc(p.id)}">${esc(p.name)}</button>${p.town ? ` <span class="muted">· ${esc(p.town)}</span>` : ''}</div>` : ''}
      ${r.details ? `<div class="small muted">${esc(r.details)}</div>` : ''}
      <div class="small muted">${checked < 2 ? 'Checked this week' : checked < 45 ? `Last said to be on ${checked} days ago` : `Not checked for ${Math.round(checked / 30)} months`}${u && u.verified ? ` · <button class="linkish" data-reg-act="still">Still on</button> · <button class="linkish" data-reg-act="gone">Not on any more</button>${r.canDelete ? ' · <button class="linkish" data-reg-act="delete">Delete</button>' : ''}` : ''}</div>
    </div></div>`;
}
async function regularAction(e, after) {
  const o = e.target.closest('[data-open]');
  if (o) { openPub(o.dataset.open); return true; }
  const b = e.target.closest('[data-reg-act]');
  if (!b) return false;
  const id = b.closest('[data-reg]').dataset.reg;
  const act = b.dataset.regAct;
  if (act === 'delete' && !confirm('Delete this weekly night?')) return true;
  try {
    const r = act === 'delete' ? await api(`regulars/${id}`, { method: 'DELETE' }) : await api(`regulars/${id}/${act}`, { method: 'POST', body: {} });
    toast(act === 'still' ? 'Thanks, marked as still on.' : r.removed ? 'Taken off.' : 'Thanks. Once a few people say so, it comes off.');
    state.weekly = {};
    state.music = null;
    await after();
  } catch (err) { alert(err.message); }
  return true;
}

function gigHtml(e, showPub = true) {
  const p = state.byId.get(e.pubId);
  const bits = [showPub ? null : dayLabel(e.day), timeLabel(e.time), KINDS[e.kind]].filter(Boolean).map(esc).join(' · ');
  return `<div class="gig">
    ${e.photo ? `<button class="gig-thumb" data-poster="${esc(e.photo.full)}" aria-label="Open the poster"><img src="${e.photo.thumb}" alt="" loading="lazy"></button>` : `<div class="gig-thumb none">${icon(MUSIC.includes(e.kind) ? 'music' : 'spark')}</div>`}
    <div class="gig-main">
      <div class="gig-title">${esc(e.title)}${e.fromPub ? ' <span class="pill green">From the pub</span>' : ''}</div>
      <div class="small muted">${bits}</div>
      ${showPub && p ? `<button class="linkish gig-pub" data-open="${esc(p.id)}">${icon('pin')} ${esc(p.name)}${p.town ? ', ' + esc(p.town) : ''}</button>` : ''}
      ${e.details ? `<div class="small">${esc(e.details)}</div>` : ''}
      <div class="gig-acts">${goingHtml('pub:' + e.id)}</div>
      <div class="gig-acts small">${e.canDelete ? `<button class="linkish" data-gig-del="${e.id}">Delete</button>` : ''}<button class="linkish muted" data-gig-report="${e.id}">Report</button></div>
    </div>
  </div>`;
}
async function report(type, id) {
  const reason = prompt('What\'s wrong with it? (optional) We\'ll take a look.');
  if (reason === null) return;
  try { await api('report', { method: 'POST', body: { type, id, reason } }); alert('Thanks. We\'ll check it.'); }
  catch (err) { alert(err.message); }
}
// clicks inside a gig card; returns true if it handled the click
async function gigAction(e, after) {
  const going = e.target.closest('[data-going]');
  if (going) {
    await loadGoing();
    const key = going.dataset.going;
    const on = !state.going.mine.has(key);
    going.disabled = true;
    try {
      await api('going', { method: 'POST', body: { key, going: on } });
      if (on) state.going.mine.add(key); else state.going.mine.delete(key);
      for (const b of document.querySelectorAll(`[data-going="${CSS.escape(key)}"]`)) {
        b.classList.toggle('on', on); b.setAttribute('aria-pressed', String(on)); b.innerHTML = on ? icon('check') + ' Going' : 'I\'m going';
      }
    } catch (err) { alert(err.message); }
    going.disabled = false;
    return true;
  }
  const open = e.target.closest('[data-open]');
  if (open) { openPub(open.dataset.open); return true; }
  const poster = e.target.closest('[data-poster]');
  if (poster) { showPhoto({ full: poster.dataset.poster }); return true; }
  const del = e.target.closest('[data-gig-del]');
  if (del) {
    if (confirm('Delete this from the listings?')) {
      try { await api(`events/${del.dataset.gigDel}`, { method: 'DELETE' }); await after(); } catch (err) { alert(err.message); }
    }
    return true;
  }
  const rep = e.target.closest('[data-gig-report]');
  if (rep) { await report('event', +rep.dataset.gigReport); return true; }
  return false;
}

// Shrinks a photo in the browser before upload (phones take huge ones), then sends it.
async function uploadPhoto(pubId, file, kind, caption, cover = false) {
  let src;
  try { src = await createImageBitmap(file, { imageOrientation: 'from-image' }); }
  catch {
    src = await new Promise((ok, bad) => { const i = new Image(); i.onload = () => ok(i); i.onerror = () => bad(new Error('That photo couldn\'t be opened. Try a JPG or PNG.')); i.src = URL.createObjectURL(file); });
  }
  const w = src.width, h = src.height, k = Math.min(1, 2000 / Math.max(w, h));
  const c = document.createElement('canvas');
  c.width = Math.round(w * k); c.height = Math.round(h * k);
  c.getContext('2d').drawImage(src, 0, 0, c.width, c.height);
  const blob = await new Promise((ok) => c.toBlob(ok, 'image/jpeg', 0.85));
  const qs = new URLSearchParams({ kind, caption: caption || '' });
  if (cover) qs.set('cover', '1');
  const res = await fetch(`/api/pubs/${encodeURIComponent(pubId)}/photos?${qs}`, { method: 'POST', credentials: 'same-origin', headers: { 'X-Craic': '1', 'Content-Type': 'image/jpeg' }, body: blob });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || 'The photo didn\'t upload. Try again.');
  return data.photo;
}

const dlg = $('dlg');
dlg.addEventListener('click', (e) => { if (e.target === dlg || e.target.closest('[data-close]')) dlg.close(); });
function showPhoto(ph, after, manage = null) {
  dlg.className = 'dlg photo';
  dlg.innerHTML = `<img src="${esc(ph.full)}" alt="${esc(ph.caption || '')}">
    <div class="ph-bar">${ph.caption ? `<b>${esc(ph.caption)}</b>` : ''}${ph.by ? `<span class="muted small">Added by ${esc(ph.by)}</span>` : ''}
      <span class="sp"></span>${manage ? (manage.isCover ? '<button class="linkish" data-ph-uncover>Remove as main photo</button>' : '<button class="btn small" data-ph-cover>Make this the main photo</button>') + (manage.isCard ? '<button class="linkish" data-ph-uncard>Not a postcard</button>' : '<button class="btn small" data-ph-card>Show as the postcard</button>') : ''}${ph.canDelete ? '<button class="linkish" data-ph-del>Delete</button>' : ''}${ph.id ? '<button class="linkish" data-ph-report>Report</button>' : ''}<button class="btn small" data-close>Close</button></div>`;
  dlg.querySelector('[data-ph-del]')?.addEventListener('click', async () => {
    if (!confirm('Delete this photo?')) return;
    try { await api(`photos/${ph.id}`, { method: 'DELETE' }); dlg.close(); after && after(); } catch (err) { alert(err.message); }
  });
  const setCover = async (photoId, what = 'cover') => {
    try { await api(`pubs/${encodeURIComponent(manage.pubId)}/${what}`, { method: 'POST', body: { photoId } }); dlg.close(); await loadStats(); after && after(); }
    catch (err) { alert(err.message); }
  };
  dlg.querySelector('[data-ph-cover]')?.addEventListener('click', () => setCover(ph.id));
  dlg.querySelector('[data-ph-card]')?.addEventListener('click', () => setCover(ph.id, 'postcard'));
  dlg.querySelector('[data-ph-uncard]')?.addEventListener('click', () => setCover(null, 'postcard'));
  dlg.querySelector('[data-ph-uncover]')?.addEventListener('click', () => setCover(null));
  dlg.querySelector('[data-ph-report]')?.addEventListener('click', () => report('photo', ph.id));
  dlg.showModal();
}

function nightRow(time = '') {
  return `<div class="night"><input type="date" name="day" min="${today()}" value="" required aria-label="Date">
    <input type="time" name="time" value="${esc(time)}" aria-label="Start time">
    <input name="title" maxlength="80" placeholder="Who's on, e.g. The Lagan Boys" required aria-label="Who's on">
    <button type="button" class="linkish" data-rm aria-label="Remove this night">×</button></div>`;
}
function gigForm(pubId = null) {
  const fixed = pubId && state.byId.get(pubId);
  dlg.className = 'dlg form';
  dlg.innerHTML = `<form method="dialog" id="gig-form" novalidate>
    <h3>Add live music or an event</h3>
    <p class="small muted" style="margin-top:0">Seen a poster? Snap it and add every night on it in one go.</p>
    ${fixed ? `<p><b>${esc(fixed.name)}</b>${fixed.town ? ', ' + esc(fixed.town) : ''}</p>`
      : `<label for="g-pub">Which pub?</label><input id="g-pub" autocomplete="off" placeholder="Start typing the pub's name"><ul class="suggest hidden" id="g-sug"></ul>`}
    <label for="g-kind">What's on</label>
    <select id="g-kind" name="kind">${Object.entries(KINDS).map(([k, l]) => `<option value="${k}">${l}</option>`).join('')}</select>
    <label>The poster (optional)</label>
    <label class="btn small ghost-dark file-btn">${icon('camera')} Snap or choose the poster<input type="file" name="poster" accept="image/*" hidden></label>
    <img id="g-prev" class="hidden poster-prev" alt="">
    <label>Nights</label>
    <div id="g-nights">${nightRow('21:00')}</div>
    <button type="button" class="linkish" id="g-more">+ Add another night</button>
    <label for="g-details">Anything else (optional)</label>
    <textarea id="g-details" name="details" maxlength="500" placeholder="Free in, tickets £10 on the door…" style="min-height:60px"></textarea>
    <div class="msg hidden" id="g-out" role="status"></div>
    <div class="form-actions"><button class="btn green" type="submit">Add to listings</button><button class="linkish" type="button" data-close>Cancel</button></div>
  </form>`;
  const f = $('gig-form');
  let chosen = fixed ? pubId : null;
  if (!fixed) {
    const inp = $('g-pub'), sug = $('g-sug');
    inp.addEventListener('input', () => {
      chosen = null;
      const q = inp.value.trim().toLowerCase();
      const hits = q.length < 2 ? [] : state.pubs.filter((p) => `${p.name} ${p.town}`.toLowerCase().includes(q)).slice(0, 8);
      sug.innerHTML = hits.map((p) => `<li data-id="${esc(p.id)}">${esc(p.name)} <span class="muted small">${esc(p.town || '')}</span></li>`).join('');
      sug.classList.toggle('hidden', !hits.length);
    });
    sug.addEventListener('click', (e) => {
      const li = e.target.closest('li[data-id]');
      if (!li) return;
      chosen = li.dataset.id;
      const p = state.byId.get(chosen);
      inp.value = p.name + (p.town ? ', ' + p.town : '');
      sug.classList.add('hidden');
    });
  }
  f.elements.poster.addEventListener('change', (e) => {
    const file = e.target.files[0];
    $('g-prev').classList.toggle('hidden', !file);
    if (file) $('g-prev').src = URL.createObjectURL(file);
  });
  $('g-more').addEventListener('click', () => {
    const rows = $('g-nights').querySelectorAll('.night');
    if (rows.length >= 20) return;
    const last = rows[rows.length - 1];
    $('g-nights').insertAdjacentHTML('beforeend', nightRow(last?.querySelector('[name=time]').value || ''));
  });
  $('g-nights').addEventListener('click', (e) => {
    const rm = e.target.closest('[data-rm]');
    if (rm && $('g-nights').children.length > 1) rm.closest('.night').remove();
  });
  f.addEventListener('submit', async (e) => {
    e.preventDefault();
    const out = $('g-out');
    if (!chosen) return showOut(out, 'Pick the pub from the list.');
    const nights = [...$('g-nights').querySelectorAll('.night')].map((r) => ({
      day: r.querySelector('[name=day]').value, time: r.querySelector('[name=time]').value, title: r.querySelector('[name=title]').value.trim(),
    })).filter((n) => n.day || n.title);
    if (!nights.length) return showOut(out, 'Add at least one night: the date and who\'s on.');
    const btn = f.querySelector('[type=submit]');
    btn.disabled = true;
    try {
      let photoId = null;
      const file = f.elements.poster.files[0];
      if (file) { showOut(out, 'Uploading the poster…', true); photoId = (await uploadPhoto(chosen, file, 'poster', '')).id; }
      const r = await api('events', { method: 'POST', body: { pubId: chosen, kind: f.elements.kind.value, details: f.elements.details.value, photoId, nights } });
      dlg.close();
      state.gigs = null;
      state.music = null;
      await loadStats();
      if (state.tab === 'gigs') renderGigs();
      if (state.tab === 'pub' && state.selected) await refresh(state.selected);
      toast(`Added ${r.added === 1 ? 'it' : r.added + ' nights'} to the listings.`);
    } catch (err) { showOut(out, err.message); btn.disabled = false; }
  });
  dlg.showModal();
}
function showOut(el, text, ok = false) { el.textContent = text; el.className = 'msg ' + (ok ? 'ok' : 'err'); }
function toast(text) {
  const t = document.createElement('div');
  t.className = 'toast';
  t.textContent = text;
  document.body.append(t);
  setTimeout(() => t.remove(), 3500);
}

/* ---------- live music tab ---------- */
const GIG_KINDS = [['allmusic', 'All live music'], ['music', 'Bands and singers'], ['trad', 'Trad sessions'], ['dj', 'DJs'], ['everything', 'Everything on (quiz, sport…)']];
const BACK = '<button class="linkish back" data-mode="music">← All live music</button>';
const MODES = ['music', 'pubs', 'weekly', 'match'];
// A band's page is /band/{name}; older links have it as /track/?tab=music&band={name}.
const bandHere = () => location.pathname.match(/^\/band\/([a-z0-9-]+)/)?.[1] || (new URLSearchParams(location.search).get('tab') === 'music' ? new URLSearchParams(location.search).get('band') : null);
const scrolls = new Map(); // where you were on each music page
const musicKey = () => `${state.gigMode}|${state.mview || ''}|${state.band || ''}`;
$('p-gigs').addEventListener('click', (e) => {
  const b = e.target.closest('[data-mode]');
  const band = e.target.closest('[data-band], [data-mview]');
  if (band && (e.metaKey || e.ctrlKey || e.shiftKey)) return; // a new tab
  if (band) e.preventDefault();
  if (b) openMusic(b.dataset.mode);
  else if (band) openMusic('music', band.dataset.band || null, band.dataset.mview || null);
});
// The music pages have their own addresses, so the phone's back button works between them.
function openMusic(mode, band = null, view = null) {
  scrolls.set(musicKey(), mobile() ? window.scrollY : $('p-gigs').scrollTop);
  state.gigMode = mode;
  state.band = band;
  state.mview = view;
  history.pushState({ music: true }, '', band ? `/band/${encodeURIComponent(band)}` : `/track/?tab=${mode}${view ? `&view=${view}` : ''}`);
  document.title = TITLE;
  renderGigs();
  scrollMusic(0);
}
function scrollMusic(y) { if (mobile()) window.scrollTo({ top: y, behavior: 'instant' }); else $('p-gigs').scrollTop = y; }

/* gigs: shared with the music page (music.js) */
const monthLabel = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
const shortDay = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' });
// The nearest Irish pub to a venue, for a pint before the gig (within 1.5 km).
function pubNear(e) {
  if (e.lat == null || e.rough) return null;
  let best = null;
  for (const p of state.pubs) {
    const d = km(e, p);
    if (d < 1.5 && (!best || d < best[1])) best = [p, d];
  }
  return best;
}
// Admin only: put a gig's ticket link right (the server opens the new one and checks the gig is on it), or take the gig off.
function fixGig(e, after) {
  if (!e) return;
  const now = ticketLinks(e);
  dlg.className = 'dlg form';
  dlg.innerHTML = `<form novalidate>
    <h3>Change the ticket link</h3>
    <p class="small"><b>${esc(e.act)}</b>, ${esc(shortDay(e.date))}, ${esc(e.venue)}${e.city ? ', ' + esc(e.city) : ''}</p>
    ${now.map((l) => `<p class="small muted fix-now">Now: <a href="${esc(l.url)}" target="_blank" rel="noopener">${esc(l.url)}</a></p>`).join('')}
    <label for="fg-url">The right link</label>
    <input id="fg-url" type="text" inputmode="url" autocapitalize="off" autocorrect="off" spellcheck="false" autocomplete="off" maxlength="600" placeholder="Paste the ticket page's address">
    <p class="small muted">We open it and check this gig is on it before changing anything.</p>
    <div class="msg hidden" role="status"></div>
    <div class="form-actions"><button class="btn green" type="submit">Check and change</button><button class="btn hidden" type="button" data-anyway>Use it anyway</button><button class="linkish" type="button" data-close>Cancel</button></div>
    <p class="fix-off"><button class="linkish small" type="button" data-hide>This gig is wrong, take it off</button></p>
  </form>`;
  const form = dlg.querySelector('form'), out = dlg.querySelector('.msg'), input = $('fg-url'), anyway = dlg.querySelector('[data-anyway]');
  const send = async (more, busy, done) => {
    const btns = form.querySelectorAll('button:not([data-close])');
    for (const b of btns) b.disabled = true;
    anyway.classList.add('hidden');
    showOut(out, busy, true);
    try {
      const r = await api('tours/gig', { method: 'POST', body: { id: e.id, act: e.act, ...more } });
      if (r.ok) { dlg.close(); toast(done(r)); await after(); return; }
      showOut(out, r.say);
      anyway.classList.remove('hidden');
    } catch (err) { showOut(out, err.message); }
    for (const b of btns) b.disabled = false;
  };
  const change = (force) => {
    const url = input.value.trim();
    if (!url) return showOut(out, 'Paste the right link first.');
    send({ url, anyway: force }, 'Checking the link…', (r) => (force ? 'Link changed.' : `Link changed. ${r.say}`));
  };
  input.oninput = () => anyway.classList.add('hidden');
  form.onsubmit = (ev) => { ev.preventDefault(); change(false); };
  anyway.onclick = () => change(true);
  dlg.querySelector('[data-hide]').onclick = () => { if (confirm('Take this gig off the list?')) send({ hide: true }, 'Taking it off…', () => 'Gig taken off.'); };
  dlg.showModal();
}
// Ticket links: one per site that sells the gig (older data had a single url).
const ticketLinks = (e) => (e.tickets?.length ? e.tickets : e.url ? [{ source: 'Ticketmaster', url: e.url }] : []).filter((t) => /^https:\/\//.test(t.url));
const music = musicPage({
  state, icon, km, today, inDays, timeLabel, monthLabel, shortDay, dayLabel, ticketLinks, goingHtml, loadGoing, pubNear, locateMe, gigForm, fixGig, toast,
  toList: () => { if (history.state?.music) history.back(); else openMusic('music'); },
});

async function renderGigs() {
  const el = $('p-gigs');
  if (state.gigMode === 'music') return music.render(el);
  if (state.gigMode === 'weekly') return renderWeekly(el);
  if (state.gigMode === 'match') return renderMatch(el);
  const u = state.user;
  await loadGoing();
  if (!state.gigs) {
    el.innerHTML = '<div class="mine muted">Loading…</div>';
    try { state.gigs = (await api('events')).events; } catch (err) { el.innerHTML = `<div class="mine msg err">${esc(err.message)}</div>`; return; }
  }
  const list = state.gigs.filter((e) => {
    const p = state.byId.get(e.pubId);
    const kindOk = state.gigKind === 'everything' || (state.gigKind === 'allmusic' ? MUSIC.includes(e.kind) : e.kind === state.gigKind);
    return p && kindOk && inRegion(p, state.gigArea);
  });
  const days = [];
  for (const e of list) { if (!days.length || days[days.length - 1][0] !== e.day) days.push([e.day, []]); days[days.length - 1][1].push(e); }
  el.innerHTML = `<div class="gigs-page">${BACK}
    <div class="gigs-head" style="margin-top:12px">
      <h3>In the pubs</h3>
      ${u && u.verified ? '<button class="btn green small" id="gig-add">Add a gig</button>' : ''}
    </div>
    <p class="small muted" style="margin:0 0 10px">What's on in the pubs, added by the pubs and by people who've seen the posters.</p>
    <div class="filter-row">
      <select id="gk" aria-label="Type">${GIG_KINDS.map(([k, l]) => `<option value="${k}"${k === state.gigKind ? ' selected' : ''}>${l}</option>`).join('')}</select>
      <select id="ga" aria-label="Area">${regionOptions(state.gigArea)}</select>
    </div>
    ${!u ? `<div class="signin-note" style="margin-top:10px"><a href="/account/?next=/track/">Sign in</a> or <a href="/account/?mode=signup">create an account</a> to add gigs. Run a pub? Claim it and your listings get a "From the pub" badge.</div>`
      : !u.verified ? '<div class="signin-note" style="margin-top:10px">Confirm your email to add gigs.</div>' : ''}
    ${days.length ? days.map(([day, es]) => `<h4 class="day">${esc(dayLabel(day))}</h4><div class="gigs">${es.map((e) => gigHtml(e)).join('')}</div>`).join('')
      : `<div class="empty"><p><b>Nothing listed${state.gigArea !== 'all' ? ' here' : ''} yet.</b></p><p class="small muted">Seen a poster in a pub? Add the gigs and they'll show up here for everyone.</p></div>`}
  </div>`;
  $('gk').onchange = (e) => { state.gigKind = e.target.value; renderGigs(); };
  $('ga').onchange = (e) => { state.gigArea = e.target.value; renderGigs(); };
  $('gig-add')?.addEventListener('click', () => gigForm());
}
$('p-gigs').addEventListener('click', async (e) => {
  if (await regularAction(e, async () => { state.match = null; renderGigs(); })) return;
  gigAction(e, async () => { state.gigs = null; state.match = null; state.music = null; await loadStats(); renderGigs(); });
});

/* ---------- every week: trad sessions, quizzes ---------- */
async function renderWeekly(el) {
  const u = state.user;
  const kind = state.weeklyKind;
  if (!state.weekly[kind]) {
    el.innerHTML = `<div class="gigs-page">${BACK}<p class="muted">Loading…</p></div>`;
    try { state.weekly[kind] = (await api(`sessions?kind=${kind}`)).sessions; } catch (err) { el.innerHTML = `<div class="gigs-page">${BACK}<div class="msg err">${esc(err.message)}</div></div>`; return; }
  }
  const list = state.weekly[kind].filter((r) => { const p = state.byId.get(r.pubId); return p && inRegion(p, state.weeklyArea); });
  const byDay = DAYS.map((d, i) => [d, list.filter((r) => r.dow === i)]).filter(([, rs]) => rs.length);
  // today first
  const todayDow = (new Date().getDay() + 6) % 7;
  byDay.sort((a, b) => ((DAYS.indexOf(a[0]) - todayDow + 7) % 7) - ((DAYS.indexOf(b[0]) - todayDow + 7) % 7));
  el.innerHTML = `<div class="gigs-page">${BACK}
    <p class="small muted" style="margin:10px 0">The same night every week: trad sessions, quizzes and more. Anyone can add one from a pub's page, and say if it's still on.</p>
    <div class="filter-row">
      <select id="wk" aria-label="What">${['trad', 'music', 'quiz', 'sport', 'comedy', 'dj', 'other'].map((k) => `<option value="${k}"${k === kind ? ' selected' : ''}>${k === 'trad' ? 'Trad sessions' : KINDS[k]}</option>`).join('')}</select>
      <select id="wa" aria-label="Area">${regionOptions(state.weeklyArea)}</select>
    </div>
    ${byDay.length ? byDay.map(([d, rs]) => `<h4 class="day">${DAYS.indexOf(d) === todayDow ? 'Tonight' : d}</h4><div class="regulars">${rs.map((r) => regularHtml(r, u, true)).join('')}</div>`).join('')
      : `<div class="empty"><p><b>None listed${state.weeklyArea !== 'all' ? ' here' : ''} yet.</b></p><p class="small muted">Know a pub with a regular ${kind === 'trad' ? 'session' : 'night'}? Open the pub and tap "Add a weekly night".</p></div>`}
  </div>`;
  $('wk').onchange = (e) => { state.weeklyKind = e.target.value; renderGigs(); };
  $('wa').onchange = (e) => { state.weeklyArea = e.target.value; renderGigs(); };
}

/* ---------- where's the match on? ---------- */
async function renderMatch(el) {
  if (!state.match) {
    el.innerHTML = `<div class="gigs-page">${BACK}<p class="muted">Loading…</p></div>`;
    try { state.match = await api('match'); } catch (err) { el.innerHTML = `<div class="gigs-page">${BACK}<div class="msg err">${esc(err.message)}</div></div>`; return; }
  }
  const m = state.match;
  const sport = state.matchSport;
  const inArea = (id) => { const p = state.byId.get(id); return p && !state.hidden.has(id) && inRegion(p, state.matchArea); };
  const events = m.events.filter((e) => inArea(e.pubId));
  const weekly = m.weekly.filter((r) => inArea(r.pubId));
  const pubs = Object.entries(m.pubs).filter(([id, sp]) => inArea(id) && (sport === 'all' || sp.includes(sport)))
    .map(([id, sp]) => [state.byId.get(id), sp]).sort((a, b) => a[0].name.localeCompare(b[0].name));
  const days = [];
  for (const e of events) { if (!days.length || days[days.length - 1][0] !== e.day) days.push([e.day, []]); days[days.length - 1][1].push(e); }
  el.innerHTML = `<div class="gigs-page">${BACK}
    <p class="small muted" style="margin:10px 0">Where's the match on? Big games the pubs are showing, and the pubs that show each sport. Pubs and regulars add them from the pub's page.</p>
    <div class="filter-row">
      <select id="ms" aria-label="Sport"><option value="all">Any sport</option>${Object.entries(m.sports).map(([k, l]) => `<option value="${k}"${k === sport ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>
      <select id="ma" aria-label="Area">${regionOptions(state.matchArea)}</select>
    </div>
    <h3 style="margin-top:14px">Coming up</h3>
    ${days.length ? days.map(([day, es]) => `<h4 class="day">${esc(dayLabel(day))}</h4><div class="gigs">${es.map((e) => gigHtml(e)).join('')}</div>`).join('') : '<p class="muted small">No matches listed here yet.</p>'}
    ${weekly.length ? `<h3 style="margin-top:14px">Every week</h3><div class="regulars">${weekly.map((r) => regularHtml(r, state.user, true)).join('')}</div>` : ''}
    <h3 style="margin-top:14px">Pubs that show ${sport === 'all' ? 'the sport' : esc(m.sports[sport])}</h3>
    ${pubs.length ? `<ul class="list">${pubs.map(([p, sp]) => `<li tabindex="0" data-id="${esc(p.id)}"><div class="pin">${icon('pint')}</div><div class="main"><div class="name">${esc(p.name)}</div><div class="sub">${esc(p.town || '')}</div><div class="tag">${sp.map((k) => esc(m.sports[k] || k)).join(' · ')}</div></div></li>`).join('')}</ul>`
      : '<p class="muted small">None listed here yet. Open a pub and add the sport it shows.</p>'}
  </div>`;
  $('ms').onchange = (e) => { state.matchSport = e.target.value; renderGigs(); };
  $('ma').onchange = (e) => { state.matchArea = e.target.value; renderGigs(); };
  el.querySelector('.list')?.addEventListener('click', (e) => { const li = e.target.closest('li[data-id]'); if (li) openPub(li.dataset.id); });
}

/* ---------- my pubs ---------- */
async function renderMine() {
  const el = $('p-mine');
  if (!state.user) {
    el.innerHTML = `<div class="mine"><h3>My pubs</h3><div class="signin-note"><a href="/account/?next=/track/">Sign in</a> or <a href="/account/?mode=signup">create an account</a> to log visits, rate pubs and track how many you've ticked off.</div></div>`;
    return;
  }
  el.innerHTML = '<div class="mine muted">Loading…</div>';
  let d;
  try { d = await api('my'); } catch (err) { el.innerHTML = `<div class="mine msg err">${esc(err.message)}</div>`; return; }
  const beenIds = new Set(d.visits.map((v) => v.pubId));
  const prog = REGIONS.filter((r) => r.key !== 'all').map((r) => {
    const all = state.pubs.filter((p) => p.region === r.key);
    const n = all.filter((p) => beenIds.has(p.id)).length;
    // Home areas always show; the rest once you've been to a pub there.
    if (!n && r.key !== 'manchester' && r.key !== 'antrim') return '';
    return `<div class="progress"><div class="small"><b>${r.label}</b> <span class="muted">· ${n} of ${all.length}</span></div><div class="bar"><i style="width:${all.length ? (n / all.length) * 100 : 0}%"></i></div></div>`;
  }).join('');
  // Average pint per currency, so pounds and euros aren't mixed.
  const avgBy = {};
  for (const r of d.ratings) {
    if (!(r.price > 0)) continue;
    const pub = state.byId.get(r.pubId);
    (avgBy[currencyCode(pub)] ||= { pub, xs: [] }).xs.push(r.price);
  }
  const avgPint = Object.values(avgBy).map(({ pub, xs }) => money(xs.reduce((a, b) => a + b, 0) / xs.length, pub)).join(' · ');
  el.innerHTML = `<div class="mine">
    <div class="mine-links"><a class="btn green small" href="/passport/">${icon('trophy')} Your pub passport</a> <a class="btn small" href="/friends/">${icon('user')} Friends</a> <a class="btn small" href="/track/?tab=music&amp;view=favourites">${icon('heart')} Favourite musicians</a></div>
    <div class="stats">
      <div class="stat"><b>${beenIds.size}</b><span class="small">pubs visited</span></div>
      <div class="stat"><b>${d.visits.length}</b><span class="small">visits</span></div>
      <div class="stat"><b>${avgPint || '–'}</b><span class="small">avg pint</span></div>
    </div>
    <h3>Progress</h3>${prog}
    <h3>Your rankings</h3>
    ${d.ratings.length ? `<ul class="list">${d.ratings.map((r, i) => { const p = state.byId.get(r.pubId); return p ? `<li tabindex="0" data-id="${esc(p.id)}"><div class="pin">${i + 1}</div><div class="main"><div class="name">${esc(p.name)}</div><div class="sub">${esc(p.town)}</div></div><div class="score">${r.pct}%</div></li>` : ''; }).join('')}</ul>` : '<p class="muted small">You haven\'t rated any pubs yet.</p>'}
    <h3 style="margin-top:18px">Recent visits</h3>
    ${d.visits.length ? `<ul class="list">${d.visits.slice(0, 30).map((v) => { const p = state.byId.get(v.pubId); return p ? `<li tabindex="0" data-id="${esc(p.id)}"><div class="pin been">${icon('check')}</div><div class="main"><div class="name">${esc(p.name)}</div><div class="sub">${esc(fmtDay(v.day))}${v.note ? ' · ' + esc(v.note) : ''}</div></div></li>` : ''; }).join('')}</ul>` : '<p class="muted small">No visits logged yet. Open a pub and tap "Log visit".</p>'}
  </div>`;
  for (const ul of el.querySelectorAll('.list')) ul.addEventListener('click', (e) => { const li = e.target.closest('li[data-id]'); if (li) openPub(li.dataset.id); });
}

/* ---------- start ---------- */
async function loadStats() {
  try { const r = await api('pubs'); state.stats = r.pubs || {}; state.hidden = new Set(r.hidden || []); } catch { state.stats = {}; }
  drawMarkers();
  renderList();
}
function closePub() {
  state.selected = null;
  state.pushed = false;
  drawMarkers();
  document.title = TITLE;
  setTab(lastListTab);
  if (mobile() && lastListTab !== 'map') window.scrollTo(0, listScroll);
}
window.addEventListener('popstate', () => {
  const q = new URLSearchParams(location.search);
  const id = q.get('pub');
  if (id) { openPub(id, { push: false }); return; }
  const wasPub = state.tab === 'pub';
  if (bandHere() || MODES.includes(q.get('tab'))) {
    state.band = bandHere();
    state.gigMode = state.band ? 'music' : q.get('tab');
    state.mview = q.get('view');
    lastListTab = 'gigs';
    if (!wasPub) listScroll = scrolls.get(musicKey()) || 0;
  }
  closePub();
  if (!wasPub && lastListTab === 'gigs') scrollMusic(listScroll);
});

(async () => {
  const [{ pubs, gone }, user, drinks, retired, countries, postcards] = await Promise.all([loadPubList(), me(), fetch('/track/drinks.json').then((r) => r.json()),
    fetch('/track/retired.json').then((r) => r.json()).catch(() => []), loadCountries(),
    fetch('/track/postcards.json').then((r) => r.json()).catch(() => ({}))]);
  state.postcards = postcards;
  // The rest of the world: one area per country (per state in the US) with pubs on the list.
  for (const c of countries) {
    ABROAD.set(c.key, c);
    REGIONS.push({ key: c.key, label: c.country ? `${c.label}, ${c.country === 'United States' ? 'USA' : c.country}` : c.label, center: c.center, zoom: c.zoom });
  }
  // Pubs taken off the list: not on the map or in the list, but your earlier visits and ratings still show.
  for (const p of [...retired, ...gone]) state.byId.set(p.id, { ...p, retired: true });
  state.pubs = pubs;
  state.user = user;
  state.drinks = drinks;
  drawFilters();
  const tabParam = bandHere() ? 'music' : new URLSearchParams(location.search).get('tab');
  for (const p of pubs) state.byId.set(p.id, p);
  if (MODES.includes(tabParam)) {
    state.gigMode = tabParam;
    state.band = bandHere();
    state.mview = new URLSearchParams(location.search).get('view');
    setTab('gigs');
  }
  await loadStats();
  fitRegion();
  const id = new URLSearchParams(location.search).get('pub');
  if (id && state.byId.has(id)) openPub(id, { push: false });
  setInterval(loadStats, 60000); // keep the Craic Bar live
})();
