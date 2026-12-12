// Craic Track on the web: the map, the pub list, pub pages with ratings / Craic Bar / visits, and "My pubs".
import { api, me, esc, avatarHtml } from '/js/common.js';
const icon = (n) => `<svg class="i" aria-hidden="true"><use href="/img/icons.svg#${n}"/></svg>`;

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
  region: 'all', q: '', sort: 'lilys', been: 'all', here: null, selected: null, tab: 'pubs',
};
const mobile = () => matchMedia('(max-width: 820px)').matches;

/* ---------- helpers ---------- */
function km(a, b) {
  const r = (d) => (d * Math.PI) / 180;
  const h = Math.sin(r(b.lat - a.lat) / 2) ** 2 + Math.cos(r(a.lat)) * Math.cos(r(b.lat)) * Math.sin(r(b.lon - a.lon) / 2) ** 2;
  return 2 * 6371 * Math.asin(Math.sqrt(h));
}
const pctOf = (p) => (p.benchmark ? 100 : state.stats[p.id]?.pct ?? null);
const pctLabel = (p) => (p.benchmark ? 'The Benchmark' : pctOf(p) == null ? 'Not rated yet' : `${pctOf(p)}% of Lily's`);
const craicOf = (p) => state.stats[p.id]?.craic ?? null;
const been = (p) => (state.stats[p.id]?.myVisits ?? 0) > 0;
const craicColour = (v) => (v >= MAX_CRAIC ? 'var(--gold)' : v >= 55 ? 'var(--green-2)' : v >= 30 ? '#8da05a' : '#9c8c74');
const fmtDay = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
const today = () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

/* ---------- map ---------- */
const map = L.map('map', { zoomControl: true }).setView(REGIONS[0].center, REGIONS[0].zoom);
L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
  maxZoom: 19,
  attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
}).addTo(map);
const markers = new Map();

function pinIcon(p) {
  if (p.benchmark) return L.divIcon({ className: '', html: '<div class="lilys-pin">L</div>', iconSize: [26, 26], iconAnchor: [13, 13] });
  const cls = ['pub-pin', been(p) && 'been', (craicOf(p) ?? 0) >= 75 && 'hot', state.selected === p.id && 'sel'].filter(Boolean).join(' ');
  return L.divIcon({ className: '', html: `<div class="${cls}"></div>`, iconSize: [18, 18], iconAnchor: [9, 9] });
}
function drawMarkers() {
  for (const p of state.pubs) {
    let m = markers.get(p.id);
    if (!m) {
      m = L.marker([p.lat, p.lon], { title: p.name, zIndexOffset: p.benchmark ? 1000 : 0 }).addTo(map);
      m.on('click', () => openPub(p.id));
      markers.set(p.id, m);
    }
    m.setIcon(pinIcon(p));
  }
}

function fitRegion() {
  const pts = state.pubs.filter((p) => state.region === 'all' || p.region === state.region).map((p) => [p.lat, p.lon]);
  if (pts.length) map.fitBounds(pts, { padding: [30, 30], maxZoom: 14 });
}

/* ---------- list ---------- */
function filtered() {
  const q = state.q.trim().toLowerCase();
  let list = state.pubs.filter((p) =>
    (state.region === 'all' || p.region === state.region) &&
    (!q || `${p.name} ${p.town} ${p.address}`.toLowerCase().includes(q)) &&
    (state.been === 'all' || (state.been === 'been') === been(p)));
  const by = {
    lilys: (a, b) => (b.benchmark - a.benchmark) || ((pctOf(b) ?? -1) - (pctOf(a) ?? -1)) || a.name.localeCompare(b.name),
    craic: (a, b) => ((craicOf(b) ?? -1) - (craicOf(a) ?? -1)) || a.name.localeCompare(b.name),
    near: (a, b) => (state.here ? km(state.here, a) - km(state.here, b) : a.name.localeCompare(b.name)),
    az: (a, b) => a.name.localeCompare(b.name),
  };
  return list.sort(by[state.sort]);
}
function renderList() {
  const list = filtered();
  $('count').textContent = `${list.length} pub${list.length === 1 ? '' : 's'}${state.sort === 'near' && !state.here ? ' · allow location to sort by distance' : ''}`;
  $('list').innerHTML = list.map((p) => {
    const c = craicOf(p);
    const dist = state.here ? ` · ${km(state.here, p).toFixed(1)} km` : '';
    return `<li tabindex="0" data-id="${esc(p.id)}">
      <div class="pin ${p.benchmark ? 'lilys' : been(p) ? 'been' : ''}">${p.benchmark ? 'L' : been(p) ? icon('check') : icon('pint')}</div>
      <div class="main"><div class="name">${esc(p.name)}</div><div class="sub">${esc(p.town || p.address)}${dist}</div></div>
      <div class="score">${esc(pctLabel(p))}${c != null ? `<span class="c">Craic ${c}/90</span>` : ''}</div>
    </li>`;
  }).join('') || '<li class="muted">No pubs match. Try another search or area.</li>';
}
$('list').addEventListener('click', (e) => { const li = e.target.closest('li[data-id]'); if (li) openPub(li.dataset.id); });
$('list').addEventListener('keydown', (e) => { if (e.key === 'Enter') { const li = e.target.closest('li[data-id]'); if (li) openPub(li.dataset.id); } });

