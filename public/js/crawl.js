// Pub crawls: pick the Irish pubs, put them in the shortest walking order, save, and share the link.
// /crawl/ plans a new one, /crawl/?start={pubId} starts from a pub, /crawl/?c={code} shows a saved one.
import { api, me, esc } from '/js/common.js';

const $ = (id) => document.getElementById(id);
const el = $('crawl');
const more = $('crawl-more');
const params = new URLSearchParams(location.search);
const WALK_KMH = 4.5;
const NEAR_KM = 2; // "add the nearest" only suggests pubs within a walk
const MAX = 15;

let pubs = [];
let byId = new Map();
let user = null;
let crawl = { code: null, name: '', day: '', pubs: [], mine: true, by: null, link: null };
let editing = true;
let q = '';

function km(a, b) {
  const R = 6371, r = Math.PI / 180;
  const dLat = (b.lat - a.lat) * r, dLon = (b.lon - a.lon) * r;
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(a.lat * r) * Math.cos(b.lat * r) * Math.sin(dLon / 2) ** 2;
  return 2 * R * Math.asin(Math.sqrt(h)) * 1.25; // streets aren't straight lines
}
const walk = (k) => (k < 1 ? `${Math.round(k * 1000 / 10) * 10} m` : `${k.toFixed(1)} km`) + `, ${Math.max(1, Math.round((k / WALK_KMH) * 60))} min walk`;
const stops = () => crawl.pubs.map((id) => byId.get(id)).filter(Boolean);
const dayLabel = (d) => new Date(d + 'T12:00').toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

/* ---------- map ---------- */
const map = L.map('crawl-map', { scrollWheelZoom: false }).setView([53.35, -6.26], 13);
L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors' }).addTo(map);
const layer = L.layerGroup().addTo(map);
function drawMap() {
  layer.clearLayers();
  const s = stops();
  $('crawl-map').classList.toggle('hidden', !s.length);
  if (!s.length) return;
  s.forEach((p, i) => L.marker([p.lat, p.lon], { title: p.name, icon: L.divIcon({ className: '', html: `<div class="crawl-pin">${i + 1}</div>`, iconSize: [28, 28], iconAnchor: [14, 14] }) }).addTo(layer));
  if (s.length > 1) L.polyline(s.map((p) => [p.lat, p.lon]), { color: '#0b3d2e', weight: 4, opacity: 0.7, dashArray: '6 8' }).addTo(layer);
  map.invalidateSize();
  if (s.length === 1) map.setView([s[0].lat, s[0].lon], 16);
  else map.fitBounds(s.map((p) => [p.lat, p.lon]), { padding: [30, 30], maxZoom: 17 });
}

/* ---------- planning ---------- */
function nearest(from, n = 1) {
  const taken = new Set(crawl.pubs);
  return pubs.filter((p) => !taken.has(p.id)).map((p) => [p, km(from, p)]).filter(([, k]) => k <= NEAR_KM).sort((a, b) => a[1] - b[1]).slice(0, n).map(([p]) => p);
}
/** Keeps the first pub and visits the nearest unvisited one each time: a short walk, not always the shortest. */
function shortest() {
  const s = stops();
  if (s.length < 3) return;
  const out = [s[0]];
  const left = s.slice(1);
  while (left.length) {
    const last = out[out.length - 1];
    left.sort((a, b) => km(last, a) - km(last, b));
    out.push(left.shift());
  }
  crawl.pubs = out.map((p) => p.id);
}
function directions() {
  const s = stops();
  if (s.length < 2) return '';
  const ll = (p) => `${p.lat},${p.lon}`;
  const way = s.slice(1, -1).map(ll).join('|');
  return `https://www.google.com/maps/dir/?api=1&travelmode=walking&origin=${ll(s[0])}&destination=${ll(s[s.length - 1])}${way ? '&waypoints=' + encodeURIComponent(way) : ''}`;
}

