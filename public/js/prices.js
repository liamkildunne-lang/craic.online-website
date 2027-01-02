// The pint price league: average, cheapest and dearest pints by area and town, from people's price reports.
import { api, esc } from '/js/common.js';
import { loadPubList } from '/js/pubs.js';
import { money } from '/js/currency.js';
import { loadAreas } from '/js/areas.js?v=3';
import { shareHtml, wireShare } from '/js/share.js';

const $ = (id) => document.getElementById(id);
const el = $('league');
const params = new URLSearchParams(location.search);
let pubs = null;
let areasOf = null;
let drink = params.get('drink') || '';
let area = params.get('area') || '';

const avg = (xs) => xs.reduce((a, b) => a + b, 0) / xs.length;

async function load() {
  if (!pubs) {
    const list = (await loadPubList()).pubs;
    areasOf = await loadAreas(list);
    pubs = new Map(list.map((p) => [p.id, p]));
    area = areasOf.get(area)?.key || area; // older links
  }
  const d = await api(`league${drink ? '?drink=' + encodeURIComponent(drink) : ''}`);
  drink = d.drink;
  render(d);
}

function render(d) {
  const rows = d.pubs.map((r) => ({ ...r, pub: pubs.get(r.pubId) })).filter((r) => r.pub);
  if (!d.drinks.length || !rows.length) {
    el.innerHTML = `${pickers(d, [])}<div class="card pp-block"><p><b>No prices for ${esc(drink)} yet.</b></p><p class="muted">Be the first: open a pub in <a href="/track/">Craic Track</a> and say what your pint cost.</p></div>`;
    wire();
    return;
  }
  // areas with prices, most reports first
  const byArea = new Map();
  for (const r of rows) { const k = areasOf.of(r.pub); (byArea.get(k) || byArea.set(k, []).get(k)).push(r); }
  const areas = [...byArea.entries()].sort((a, b) => b[1].length - a[1].length);
  if (!byArea.has(area)) area = areas[0][0];
  const here = byArea.get(area);
  const p0 = here[0].pub;
  const towns = new Map();
  for (const r of here) { const t = r.pub.town || 'Elsewhere'; (towns.get(t) || towns.set(t, []).get(t)).push(r.price); }
  const townRows = [...towns.entries()].map(([t, xs]) => [t, avg(xs), xs.length]).sort((a, b) => a[1] - b[1]);
  const li = (r, i) => `<li><b class="rank">${i + 1}</b><div style="flex:1"><a href="/track/?pub=${encodeURIComponent(r.pubId)}"><b>${esc(r.pub.name)}</b></a><div class="muted small">${[r.pub.town, r.n > 1 && `${r.n} reports`].filter(Boolean).map(esc).join(' · ')}</div></div><b>${money(r.price, r.pub)}</b></li>`;
  el.innerHTML = `${pickers(d, areas)}
    <section class="tiles pp-tiles">
      <div class="tile"><b>${money(avg(here.map((r) => r.price)), p0)}</b><span>average ${esc(drink)}</span></div>
      <div class="tile"><b>${money(here[0].price, p0)}</b><span>cheapest</span></div>
      <div class="tile"><b>${money(here[here.length - 1].price, p0)}</b><span>dearest</span></div>
      <div class="tile"><b>${here.length}</b><span>${here.length === 1 ? 'pub' : 'pubs'} with prices</span></div>
    </section>
    <section class="card pp-block"><h2>Cheapest pints</h2><ul class="pp-list">${here.slice(0, 10).map(li).join('')}</ul></section>
    ${here.length > 10 ? `<section class="card pp-block"><h2>Dearest pints</h2><ul class="pp-list">${here.slice(-5).reverse().map((r, i) => li(r, here.length - 1 - i)).join('')}</ul></section>` : ''}
    ${townRows.length > 1 ? `<section class="card pp-block"><h2>By town</h2><ul class="pp-list">${townRows.map(([t, a, n]) => `<li><div style="flex:1"><b>${esc(t)}</b><div class="muted small">${n === 1 ? '1 pub' : n + ' pubs'}</div></div><b>${money(a, p0)}</b></li>`).join('')}</ul></section>` : ''}
    ${areas.length > 1 ? `<section class="card pp-block"><h2>Every area</h2><ul class="pp-list">${areas.map(([k, rs]) => `<li><div style="flex:1"><button class="linkish" data-area="${esc(k)}"><b>${esc(areasOf.label(k))}</b></button><div class="muted small">${rs.length === 1 ? '1 pub' : rs.length + ' pubs'}</div></div><b>${money(avg(rs.map((r) => r.price)), rs[0].pub)}</b></li>`).join('')}</ul></section>` : ''}
    ${shareHtml(`${location.origin}/prices/?drink=${encodeURIComponent(drink)}&area=${encodeURIComponent(area)}`, `What a pint of ${drink} costs in ${areasOf.label(area)}`)}`;
  wire();
  wireShare(el);
}

function pickers(d, areas) {
  return `<div class="filter-row" style="display:flex;gap:8px;flex-wrap:wrap;margin:16px 0">
    <select id="drink" aria-label="Drink" style="flex:1;min-width:160px">${(d.drinks.some((x) => x.drink === drink) ? d.drinks : [{ drink, pubs: 0 }, ...d.drinks]).map((x) => `<option${x.drink === drink ? ' selected' : ''}>${esc(x.drink)}</option>`).join('')}</select>
    ${areas.length ? `<select id="area" aria-label="Area" style="flex:2;min-width:200px">${areas.map(([k, rs]) => `<option value="${esc(k)}"${k === area ? ' selected' : ''}>${esc(areasOf.label(k))} (${rs.length})</option>`).join('')}</select>` : ''}
  </div>`;
}

function wire() {
  const go = () => { history.replaceState(null, '', `/prices/?drink=${encodeURIComponent(drink)}${area ? '&area=' + encodeURIComponent(area) : ''}`); load().catch(fail); };
  $('drink').onchange = (e) => { drink = e.target.value; go(); };
  if ($('area')) $('area').onchange = (e) => { area = e.target.value; go(); };
  for (const b of el.querySelectorAll('[data-area]')) b.onclick = () => { area = b.dataset.area; go(); scrollTo(0, 0); };
}
const fail = (err) => { el.innerHTML = `<p class="msg err">${esc(err.message)}</p>`; };
load().catch(fail);