$('regions').innerHTML = REGIONS.map((r) => `<button class="chip" data-r="${r.key}" aria-pressed="${r.key === 'all'}">${r.label}</button>`).join('');
$('regions').addEventListener('click', (e) => {
  const b = e.target.closest('[data-r]');
  if (!b) return;
  state.region = b.dataset.r;
  for (const c of $('regions').children) c.setAttribute('aria-pressed', String(c === b));
  fitRegion();
  renderList();
});
$('q').addEventListener('input', (e) => { state.q = e.target.value; renderList(); });
$('sort').addEventListener('change', (e) => { state.sort = e.target.value; if (state.sort === 'near' && !state.here) locate(); renderList(); });
$('been').addEventListener('change', (e) => { state.been = e.target.value; renderList(); });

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

/* ---------- tabs ---------- */
function setTab(tab) {
  state.tab = tab;
  for (const b of document.querySelectorAll('.side-tabs button')) b.setAttribute('aria-selected', String(b.dataset.tab === tab));
  $('p-pubs').classList.toggle('hidden', tab !== 'pubs' && tab !== 'map');
  $('p-mine').classList.toggle('hidden', tab !== 'mine');
  $('p-pub').classList.toggle('hidden', tab !== 'pub');
  document.body.classList.toggle('show-map', tab === 'map');
  if (tab === 'map') setTimeout(() => { map.invalidateSize(); if (!state.selected && !state.here) fitRegion(); }, 50);
  if (tab === 'mine') renderMine();
}
document.querySelector('.side-tabs').addEventListener('click', (e) => {
  const b = e.target.closest('[data-tab]');
  if (b) { history.replaceState(null, '', '/track/'); state.selected = null; drawMarkers(); setTab(b.dataset.tab); }
});