function render() {
  const s = stops();
  const legs = s.slice(1).map((p, i) => km(s[i], p));
  const total = legs.reduce((a, b) => a + b, 0);
  const canEdit = editing && crawl.mine;
  const results = canEdit && q.trim().length >= 2 ? search(q) : [];
  el.innerHTML = `
    ${canEdit ? `<h1>${crawl.code ? 'Change your crawl' : 'Plan a pub crawl'}</h1>
      <p class="muted">Pick the Irish pubs, put them in walking order and share the link with your crowd. Paddy's Day sorted.</p>
      <div class="crawl-meta"><input id="cname" maxlength="60" placeholder="Name it, e.g. Paddy's Day crawl" value="${esc(crawl.name)}" aria-label="Name of the crawl">
      <input id="cday" type="date" value="${esc(crawl.day || '')}" aria-label="Date (optional)"></div>`
    : `<h1>${esc(crawl.name)}</h1>
      <p class="muted">${[crawl.day && dayLabel(crawl.day), crawl.by && `Planned by ${esc(crawl.by.name)}`, `${s.length} pubs`, legs.length && `about ${walk(total)} in all`].filter(Boolean).join(' · ')}</p>`}

    <section class="card pp-block">
      ${s.length ? `<ol class="crawl-stops">${s.map((p, i) => `
        ${i ? `<li class="leg">${walk(legs[i - 1])}</li>` : ''}
        <li class="stop"><span class="crawl-pin">${i + 1}</span><div class="fr-name"><a href="/track/?pub=${encodeURIComponent(p.id)}"><b>${esc(p.name)}</b></a><div class="muted small">${esc(p.address || p.town || '')}</div></div>
        ${canEdit ? `<span class="crawl-tools"><button class="linkish" data-up="${i}" ${i ? '' : 'disabled'} aria-label="Move up">↑</button><button class="linkish" data-down="${i}" ${i < s.length - 1 ? '' : 'disabled'} aria-label="Move down">↓</button><button class="linkish" data-rm="${i}" aria-label="Take off">×</button></span>` : ''}</li>`).join('')}</ol>`
        : '<p class="muted">No pubs yet. Search for the first one below.</p>'}
      ${legs.length ? `<p class="small" style="margin:12px 0 0"><b>About ${walk(total)}</b> between the pubs. ${directions() ? `<a href="${esc(directions())}" target="_blank" rel="noopener">Walking directions ↗</a>` : ''}</p>` : ''}
      ${canEdit ? `
        <div class="form-actions" style="margin-top:12px">
          ${s.length ? `<button class="btn small ghost-dark" id="add-near" ${s.length >= MAX ? 'disabled' : ''}>Add the nearest pub</button>` : ''}
          ${s.length > 2 ? '<button class="btn small ghost-dark" id="reorder">Shortest walk order</button>' : ''}
        </div>
        <label for="cq" class="small" style="display:block;margin-top:14px"><b>Add a pub</b></label>
        <input id="cq" type="search" placeholder="Search Irish pubs or towns" value="${esc(q)}" autocomplete="off" ${s.length >= MAX ? 'disabled' : ''}>
        ${results.length ? `<ul class="fr-list crawl-results">${results.map(([p, k]) => `<li><div class="fr-name"><b>${esc(p.name)}</b><div class="muted small">${esc(p.town || p.address || '')}${k != null ? ` · ${walk(k)} from the last pub` : ''}</div></div><button class="btn small" data-add="${esc(p.id)}">Add</button></li>`).join('')}</ul>` : q.trim().length >= 2 ? '<p class="small muted">No Irish pubs match that.</p>' : ''}
        <div class="form-actions" style="margin-top:16px">
          ${user ? `<button class="btn green" id="save" ${s.length < 2 ? 'disabled' : ''}>${crawl.code ? 'Save changes' : 'Save and get the link'}</button>${crawl.code ? '<button class="btn small" id="cancel">Cancel</button>' : ''}`
            : `<a class="btn green" href="/account/?next=${encodeURIComponent('/crawl/' + location.search)}">Sign in to save and share it</a>`}
          <span class="small" id="out"></span>
        </div>`
      : `<div class="form-actions" style="margin-top:14px">
          <button class="btn green" id="share">Share the crawl</button>
          ${crawl.mine ? '<button class="btn small" id="edit">Change it</button><button class="btn small ghost-dark" id="del">Delete</button>' : '<a class="btn small" href="/crawl/">Plan your own</a>'}
        </div>
        <div class="fr-link"><input id="link" readonly value="${esc(crawl.link || location.href)}" aria-label="Link to this crawl"></div>`}
    </section>`;
  drawMap();
  wire();
}

function search(text) {
  const words = text.toLowerCase().split(/\s+/).filter(Boolean);
  const taken = new Set(crawl.pubs);
  const last = stops().at(-1);
  let list = pubs.filter((p) => !taken.has(p.id) && words.every((w) => `${p.name} ${p.town} ${p.address}`.toLowerCase().includes(w)));
  list = list.map((p) => [p, last ? km(last, p) : null]);
  if (last) list.sort((a, b) => a[1] - b[1]);
  return list.slice(0, 12);
}

