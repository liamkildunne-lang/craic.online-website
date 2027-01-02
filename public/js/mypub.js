// "Your pub": how an approved owner's pub is doing on Craic Track.
import { api, me, esc } from '/js/common.js';
import { loadCountries, money as moneyFor } from '/js/currency.js';

const AREA = {
  manchester: 'Greater Manchester', antrim: 'Co. Antrim', ni: 'Northern Ireland', dublin: 'Dublin', leinster: 'Leinster',
  munster: 'Munster', connacht: 'Connacht', ulster: 'Donegal, Cavan & Monaghan', london: 'London', northwest: 'North West England',
  yorkshire: 'Yorkshire', northeast: 'North East England', westmids: 'West Midlands', eastmids: 'East Midlands', east: 'East of England',
  southeast: 'South East England', southwest: 'South West England', wales: 'Wales', scotland: 'Scotland',
};
const $ = (id) => document.getElementById(id);
const gate = $('gate');
const dash = $('dash');
const params = new URLSearchParams(location.search);
const day = (t) => new Date(t * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
const short = (d) => new Date(d + 'T12:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
const monthName = (m) => new Date(m + '-15T12:00').toLocaleDateString('en-GB', { month: 'short' });

/** Change against the 30 days before, in words. */
function trend(now, before) {
  if (!before && !now) return '';
  if (!before) return '<span class="up">new this month</span>';
  const pct = Math.round((now - before) / before * 100);
  if (pct === 0) return '<span class="muted">same as the 30 days before</span>';
  return `<span class="${pct > 0 ? 'up' : 'down'}">${pct > 0 ? 'up' : 'down'} ${Math.abs(pct)}%</span> <span class="muted">on the 30 days before</span>`;
}

/** A simple bar chart: one series, bars anchored to the baseline, a tooltip on hover or tap. */
function bars(items, { label, tip, max: fixedMax, every = 1 }) {
  const max = fixedMax || Math.max(1, ...items.map((i) => i.v || 0));
  return `<div class="bars" role="img" aria-label="${esc(label)}">${items.map((i, k) => `
    <div class="bar-col" tabindex="0" data-tip="${esc(tip(i))}">
      <div class="bar-track"><i style="height:${i.v ? Math.max(3, i.v / max * 100) : 0}%"></i></div>
      <span class="bar-x">${k % every === 0 ? esc(i.x) : ''}</span>
    </div>`).join('')}</div>`;
}

function render(d) {
  const p = d.pub;
  const s = d.score;
  const money = (n) => moneyFor(n, p);
  const where = [...new Set([p.town, AREA[p.region]].filter(Boolean))].join(', ');
  const switcher = d.pubs.length > 1
    ? `<select id="pick" aria-label="Which pub">${d.pubs.map((x) => `<option value="${esc(x.id)}"${x.id === p.id ? ' selected' : ''}>${esc(x.name)}</option>`).join('')}</select>` : '';
  const l = d.last30;
  const cats = s ? [['Pint', s.pint], ['Atmosphere', s.atmosphere], ['Food & staff', s.foodStaff], ['Craic', s.craic]] : [];
  const lowest = cats.length ? cats.reduce((a, b) => (b[1] < a[1] ? b : a)) : null;
  const busiest = d.nights.filter((n) => n.reports).sort((a, b) => b.avg - a.avg || b.reports - a.reports)[0];

  dash.innerHTML = `
    <div class="mypub-head">
      <div>
        <p class="eyebrow">Your pub</p>
        <h1>${esc(p.name)}</h1>
        <p class="muted" style="margin:0">${esc(where)}</p>
      </div>
      <div class="row-actions">${switcher}<a class="btn green small" href="/track/?pub=${encodeURIComponent(p.id)}">Open in Craic Track</a></div>
    </div>

    <section class="card" id="site-box"><h2>Your website</h2><p class="muted small">Loading…</p></section>

    <section class="card" id="food-box">
      <h2>Do you serve food?</h2>
      <p class="small muted" style="margin-top:0">People can look for pubs that do food on Craic Track, and it shows on your pub's page.</p>
      <form id="food-form">
        <label class="check"><input type="radio" name="serves" value="1"${d.food?.serves ? ' checked' : ''}> Yes, we serve food</label>
        <label class="check"><input type="radio" name="serves" value="0"${d.food && !d.food.serves ? ' checked' : ''}> No food</label>
        <label for="food-note">Food times or what's on the menu (optional)</label>
        <input id="food-note" name="note" maxlength="120" value="${esc(d.food?.note || '')}" placeholder="e.g. Kitchen open 12 to 9, roasts on Sunday">
        <div class="form-actions"><button class="btn green small" type="submit">Save</button><span class="small" id="food-out" role="status"></span></div>
      </form>
    </section>

    <section class="tiles">
      <div class="tile"><span class="tile-k">Craic Track score</span><b>${s ? s.pct + '%' : '–'}</b>
        <span class="small muted">${s ? `from ${s.ratings} rating${s.ratings === 1 ? '' : 's'}` : 'No ratings yet'}</span></div>
      <div class="tile"><span class="tile-k">In ${esc(AREA[p.region] || 'your area')}</span><b>${s && s.rank ? '#' + s.rank : '–'}</b>
        <span class="small muted">${s && s.rank ? `of ${s.rankOf} rated pubs · area average ${s.areaAvg}%` : 'Ranked once you have a rating'}</span></div>
      <div class="tile"><span class="tile-k">People who looked at your pub</span><b>${l.views}</b>
        <span class="small">last 30 days · ${trend(l.views, l.viewsBefore)}</span></div>
      <div class="tile"><span class="tile-k">Visits logged</span><b>${l.visits}</b>
        <span class="small muted">last 30 days, by ${l.visitors} ${l.visitors === 1 ? 'person' : 'people'} · ${d.allTime.visits} all time</span></div>
    </section>

    <section class="card">
      <h2>People looking at your pub</h2>
      <p class="small muted" style="margin-top:0">How many people opened your pub in Craic Track each day, counted once per person per day.</p>
      ${bars(d.views.map((v) => ({ x: short(v.day), v: v.n, day: v.day })), { label: 'Views per day, last 30 days', every: 5,
        tip: (i) => `${short(i.day)}: ${i.v} ${i.v === 1 ? 'person' : 'people'}` })}
    </section>

    <div class="two-col">
      <section class="card">
        <h2>Scores</h2>
        ${s ? `<div class="scorebars">${cats.map(([k, v]) => `
          <div class="sb"><span>${k}</span><div class="sb-track"><i style="width:${v * 10}%"></i></div><b>${v.toFixed(1)}</b></div>`).join('')}</div>
          <p class="small" style="margin-bottom:0">${lowest && lowest[1] < 8 ? `People rate you lowest on <b>${lowest[0].toLowerCase()}</b>. That's the quickest way to climb the table.` : 'Strong all round.'}</p>`
          : '<p class="muted">Nobody has rated your pub yet. Ask regulars to rate you in Craic Track: it\'s free, and the best pubs rise to the top of the map.</p>'}
      </section>
      <section class="card">
        <h2>Ratings by month</h2>
        ${bars(d.months.map((m) => ({ x: monthName(m.month), v: m.n, pct: m.pct, month: m.month })), { label: 'Ratings per month, last 12 months', every: 2,
          tip: (i) => `${monthName(i.month)}: ${i.v} rating${i.v === 1 ? '' : 's'}${i.pct != null ? `, average ${i.pct}%` : ''}` })}
        <p class="small muted" style="margin-bottom:0">${l.ratings} new in the last 30 days · ${trend(l.ratings, l.ratingsBefore)}</p>
      </section>
    </div>

    <div class="two-col">
      <section class="card">
        <h2>Craic by night</h2>
        <p class="small muted" style="margin-top:0">Average craic people reported from the bar, by night of the week (last 6 months, out of 5).</p>
        ${d.nights.some((n) => n.reports) ? bars(d.nights.map((n) => ({ x: n.day, v: n.avg || 0, n: n.reports })), { label: 'Average craic by night', max: 5,
          tip: (i) => `${i.x}: ${i.n ? `${i.v} out of 5 from ${i.n} report${i.n === 1 ? '' : 's'}` : 'no reports'}` })
          + (busiest ? `<p class="small" style="margin-bottom:0">Best night: <b>${busiest.day}</b>.</p>` : '')
          : '<p class="muted">No craic reports yet. People tap the Craic Bar in Craic Track when they\'re in.</p>'}
      </section>
      <section class="card">
        <h2>What people paid</h2>
        ${d.prices.length ? `<table class="admin-table"><thead><tr><th>Drink</th><th>Average</th><th>Reports</th></tr></thead><tbody>
          ${d.prices.map((r) => `<tr><td>${esc(r.drink)}</td><td>${money(r.price)}</td><td>${r.n}</td></tr>`).join('')}</tbody></table>
          <p class="small muted" style="margin-bottom:0">Wrong? Add the right price from your pub's page in Craic Track.</p>`
          : '<p class="muted">No prices reported yet.</p>'}
      </section>
    </div>

    <section class="card">
      <h2>Reviews</h2>
      ${d.reviews.length ? d.reviews.map((r, i) => `<div class="review${i >= 8 ? ' hidden more-review' : ''}">
        <div class="review-top"><b>${esc(r.name)}</b>${r.where ? ` <span class="muted small">${esc(r.where)}</span>` : ''}<span class="pill ${r.pct >= 75 ? 'green' : r.pct >= 50 ? 'gold' : 'grey'}">${r.pct}%</span><span class="small muted">${day(r.at)}</span></div>
        <div class="small muted">Pint ${r.pint} · Atmosphere ${r.atmosphere} · Food & staff ${r.foodStaff} · Craic ${r.craic}${r.price ? ` · paid ${money(r.price)}` : ''}</div>
        ${r.comment ? `<p>${esc(r.comment)}</p>` : ''}</div>`).join('') + (d.reviews.length > 8 ? '<button class="btn ghost small" id="more-reviews" type="button" style="margin-top:10px">Show older reviews</button>' : '') : '<p class="muted">No reviews yet.</p>'}
    </section>

    <section class="card">
      <h2>Get more people in</h2>
      <ul class="tips">
        <li>${d.allTime.upcoming ? `You've ${d.allTime.upcoming} thing${d.allTime.upcoming === 1 ? '' : 's'} coming up listed.` : 'You\'ve nothing coming up listed.'} Gigs, sessions, quizzes and matches show on the Live music and What's on lists. <a href="/track/?pub=${encodeURIComponent(p.id)}">Add what's on</a></li>
        <li>${d.allTime.photos ? `${d.allTime.photos} photo${d.allTime.photos === 1 ? '' : 's'} so far.` : 'No photos yet.'} A good main photo makes your pin stand out. <a href="/track/?pub=${encodeURIComponent(p.id)}">Add photos</a></li>
        <li>Put up a notice for regulars: trad nights, food times, matches shown. It shows at the top of your pub's page.</li>
      </ul>
    </section>`;

  $('more-reviews')?.addEventListener('click', (e) => { document.querySelectorAll('.more-review').forEach((r) => r.classList.remove('hidden')); e.target.remove(); });
  siteBox(p);
  $('food-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target.elements;
    if (!f.serves.value) { $('food-out').textContent = 'Pick yes or no first.'; return; }
    try { await api(`pubs/${encodeURIComponent(p.id)}/food`, { method: 'POST', body: { serves: f.serves.value === '1', note: f.note.value } }); $('food-out').textContent = 'Saved.'; }
    catch (err) { $('food-out').textContent = err.message; }
  });
  $('pick')?.addEventListener('change', (e) => { location.search = '?id=' + encodeURIComponent(e.target.value); });
}

/** The pub's website at craic.online/{name}: see it, change it, pay for it, or ask for one. */
async function siteBox(p) {
  const box = $('site-box');
  let d;
  try { d = await api(`sites?pub=${encodeURIComponent(p.id)}`); } catch (err) { box.innerHTML = `<h2>Your website</h2><p class="msg err">${esc(err.message)}</p>`; return; }
  const s = d.site;
  if (!s) {
    box.innerHTML = `<h2>Get a website for ${esc(p.name)}</h2>
      <p>We'll make ${esc(p.name)} its own website at <b>craic.online/${esc(p.name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, ''))}</b> for £${d.price} a month. It shows your opening hours, photos, menu and booking links, and keeps what's on, weekly nights and the match up to date from Craic Track by itself. Cancel whenever you like.</p>
      <button class="btn green" type="button" id="site-ask">I'd like a website</button> <span class="small muted" id="site-ask-msg"></span>`;
    $('site-ask').onclick = async (e) => {
      e.target.disabled = true;
      try { await api('sites/request', { method: 'POST', body: { pubId: p.id } }); $('site-ask-msg').textContent = 'Thanks. We\'ll be in touch by email to set it up.'; }
      catch (err) { $('site-ask-msg').textContent = err.message; e.target.disabled = false; }
    };
    return;
  }
  const active = s.hasBilling && ['active', 'trialing', 'past_due', 'unpaid', 'incomplete'].includes(s.subStatus);
  const pay = s.free ? '<span class="pill green">Free</span>'
    : active ? (['past_due', 'unpaid'].includes(s.subStatus) ? '<span class="pill gold">Payment failed</span> Check the card, or the website goes offline.' : `<span class="pill green">Paid</span>${s.paidUntil ? ` Next payment ${day(s.paidUntil)}.` : ''}`)
      : `<span class="pill gold">Not paid yet</span> £${d.price} a month.`;
  box.innerHTML = `<h2>Your website</h2>
    <p><a href="${esc(s.url)}"><b>${esc(s.url.replace(/^https?:\/\//, ''))}</b></a> ${s.visible ? '<span class="pill green">Live</span>' : s.status !== 'live' ? '<span class="pill grey">Being made</span>' : '<span class="pill gold">Not on show</span>'}</p>
    <p class="small">${pay}</p>
    <div class="site-bill">
      <a class="btn green small" href="/site-editor/?id=${s.id}">Change the website</a>
      ${s.free ? '' : active ? `<a class="btn small" href="/pay/?s=${s.id}">Change card or cancel</a>` : d.payments ? `<a class="btn small" href="/pay/?s=${s.id}">Pay by card</a>` : ''}
    </div>`;
}