/* ---------- pub page ---------- */
let lastListTab = 'pubs';
let listScroll = 0;
async function openPub(id, { push = true } = {}) {
  const p = state.byId.get(id);
  if (!p) return;
  if (state.tab !== 'pub') { lastListTab = state.tab === 'map' ? 'pubs' : state.tab; listScroll = window.scrollY; }
  state.selected = id;
  drawMarkers();
  if (push) history.pushState({ id }, '', `/track/?pub=${encodeURIComponent(id)}`);
  document.title = `${p.name} · Craic Track`;
  setTab('pub');
  if (!mobile()) map.setView([p.lat, p.lon], Math.max(map.getZoom(), 15));
  const el = $('p-pub');
  el.scrollTop = 0;
  if (mobile()) window.scrollTo(0, 0);
  el.innerHTML = `${top(p)}<div class="block muted">Loading…</div>`;
  let d;
  try { d = await api(`pubs/${encodeURIComponent(id)}`); }
  catch (err) { el.innerHTML = `${top(p)}<div class="block msg err">${esc(err.message)}</div>`; return; }
  if (state.selected !== id) return;
  renderPub(p, d);
}
function top(p) {
  const links = [
    p.website && `<a href="${esc(p.website)}" target="_blank" rel="noopener">Website ↗</a>`,
    p.phone && `<a href="tel:${esc(p.phone)}">${esc(p.phone)}</a>`,
    `<a href="https://www.openstreetmap.org/?mlat=${p.lat}&mlon=${p.lon}#map=18/${p.lat}/${p.lon}" target="_blank" rel="noopener">Map ↗</a>`,
    `<a href="https://www.google.com/maps/dir/?api=1&destination=${p.lat},${p.lon}" target="_blank" rel="noopener">Directions ↗</a>`,
  ].filter(Boolean).join('');
  return `<div class="top">
    <button class="back" id="back">← Back</button>
    <h2>${esc(p.name)}</h2>
    <div class="addr">${esc(p.address || p.town)}</div>
  </div>
  <div class="block links">${links}</div>`;
}
function renderPub(p, d) {
  const u = state.user;
  const c = d.craic;
  const v = c ?? 0;
  const signin = (what) => (!u
    ? `<div class="signin-note"><a href="/account/?next=${encodeURIComponent(location.pathname + location.search)}">Sign in</a> or <a href="/account/?mode=signup">create an account</a> to ${what}.</div>`
    : !u.verified ? `<div class="signin-note">Confirm your email to ${what}. Check your inbox for a link from noreply@craic.online, or <a href="/account/">resend it</a>.</div>` : '');
  const mine = d.mine || { pint: 7, atmosphere: 7, foodStaff: 7, craic: 7, price: '', comment: '' };

  $('p-pub').innerHTML = `${top(p)}
  <div class="block">
    <div class="pct ${p.benchmark ? 'bench' : ''}">${p.benchmark ? '100%' : d.pct == null ? '–' : d.pct + '%'}</div>
    <div class="muted small">${p.benchmark ? 'Lily\'s, Glenavy: the benchmark every pub is measured against' : d.pct == null ? 'Not rated yet. Be the first!' : `of Lily's · from ${d.ratings} rating${d.ratings === 1 ? '' : 's'}`}</div>
    ${d.avg ? `<div class="bars">${SCORES.map(([k, label]) => `<span>${label}</span><div class="bar"><i style="width:${d.avg[k] * 10}%"></i></div><b>${d.avg[k]}</b>`).join('')}</div>
      ${d.avg.price ? `<p class="small" style="margin-top:10px">Average pint: <b>£${d.avg.price.toFixed(2)}</b></p>` : ''}` : ''}
    ${d.owners.length ? `<p class="small" style="margin:12px 0 0;display:flex;gap:8px;align-items:center">${d.owners.map((o) => avatarHtml(o, 'sm')).join('')}<span>Run by ${d.owners.map((o) => esc(o.name)).join(' & ')}</span><span class="pill green">Verified</span></p>` : ''}
    ${p.source ? `<p class="small muted" style="margin-top:10px">Listed from: ${esc(p.source)}</p>` : ''}
    ${!d.owners.length && !d.myClaim ? `<p class="small muted" style="margin:10px 0 0">Run this pub? <a href="/account/?mode=signup">Claim it</a> to post what's on.</p>` : d.myClaim === 'pending' ? '<p class="small muted" style="margin:10px 0 0">Your claim for this pub is being checked.</p>' : ''}
  </div>

  ${d.note || d.iOwn ? `<div class="block whats-on">
    <h3>What's on</h3>
    ${d.note ? `<p style="white-space:pre-line;margin:0">${esc(d.note.text)}</p><p class="small muted" style="margin:6px 0 0">From the pub · ${new Date(d.note.updatedAt * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })}</p>` : ''}
    ${d.iOwn ? `<form id="note" style="margin-top:10px"><textarea name="text" maxlength="600" placeholder="Trad session Thursday 9pm, all matches shown, quiz Sunday…" style="min-height:80px">${esc(d.note?.text || '')}</textarea>
      <div class="form-actions"><button class="btn green small" type="submit">Update what's on</button><span class="small muted" id="note-out"></span></div></form>` : ''}
  </div>` : ''}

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
      <label for="r-price">What did a pint cost? (£, optional)</label>
      <input id="r-price" name="price" type="number" step="0.01" min="0" max="50" inputmode="decimal" value="${mine.price ?? ''}" placeholder="e.g. 5.80">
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
      <div class="muted small">${[x.where, `${x.pct}% of Lily's`, new Date(x.at * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })].filter(Boolean).map(esc).join(' · ')}</div>
      <div>${esc(x.comment)}</div></div></div>`).join('') : '<p class="muted small">No comments yet.</p>'}
  </div>`;

  $('back').onclick = () => { history.pushState(null, '', '/track/'); state.selected = null; drawMarkers(); document.title = 'Craic Track · Irish pubs, rated against Lily\'s'; setTab(lastListTab); if (mobile()) window.scrollTo(0, listScroll); };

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

  const rate = $('rate');
  if (rate) {
    for (const [k] of SCORES) $(`r-${k}`).addEventListener('input', (e) => { $(`o-${k}`).textContent = e.target.value; });
    rate.addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = Object.fromEntries(new FormData(rate));
      const body = { pint: +f.pint, atmosphere: +f.atmosphere, foodStaff: +f.foodStaff, craic: +f.craic, price: f.price === '' ? null : +f.price, comment: f.comment };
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
    return `<div class="progress"><div class="small"><b>${r.label}</b> <span class="muted">· ${n} of ${all.length}</span></div><div class="bar"><i style="width:${all.length ? (n / all.length) * 100 : 0}%"></i></div></div>`;
  }).join('');
  const prices = d.ratings.map((r) => r.price).filter((x) => x > 0);
  el.innerHTML = `<div class="mine">
    <div class="stats">
      <div class="stat"><b>${beenIds.size}</b><span class="small">pubs visited</span></div>
      <div class="stat"><b>${d.visits.length}</b><span class="small">visits</span></div>
      <div class="stat"><b>${prices.length ? '£' + (prices.reduce((a, b) => a + b, 0) / prices.length).toFixed(2) : '–'}</b><span class="small">avg pint</span></div>
    </div>
    <h3>Progress</h3>${prog}
    <h3>Your rankings</h3>
    ${d.ratings.length ? `<ul class="list">${d.ratings.map((r, i) => { const p = state.byId.get(r.pubId); return p ? `<li tabindex="0" data-id="${esc(p.id)}"><div class="pin">${i + 1}</div><div class="main"><div class="name">${esc(p.name)}</div><div class="sub">${esc(p.town)}</div></div><div class="score">${r.pct}% of Lily's</div></li>` : ''; }).join('')}</ul>` : '<p class="muted small">You haven\'t rated any pubs yet.</p>'}
    <h3 style="margin-top:18px">Recent visits</h3>
    ${d.visits.length ? `<ul class="list">${d.visits.slice(0, 30).map((v) => { const p = state.byId.get(v.pubId); return p ? `<li tabindex="0" data-id="${esc(p.id)}"><div class="pin been">${icon('check')}</div><div class="main"><div class="name">${esc(p.name)}</div><div class="sub">${esc(fmtDay(v.day))}${v.note ? ' · ' + esc(v.note) : ''}</div></div></li>` : ''; }).join('')}</ul>` : '<p class="muted small">No visits logged yet. Open a pub and tap "Log visit".</p>'}
  </div>`;
  for (const ul of el.querySelectorAll('.list')) ul.addEventListener('click', (e) => { const li = e.target.closest('li[data-id]'); if (li) openPub(li.dataset.id); });
}

/* ---------- start ---------- */
async function loadStats() {
  try { state.stats = (await api('pubs')).pubs || {}; } catch { state.stats = {}; }
  drawMarkers();
  renderList();
}
window.addEventListener('popstate', () => {
  const id = new URLSearchParams(location.search).get('pub');
  if (id) openPub(id, { push: false });
  else { state.selected = null; drawMarkers(); setTab(lastListTab); if (mobile()) window.scrollTo(0, listScroll); }
});

(async () => {
  const [pubs, user] = await Promise.all([fetch('/track/pubs.json').then((r) => r.json()), me()]);
  state.pubs = pubs;
  state.user = user;
  for (const p of pubs) state.byId.set(p.id, p);
  await loadStats();
  fitRegion();
  const id = new URLSearchParams(location.search).get('pub');
  if (id && state.byId.has(id)) openPub(id, { push: false });
  setInterval(loadStats, 60000); // keep the Craic Bar live
})();