function wire() {
  const out = $('out');
  const say = (t, ok = false) => { if (out) { out.textContent = t; out.className = 'small msg ' + (ok ? 'ok' : 'err'); } };
  $('cname')?.addEventListener('input', (e) => { crawl.name = e.target.value; });
  $('cday')?.addEventListener('change', (e) => { crawl.day = e.target.value; });
  const cq = $('cq');
  if (cq) {
    cq.oninput = (e) => {
      q = e.target.value;
      const at = e.target.selectionStart;
      render();
      const n = $('cq'); n.focus(); n.setSelectionRange(at, at);
    };
  }
  el.onclick = async (e) => {
    const t = e.target.closest('button');
    if (!t) return;
    const move = (i, j) => { const a = crawl.pubs; [a[i], a[j]] = [a[j], a[i]]; render(); };
    if (t.dataset.add) { if (crawl.pubs.length < MAX) crawl.pubs.push(t.dataset.add); q = ''; render(); return; }
    if (t.dataset.up) return move(+t.dataset.up, +t.dataset.up - 1);
    if (t.dataset.down) return move(+t.dataset.down, +t.dataset.down + 1);
    if (t.dataset.rm) { crawl.pubs.splice(+t.dataset.rm, 1); render(); return; }
    if (t.id === 'add-near') {
      const n = nearest(stops().at(-1))[0];
      if (n) { crawl.pubs.push(n.id); render(); } else alert(`No other Irish pubs on the list within about ${NEAR_KM} km. Search for one instead.`);
      return;
    }
    if (t.id === 'reorder') { shortest(); render(); return; }
    if (t.id === 'edit') { editing = true; render(); return; }
    if (t.id === 'cancel') { editing = false; await open(crawl.code); return; }
    if (t.id === 'del') {
      if (!confirm('Delete this crawl? The link will stop working.')) return;
      try { await api(`crawls/${crawl.code}`, { method: 'DELETE' }); location.href = '/crawl/'; } catch (err) { alert(err.message); }
      return;
    }
    if (t.id === 'share') {
      const link = crawl.link || location.href;
      if (navigator.share) { navigator.share({ title: crawl.name, text: `${crawl.name}: a pub crawl on Craic Track`, url: link }).catch(() => {}); return; }
      try { await navigator.clipboard.writeText(link); t.textContent = 'Link copied'; } catch { $('link').select(); }
      return;
    }
    if (t.id === 'save') {
      t.disabled = true;
      try {
        const body = { name: crawl.name || "Pub crawl", day: crawl.day || '', pubs: crawl.pubs };
        const r = await api(crawl.code ? `crawls/${crawl.code}` : 'crawls', { method: 'POST', body });
        crawl = r.crawl;
        editing = false;
        history.replaceState(null, '', `/crawl/?c=${crawl.code}`);
        render();
        renderMine();
      } catch (err) { say(err.message); t.disabled = false; }
    }
  };
}

async function open(code) {
  try { crawl = (await api(`crawls/${encodeURIComponent(code)}`)).crawl; editing = false; render(); }
  catch (err) { el.innerHTML = `<div class="card pp-block"><p class="msg err">${esc(err.message)}</p><p><a href="/crawl/">Plan a new crawl</a></p></div>`; }
}

async function renderMine() {
  if (!user) { more.innerHTML = ''; return; }
  let list = [];
  try { list = (await api('crawls')).crawls; } catch { return; }
  list = list.filter((c) => c.code !== crawl.code);
  more.innerHTML = list.length ? `<section class="card pp-block" style="margin-top:16px"><h2>Your crawls</h2><ul class="fr-list">${list.map((c) => `<li><div class="fr-name"><a href="/crawl/?c=${esc(c.code)}"><b>${esc(c.name)}</b></a><div class="muted small">${[c.day && dayLabel(c.day), `${c.pubs.length} pubs`].filter(Boolean).join(' · ')}</div></div></li>`).join('')}</ul></section>` : '';
}

(async () => {
  [pubs, user] = await Promise.all([fetch('/track/pubs.json').then((r) => r.json()), me()]);
  byId = new Map(pubs.map((p) => [p.id, p]));
  const code = params.get('c');
  if (code) await open(code);
  else {
    const start = byId.get(params.get('start') || '');
    if (start) {
      // a starting pub and the three nearest, in walking order
      crawl.pubs = [start.id];
      for (let i = 0; i < 3; i++) { const n = nearest(stops().at(-1))[0]; if (n) crawl.pubs.push(n.id); }
      crawl.name = `Crawl from ${start.name}`.slice(0, 60);
    }
    render();
  }
  renderMine();
})();
