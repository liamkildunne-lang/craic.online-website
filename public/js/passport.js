// The pub passport: stamps for Irish pubs and countries, gigs, and badges. Yours, or a friend's (?u=id).
import { api, me, esc, avatarHtml } from '/js/common.js';
import { wireQrButton } from '/js/friend-qr.js';

const $ = (id) => document.getElementById(id);
const gate = $('gate');
const dash = $('dash');
const uid = new URLSearchParams(location.search).get('u');
const icon = (n) => `<svg class="i" aria-hidden="true"><use href="/img/icons.svg#${n}"/></svg>`;
const day = (d) => new Date(d + 'T12:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
const monthYear = (d) => new Date(d + 'T12:00').toLocaleDateString('en-GB', { month: 'short', year: 'numeric' });
const plural = (n, one, many = one + 's') => `${n} ${n === 1 ? one : many}`;
// A badge's picture: one of the site's icons, by what it's for.
const BADGE_ICON = {
  first: 'pint', regular: 'pint', crawler: 'road', centurion: 'trophy', abroad: 'globe', traveller: 'globe', globetrotter: 'globe',
  continents: 'map', provinces: 'pin', critic: 'star', prices: 'plate', reporter: 'spark', ninety: 'spark', photographer: 'camera',
  gig: 'music', frontrow: 'music', superfan: 'trophy', session: 'music', friends: 'user',
};

function gig(g) {
  const where = [g.venue, g.city].filter(Boolean).join(', ');
  const link = g.pubId ? `/track/?pub=${encodeURIComponent(g.pubId)}` : '';
  return `<li><div class="pp-date">${esc(day(g.day))}</div><div><b>${link ? `<a href="${link}">${esc(g.title)}</a>` : esc(g.title)}</b>${where ? `<div class="muted small">${esc(where)}</div>` : ''}</div></li>`;
}

function render(d) {
  const s = d.stats;
  const name = d.mine ? 'Your' : `${esc(d.user.name)}'s`;
  const got = d.badges.filter((b) => b.got);
  dash.innerHTML = `
    <section class="pp-head">
      ${avatarHtml(d.user, 'lg')}
      <div>
        <div class="eyebrow">Pub passport</div>
        <h1>${name} passport</h1>
        <p class="muted">On Craic Track since ${esc(monthYear(new Date(d.user.since * 1000).toISOString().slice(0, 10)))}${d.mine ? ' · <a href="/friends/">Friends</a>' : ''}</p>
        ${d.mine ? '<button class="btn small" type="button" id="pp-qr">My QR code</button>' : ''}
      </div>
    </section>

    <section class="tiles pp-tiles">
      <div class="tile"><b>${s.pubs}</b><div class="muted small">Irish ${s.pubs === 1 ? 'pub' : 'pubs'}</div></div>
      <div class="tile"><b>${s.countries}</b><div class="muted small">${s.countries === 1 ? 'country' : 'countries'}</div></div>
      <div class="tile"><b>${s.gigs}</b><div class="muted small">${s.gigs === 1 ? 'gig' : 'gigs'}</div></div>
      <div class="tile"><b>${got.length}<span class="muted small"> of ${d.badges.length}</span></b><div class="muted small">badges</div></div>
    </section>

    <section class="card pp-block">
      <h2>Badges</h2>
      <div class="pp-badges">${d.badges.map((b) => `
        <div class="pp-badge ${b.got ? 'got' : ''}" title="${esc(b.how)}">
          <div class="pp-seal">${icon(BADGE_ICON[b.id] || 'star')}</div>
          <b>${esc(b.name)}</b>
          <span class="muted small">${esc(b.how)}</span>
          ${b.got ? '<span class="small pp-done">Got it</span>' : `<div class="pp-prog" aria-label="${b.have} of ${b.need}"><i style="width:${(b.have / b.need) * 100}%"></i></div><span class="muted small">${b.have} of ${b.need}</span>`}
        </div>`).join('')}</div>
    </section>

    <section class="card pp-block">
      <h2>Countries</h2>
      ${d.countries.length ? `<div class="pp-stamps">${d.countries.map((c) => `
        <div class="pp-stamp"><div class="pp-stamp-name">${esc(c.country)}</div><div class="small">${plural(c.pubs, 'pub')}</div><div class="muted small">since ${esc(monthYear(c.first))}</div></div>`).join('')}</div>`
        : `<p class="muted">${d.mine ? 'Log a visit to an Irish pub and its country gets stamped here.' : 'No stamps yet.'}</p>`}
    </section>

    <section class="card pp-block">
      <h2>Gigs</h2>
      ${d.gigs.upcoming.length ? `<h3>Going to</h3><ul class="pp-list">${d.gigs.upcoming.map(gig).join('')}</ul>` : ''}
      ${d.gigs.went.length ? `<h3>Been to</h3><ul class="pp-list">${d.gigs.went.map(gig).join('')}</ul>` : ''}
      ${!d.gigs.upcoming.length && !d.gigs.went.length ? `<p class="muted">${d.mine ? 'Tap "I\'m going" on a gig in <a href="/live/">Craic Live</a> and it goes in your passport once you\'ve been.' : 'No gigs yet.'}</p>` : ''}
      ${d.gigs.acts.length ? `<p class="small muted">Acts seen: ${d.gigs.acts.map((a) => `${esc(a.act)}${a.times > 1 ? ` (${a.times})` : ''}`).join(', ')}</p>` : ''}
    </section>

    <section class="card pp-block">
      <h2>Pub stamps</h2>
      ${d.stamps.length ? `<ul class="pp-list">${d.stamps.map((p) => `
        <li><div class="pp-date">${esc(day(p.first))}</div><div><b><a href="/track/?pub=${encodeURIComponent(p.pubId)}">${esc(p.name)}</a></b>
        <div class="muted small">${esc([p.town, p.country].filter(Boolean).join(', '))}${p.visits > 1 ? ` · ${p.visits} visits` : ''}</div></div></li>`).join('')}</ul>`
        : `<p class="muted">${d.mine ? 'No stamps yet. Tap "I\'ve been here" on a pub in <a href="/track/">Craic Track</a>.' : 'No stamps yet.'}</p>`}
    </section>`;
  if ($('pp-qr')) wireQrButton($('pp-qr'), () => d.user);
  gate.classList.add('hidden');
  dash.classList.remove('hidden');
  document.title = `${d.mine ? 'Your' : d.user.name + "'s"} pub passport · Craic Online`;
}

(async () => {
  const u = await me();
  if (!u) {
    gate.innerHTML = '<div class="card"><h1>Pub passport</h1><p>Every Irish pub you visit and every gig you go to gets stamped in your passport, with badges along the way.</p><p><a class="btn green" href="/account/?next=/passport/">Sign in or create an account</a></p></div>';
    return;
  }
  try {
    render(await api('passport' + (uid ? '/' + encodeURIComponent(uid) : '')));
  } catch (err) {
    gate.innerHTML = `<div class="card"><p class="msg err">${esc(err.message)}</p><p><a href="/friends/">Back to friends</a></p></div>`;
  }
})();