// Tooltips for the bar charts (hover with a mouse, tap or tab on a phone or keyboard).
let tipEl = null;
function showTip(col) {
  tipEl ??= Object.assign(document.createElement('div'), { className: 'bar-tip', role: 'status' });
  document.body.append(tipEl);
  tipEl.textContent = col.dataset.tip;
  const r = col.getBoundingClientRect();
  tipEl.style.left = (window.scrollX + r.left + r.width / 2) + 'px';
  tipEl.style.top = (window.scrollY + r.top - 6) + 'px';
}
const hideTip = () => tipEl?.remove();
for (const ev of ['mouseover', 'focusin']) document.addEventListener(ev, (e) => { const c = e.target.closest?.('.bar-col'); if (c) showTip(c); });
document.addEventListener('mouseout', (e) => { if (e.target.closest?.('.bar-col')) hideTip(); });
document.addEventListener('focusout', hideTip);

const countries = await loadCountries();
for (const c of countries) AREA[c.key] = c.label;
const u = await me();
if (!u) {
  gate.innerHTML = '<div class="card auth"><h1>Your pub</h1><p>Sign in to see how your pub is doing on Craic Track.</p><a class="btn green" href="/account/?next=/my-pub/">Sign in</a></div>';
} else {
  try {
    const id = params.get('id');
    const d = await api('mypub' + (id ? '/' + encodeURIComponent(id) : ''));
    if (!d.pub) {
      gate.innerHTML = `<div class="card auth"><h1>Your pub</h1><p>Once you've claimed your pub and we've checked it, you'll see how it's doing here: your score, where you rank in your area, reviews, and how many people looked at it.</p><a class="btn green" href="/account/">Claim your pub</a></div>`;
    } else {
      gate.remove();
      dash.classList.remove('hidden');
      render(d);
    }
  } catch (err) {
    gate.innerHTML = `<div class="card auth"><p>${esc(err.message)}</p><a href="/account/">Back to your account</a></div>`;
  }
}
