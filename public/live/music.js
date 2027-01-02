// The pages of Craic Live: the gigs, music in the pubs, the artists, your favourites, and a page for each artist.
import { api, esc } from '/js/common.js';
import { shareHtml, wireShare } from '/js/share.js';
import { icon, km, today, inDays, timeLabel, monthLabel, shortDay, dayLabel, ticketLinks } from '/js/gigs.js';

const WHEN = [['tonight', 'Tonight'], ['weekend', 'This weekend'], ['month', 'This month'], ['all', 'All dates']];
const LABEL = { pub: 'In the pub', weekly: 'Every week' };
const ART = new Set(['trad', 'ballads', 'folkpop', 'rock', 'punk', 'country', 'show', 'alt', 'session', 'music', 'dj']);
const NEAR_KM = 60;
const PAGE = 60;
const norm = (s) => s.toLowerCase().replace(/[^a-z0-9]+/g, '');
export const bandSlug = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/&/g, ' and ').replace(/['’]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');

// The two lists: bands on tour, and music in the pubs.
const LISTS = {
  tour: { title: 'Gigs', intro: 'Irish bands and singers on tour, soonest first, with ticket links.', all: 'All music' },
  pubs: { title: 'In the pub', intro: 'Trad sessions and live music in Irish pubs. Tap a pub to see its page, score and where it is.', all: 'All music in the pubs' },
};
const PUB_KINDS = { trad: 'Trad sessions', live: 'Bands and singers' };

// x: what app.js shares (state, goingHtml, loadGoing, pubNear, locateMe, gigForm, fixGig, toast, toList, pubPic).
export function musicPage(x) {
  const { state } = x;
  const v = { kind: 'tour', when: null, where: null, style: 'all', q: '', limit: PAGE, asked: false };
  try { v.where = localStorage.getItem('craic-music-where'); } catch { /* private mode */ }

  async function load() {
    await x.loadGoing();
    if (!state.music) state.music = await api('music');
    if (v.asked) return;
    v.asked = true;
    // Already said yes to sharing their location, and hasn't picked a place: start with what's near.
    if (!v.where || v.where === 'near') {
      const p = await navigator.permissions?.query({ name: 'geolocation' }).catch(() => null);
      if (p?.state === 'granted' && !state.here) await x.locateMe(true).catch(() => {});
      v.where = p?.state === 'granted' && state.here ? 'near' : null;
    }
    const known = ['all', 'near', 'GB', 'IE', 'world', ...state.music.places.map((p) => p.key)];
    if (!known.includes(v.where)) v.where = 'all';
  }

  /* ---------- the list ---------- */
  const place = (k) => state.music.places.find((p) => p.key === k);
  const placeName = (k) => { const p = place(k); return p ? (p.kind === 'county' ? `Co. ${p.name}` : p.name) : { all: 'the UK and Ireland', near: 'your area', GB: 'the UK', IE: 'the Republic of Ireland', world: 'the rest of the world' }[k]; };

  function items() {
    const m = state.music;
    const at = (id) => { const p = state.byId.get(id); return p && !state.hidden.has(id) ? p : null; };
    const words = (keys) => (keys || []).map((k) => (k.startsWith('co-') ? `co county ${place(k)?.name}` : place(k)?.name)).join(' ');
    const out = m.events.map((e) => ({ type: 'tour', date: e.date, time: e.time, style: e.style, country: e.country, in: e.in, lat: e.lat, lon: e.lon, e, text: `${e.act} ${e.title} ${e.venue} ${e.city} ${words(e.in)}` }));
    for (const e of m.pubs) {
      const p = at(e.pubId);
      if (p) out.push({ type: 'pub', date: e.day, time: e.time, style: e.kind, country: e.country, in: e.in, lat: p.lat, lon: p.lon, e, p, text: `${e.title} ${p.name} ${p.town} ${words(e.in)}` });
    }
    // A weekly night goes on its next date, once.
    const dow = (new Date(today() + 'T12:00:00').getDay() + 6) % 7;
    for (const e of m.weekly) {
      const p = at(e.pubId);
      if (p) out.push({ type: 'weekly', date: inDays((e.dow - dow + 7) % 7), time: e.time, style: e.kind, country: e.country, in: e.in, lat: p.lat, lon: p.lon, e, p, text: `${e.title} ${p.name} ${p.town} ${words(e.in)} trad session` });
    }
    return out.sort((a, b) => a.date.localeCompare(b.date) || (a.time || '99').localeCompare(b.time || '99'));
  }
  // A pub with the same thing on several nights takes one card in the longer lists, on the next of them.
  function folded(list) {
    const first = new Map(), out = [];
    for (const i of list) {
      const k = i.type === 'weekly' ? `${i.p.id}|${i.e.kind}|${i.e.title}` : null;
      if (k && first.has(k)) { const f = first.get(k); f.nights = [...(f.nights || [f.e]), i.e]; continue; }
      const c = k ? { ...i } : i;
      if (k) first.set(k, c);
      out.push(c);
    }
    return out;
  }
  const nights = (es) => (es.length === 7 ? 'Every night' : `Every ${es.map((e) => e.dow).sort((a, b) => a - b).map((d) => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][d]).join(', ').replace(/, (\w+)$/, ' and $1')}`);
  const inPlace = (i, k) => (k === 'all' ? i.country !== '' : k === 'world' ? i.country === '' : k === 'near' ? !!state.here && i.lat != null && km(state.here, i) < NEAR_KM : i.country === k || (i.in || []).includes(k));
  const inKind = (i) => (i.type === 'tour') === (v.kind === 'tour');
  const inStyle = (i) => v.style === 'all' || (v.style === 'live' ? i.style !== 'trad' : v.style === 'favs' ? i.type === 'tour' && isFav(i.e.act) : i.style === v.style);
  function range(when) {
    const t = today(), d = (new Date(t + 'T12:00:00').getDay() + 6) % 7; // 0 is Monday
    if (when === 'tonight') return [t, t];
    if (when === 'weekend') return [d >= 4 ? t : inDays(4 - d), inDays(6 - d)];
    if (when === 'month') return [t, t.slice(0, 8) + '31'];
    return [t, '9999'];
  }
  const inWhen = (i, when) => { const [a, b] = range(when); return i.date >= a && i.date <= b; };

  /* ---------- cards ---------- */
  const head = (title, add = false) => `<div class="gigs-head"><h2>${title}</h2>${add && state.user?.verified ? '<button class="btn small" data-add-gig>Add a gig</button>' : ''}</div>`;
  const isFav = (name) => Object.hasOwn(state.music.follows, name);
  function heart(name, long = false) {
    const on = isFav(name);
    if (!state.user) return `<a class="heart" href="/account/?next=${encodeURIComponent(`/band/${bandSlug(name)}`)}" aria-label="Sign in to favourite ${esc(name)}">${icon('heart')}${long ? ' Favourite' : ''}</a>`;
    return `<button class="heart" data-fav="${esc(name)}" aria-pressed="${on}" aria-label="${on ? 'Take' : 'Add'} ${esc(name)} ${on ? 'off' : 'to'} your favourites">${icon(on ? 'heart-on' : 'heart')}${long ? (on ? ' Favourite' : ' Add to favourites') : ''}</button>`;
  }
  const places = (sel, none) => {
    const o = (k, l) => `<option value="${k}"${k === sel ? ' selected' : ''}>${esc(l)}</option>`;
    const g = (kind, label) => `<optgroup label="${label}">${state.music.places.filter((p) => p.kind === kind).map((p) => o(p.key, placeName(p.key))).join('')}</optgroup>`;
    return o('none', none) + o('all', 'Anywhere in the UK and Ireland') + o('IE', 'Republic of Ireland') + o('GB', 'UK') + g('city', 'UK cities') + g('county', 'Irish counties');
  };
  // Saves a change to your favourites; the server answers with all of them.
  async function saveFav(body, el, say) {
    try {
      const d = await api('follows', { method: 'POST', body });
      state.music.follows = d.follows;
      state.music.area = d.area;
      if (say) x.toast(say);
      draw(el);
    } catch (err) { alert(err.message); draw(el); }
  }
  function wireFavs(el) {
    for (const b of el.querySelectorAll('[data-fav]')) b.onclick = () => {
      const act = b.dataset.fav, on = isFav(act);
      b.disabled = true;
      const where = state.music.area;
      saveFav(on ? { act, stop: true } : { act }, el, on ? `${act} taken off your favourites.` : where && where !== 'none' ? `${act} added. We'll email you about tickets in ${placeName(where)}.` : `${act} added to your favourites.`);
    };
  }
  const art = (style, cls = '') => `<img class="art ${cls}" src="/img/music/${ART.has(style) ? style : 'music'}.webp" alt="" width="200" height="200" loading="lazy">`;
  // Their own watercolour where we have one, or the painting for their kind of music.
  const actArt = (a, style) => (a?.thumb ? `<img class="art face" src="${esc(a.thumb)}" alt="" width="200" height="200" loading="lazy">` : art(a?.style || style));
  const actByName = (n) => state.music.acts.find((a) => a.name === n);
  function card(i, { band = false, far = null } = {}) {
    const e = i.e;
    const sameTime = !i.nights || i.nights.every((n) => n.time === i.time);
    const when = `${i.nights ? nights(i.nights) : i.type === 'weekly' ? `Every ${esc(e.day)}` : esc(shortDay(i.date))}${i.time && sameTime ? ` · ${esc(timeLabel(i.time))}` : ''}`;
    const away = far == null ? '' : ` <span class="muted">· ${Math.round(far)} km away</span>`;
    const tag = `<span class="g-label ${i.type}">${LABEL[i.type]}</span>`;
    if (i.type === 'tour') {
      const near = x.pubNear(e), links = ticketLinks(e);
      const status = { postponed: 'Postponed', rescheduled: 'Rescheduled', offsale: 'Off sale' }[e.status];
      return `<article class="gig mcard">${band ? '' : actArt(actByName(e.act), i.style)}<div class="gig-main">
        <div class="gig-title">${band ? when : `<a href="/band/${esc(bandSlug(e.act))}" data-band="${esc(bandSlug(e.act))}">${esc(e.act)}</a>`}${status ? ` <span class="pill">${status}</span>` : ''}</div>
        ${band ? '' : `<div class="g-when">${when}</div>`}
        <div class="small">${esc(e.venue)}${e.city ? ', ' + esc(e.city) : ''}${away}</div>
        ${e.title && norm(e.title) !== norm(e.act) ? `<div class="small muted">${esc(e.title)}</div>` : ''}
        <div class="gig-acts">
          ${links.map((t, n) => `<a class="btn ${n ? '' : 'green '}small" href="${esc(t.url)}" target="_blank" rel="noopener sponsored">${links.length > 1 || t.source === "Band's site" ? esc(t.source) : 'Tickets'} ↗</a>`).join('')}
          ${x.goingHtml('tour:' + e.id)}
        </div>
        ${near ? `<button class="linkish small g-pint" data-open="${esc(near[0].id)}">Pint nearby: ${esc(near[0].name)} (${near[1] < 1 ? Math.round(near[1] * 20) * 50 + ' m' : near[1].toFixed(1) + ' km'})</button>` : ''}
        ${state.user?.admin ? `<button class="linkish small g-pint" data-fix-gig="${esc(e.id)}" data-act="${esc(e.act)}">Wrong link?</button>` : ''}
      </div></article>`;
    }
    const see = `<button class="btn green small" data-open="${esc(i.p.id)}">See the pub</button>`;
    const pub = `<button class="linkish gig-pub" data-open="${esc(i.p.id)}">${icon('pin')} ${esc(i.p.name)}${i.p.town ? ', ' + esc(i.p.town) : ''}</button>${away}`;
    const pic = i.type === 'pub' && e.photo ? `<button class="gig-thumb" data-poster="${esc(e.photo.full)}" aria-label="Open the poster"><img src="${esc(e.photo.thumb)}" alt="" loading="lazy"></button>`
      : x.pubPic(i.p) ? `<button class="gig-thumb pub-thumb" data-open="${esc(i.p.id)}" aria-label="See ${esc(i.p.name)}"><img src="${esc(x.pubPic(i.p))}" alt="" loading="lazy"></button>` : art(i.style === 'trad' ? 'session' : i.style);
    return `<article class="gig mcard"${i.type === 'weekly' ? ` data-reg="${e.id}"` : ''}>${pic}<div class="gig-main">
      ${tag}
      <div class="gig-title">${i.type === 'weekly' ? `<button class="linkish" data-open="${esc(i.p.id)}">${esc(i.p.name)}</button>` : esc(e.title)}${e.fromPub ? ' <span class="pill green">From the pub</span>' : ''}</div>
      <div class="g-when">${when}</div>
      ${i.type === 'weekly' ? `<div class="small">${esc(e.title)}${i.p.town ? `, ${esc(i.p.town)}` : ''}${away}</div>` : `<div>${pub}</div>`}
      ${i.nights && !sameTime ? '<div class="small muted">Open the pub for each night\'s times. Worth ringing ahead.</div>' : e.details ? `<div class="small muted">${esc(e.details)}</div>` : ''}
      ${i.type === 'pub' ? `<div class="gig-acts">${see}${x.goingHtml('pub:' + e.id)}</div><div class="gig-acts small">${e.canDelete ? `<button class="linkish" data-gig-del="${e.id}">Delete</button>` : ''}<button class="linkish muted" data-gig-report="${e.id}">Report</button></div>`
        : `<div class="gig-acts">${see}</div>${state.user?.verified && !i.nights ? `<div class="gig-acts small"><button class="linkish" data-reg-act="still">Still on</button><button class="linkish" data-reg-act="gone">Not on any more</button>${e.canDelete ? '<button class="linkish" data-reg-act="delete">Delete</button>' : ''}</div>` : ''}`}
    </div></article>`;
  }
  const cards = (list, opt) => `<div class="gigs">${list.map((i) => card(i, typeof opt === 'function' ? opt(i) : opt)).join('')}</div>`;
  function grouped(list, byDay, opt) {
    const groups = [];
    for (const i of list) { const k = byDay ? i.date : i.date.slice(0, 7); if (groups.at(-1)?.[0] !== k) groups.push([k, []]); groups.at(-1)[1].push(i); }
    return groups.map(([k, es]) => `<h4 class="day">${esc(byDay ? dayLabel(k) : monthLabel(k + '-01'))}</h4>${cards(es, opt)}`).join('');
  }

  // Nothing at that time: what's next there, then the closest gigs to it.
  function instead(all) {
    const whenSays = { tonight: ' tonight', weekend: ' this weekend', month: ' this month', all: ' just now' }[v.when];
    const ok = folded(all.filter(inStyle));
    const next = ok.filter((i) => inPlace(i, v.where)).slice(0, 5);
    const from = v.where === 'near' ? state.here : place(v.where);
    let html = `<div class="empty short"><p><b>${v.where === 'near' && !state.here ? 'We don\'t know where you are.' : `Nothing listed in ${esc(placeName(v.where))}${whenSays}.`}</b></p>${v.where === 'near' && !state.here ? '<p class="small muted">Let this site see your location, or pick a city or county.</p>' : ''}</div>`;
    if (next.length) html += `<h4 class="day">Next up in ${esc(placeName(v.where))}</h4>${cards(next)}`;
    if (next.length < 3 && from?.lat != null) {
      const dist = new Map(ok.filter((i) => i.lat != null && !next.includes(i)).map((i) => [i, km(from, i)]));
      const close = [...dist.keys()].sort((a, b) => dist.get(a) - dist.get(b)).slice(0, 6);
      if (close.length) html += `<h4 class="day">Closest to ${esc(placeName(v.where))}</h4>${cards(close, (i) => ({ far: dist.get(i) }))}`;
    }
    return html;
  }

  function list(el) {
    const m = state.music;
    const L = LISTS[v.kind];
    const all = items().filter(inKind);
    const words = v.q.toLowerCase().replace(/[.,]/g, ' ').split(/\s+/).filter(Boolean);
    const here = all.filter((i) => inStyle(i) && inPlace(i, v.where));
    // Opens on this month, or on everything when there's little left of the month.
    v.when ??= here.filter((i) => inWhen(i, 'month')).length >= 4 ? 'month' : 'all';
    // Typing looks through every date and place, so a band is found wherever they're on.
    const hits = words.length ? all.filter((i) => inStyle(i) && words.every((w) => i.text.toLowerCase().includes(w))) : here.filter((i) => inWhen(i, v.when));
    const byDay = !words.length && (v.when === 'tonight' || v.when === 'weekend');
    const found = byDay ? hits : folded(hits);
    const shown = found.slice(0, v.limit);
    const count = {};
    for (const i of folded(all)) if (inStyle(i)) for (const k of [i.country || 'world', ...(i.in || [])]) count[k] = (count[k] || 0) + 1;
    const opt = (k, l) => `<option value="${k}"${k === v.where ? ' selected' : ''}>${esc(l)}${count[k] ? ` (${count[k]})` : ''}</option>`;
    const group = (kind, label) => `<optgroup label="${label}">${m.places.filter((p) => p.kind === kind).map((p) => opt(p.key, placeName(p.key))).join('')}</optgroup>`;
    const u = state.user;
    document.title = v.kind === 'tour' ? 'Craic Live · Irish gigs, trad sessions and artists' : `${L.title} · Craic Live`;
    el.innerHTML = `<div class="gigs-page music">
      ${head(L.title, v.kind === 'pubs')}
      <p class="small muted intro">${L.intro}</p>
      <div class="chips when" role="group" aria-label="When">${WHEN.map(([k, l]) => `<button class="chip" data-when="${k}" aria-pressed="${!words.length && v.when === k}">${l}</button>`).join('')}</div>
      <div class="filter-row">
        <select id="mw" aria-label="Where"${v.where === 'all' ? '' : ' class="on"'}>${[['all', 'UK and Ireland'], ['near', 'Near me'], ['IE', 'Republic of Ireland'], ['GB', 'UK']].map(([k, l]) => opt(k, l)).join('')}${count.world ? opt('world', 'Rest of the world') : ''}${group('city', 'UK cities')}${group('county', 'Irish counties')}</select>
        <select id="ms-style" aria-label="Kind of music"${v.style === 'all' ? '' : ' class="on"'}>${[['all', L.all], ...(v.kind === 'pubs' ? Object.entries(PUB_KINDS) : [...(Object.keys(m.follows).length ? [['favs', 'My favourites']] : []), ...Object.entries(m.styles || {})])].map(([k, l]) => `<option value="${k}"${k === v.style ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>
      </div>
      ${v.where === 'all' && !words.length ? `<button class="btn small near-me" data-near>${icon('locate')} Show what's near me</button>` : ''}
      <input id="mq" type="search" placeholder="${v.kind === 'pubs' ? 'Search pubs, towns or who\'s on' : 'Search artists, towns or venues'}" value="${esc(v.q)}" aria-label="Search music">
      ${words.length && found.length ? `<p class="small muted" style="margin:10px 0 0">${found.length} found, on any date and anywhere.</p>` : ''}
      ${found.length ? grouped(shown, byDay)
        : !all.length ? '<div class="empty"><p><b>Gig dates are on their way.</b></p></div>'
        : words.length ? `<div class="empty"><p><b>Nothing found.</b></p><p class="small muted">Try just the ${v.kind === 'pubs' ? 'pub' : 'artist'} or the town.</p></div>` : instead(all)}
      ${found.length > shown.length ? `<p style="text-align:center"><button class="btn" data-more>Show more (${found.length - shown.length})</button></p>` : ''}
      <div class="m-more">
        <p class="small"><b>Know a pub with a regular session?</b> Open the pub and tap "Add a weekly night".${u ? '' : ' You\'ll need to <a href="/account/?next=/live/">sign in</a> first.'}</p>
        <p class="small">On Craic Track: <a href="/track/">Find a pub</a> · <a href="/track/?tab=weekly">Quizzes and weekly nights</a> · <a href="/track/?tab=match">Where's the match on?</a></p>
        <p class="small muted">Tour dates come from Ticketmaster, Skiddle and the bands' own websites${m.updated ? `, updated ${new Date(m.updated * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })}` : ''}. Check with the venue before you travel.</p>
      </div>
    </div>`;
    const again = () => { v.limit = PAGE; list(el); };
    for (const b of el.querySelectorAll('[data-when]')) b.onclick = () => { v.when = b.dataset.when; v.q = ''; again(); };
    const go = async (k) => {
      if (k === 'near' && !state.here) await x.locateMe().catch(() => { k = v.where; });
      v.where = k; v.q = '';
      try { localStorage.setItem('craic-music-where', k); } catch { /* private mode */ }
      again();
    };
    el.querySelector('#mw').onchange = (e) => go(e.target.value);
    el.querySelector('[data-near]')?.addEventListener('click', () => go('near'));
    el.querySelector('#ms-style').onchange = (e) => { v.style = e.target.value; again(); };
    const q = el.querySelector('#mq');
    q.oninput = () => { v.q = q.value; clearTimeout(q._t); q._t = setTimeout(() => { if (!q.isConnected) return; again(); const n = el.querySelector('#mq'); n.focus(); n.setSelectionRange(n.value.length, n.value.length); }, 250); };
    el.querySelector('[data-more]')?.addEventListener('click', () => { v.limit += 100; list(el); });
    el.querySelector('[data-add-gig]')?.addEventListener('click', () => x.gigForm());
    wireFix(el);
  }
  function wireFix(el) {
    for (const b of el.querySelectorAll('[data-fix-gig]')) b.onclick = () => x.fixGig(state.music.events.find((e) => e.id === b.dataset.fixGig && e.act === b.dataset.act), () => { state.music = null; return render(el); });
  }

  /* ---------- a band ---------- */
  const actOf = (slug) => state.music.acts.find((a) => bandSlug(a.name) === slug);
  const links = (a) => `${a.site ? `<a class="btn small" href="${esc(a.site)}" target="_blank" rel="noopener">Tour page ↗</a>` : ''}<a class="btn small" href="${esc(a.spotify || `https://open.spotify.com/search/${encodeURIComponent(a.name)}/artists`)}" target="_blank" rel="noopener">Spotify ↗</a>`;
  const moreLinks = (a) => `<a class="btn small" href="${esc(a.youtube || `https://www.youtube.com/results?search_query=${encodeURIComponent(a.name + ' live')}`)}" target="_blank" rel="noopener">YouTube ↗</a>${a.instagram ? `<a class="btn small" href="${esc(a.instagram)}" target="_blank" rel="noopener">Instagram ↗</a>` : ''}`;
  const FACTS = [['from', 'From'], ['since', 'Going since'], ['members', 'Who\'s in it'], ['songs', 'Start with']];
  const credit = (c) => (!c ? '' : `<p class="small muted pic-by">Painted from a <a href="${esc(c.page)}" target="_blank" rel="noopener">photo</a> by ${esc(c.by)}${c.licence ? `, ${c.url ? `<a href="${esc(c.url)}" target="_blank" rel="noopener license">${esc(c.licence)}</a>` : esc(c.licence)}` : ''}</p>`);
  const styleName = (k) => esc(state.music.styles?.[k] || 'Irish music');
  function band(el, slug) {
    const a = actOf(slug);
    if (!a) {
      el.innerHTML = `<div class="gigs-page music"><button class="linkish back" data-to-list>← Back</button><div class="empty"><p><b>We can't find that musician.</b></p><p class="small muted">They may have come off the list. <a href="/live/?view=artists" data-mview="artists">See everyone we follow</a></p></div></div>`;
      el.querySelector('[data-to-list]').onclick = () => x.toList();
      return;
    }
    const gigs = items().filter((i) => i.type === 'tour' && i.e.act === a.name);
    document.title = `${a.name}: gigs, tickets and tour dates · Craic Online`;
    const facts = FACTS.filter(([k]) => a[k]);
    const others = state.music.acts.filter((o) => o.style === a.style && o.name !== a.name && !o.late);
    const from = others.findIndex((o) => o.name.replace(/^The /, '') > a.name.replace(/^The /, ''));
    const like = [...others.slice(Math.max(from, 0)), ...others.slice(0, Math.max(from, 0))].slice(0, 4);
    const u = state.user, fav = isFav(a.name), at = state.music.follows[a.name];
    el.innerHTML = `<div class="gigs-page music">
      <button class="linkish back" data-to-list>← Back</button>
      ${a.pic ? `<figure class="band-pic"><img src="${esc(a.pic)}" alt="Watercolour of ${esc(a.name)}"></figure>` : ''}
      <div class="band-head">${a.pic ? '' : art(a.style)}<div><h2>${esc(a.name)}</h2><p class="small muted">${styleName(a.style)} ${a.late && !gigs.length ? '' : ` · ${gigs.length === 1 ? '1 date' : `${gigs.length || 'no'} dates`} in the UK and Ireland`}</p></div></div>
      ${a.blurb ? `<p class="blurb">${esc(a.blurb)}</p>` : ''}
      <div class="m-links">${heart(a.name, true)}${links(a)}${moreLinks(a)}</div>
      ${facts.length ? `<dl class="facts">${facts.map(([k, l]) => `<div><dt>${l}</dt><dd>${esc(a[k])}</dd></div>`).join('')}</dl>` : ''}
      ${a.late ? '' : fav ? `<div class="follow">${u.verified ? `<label for="fw-place">Email me when tickets come up in:</label><select id="fw-place">${places(at, 'No emails')}</select>` : '<p class="small" style="margin:0">Confirm your email address to get ticket alerts.</p>'}</div>`
        : `<p class="small muted" style="margin:10px 0 0">Add them to your favourites and we can email you when tickets come up in your area.</p>`}
      ${gigs.length ? `<h4 class="band-gigs">Gigs</h4><p class="small muted" style="margin:0">Got a ticket? Tap "I'm going" and it goes on ${u ? '<a href="/account/">your dashboard</a>' : 'your dashboard'}.</p>${grouped(gigs, false, { band: true })}` : a.late ? '' : '<div class="empty"><p><b>No dates just now.</b></p><p class="small muted">We look for new ones every night.</p></div>'}
      ${like.length ? `<h4 class="band-gigs">More ${styleName(a.style)}</h4><div class="like">${like.map((o) => `<a href="/band/${esc(bandSlug(o.name))}" data-band="${esc(bandSlug(o.name))}">${actArt(o)}<b>${esc(o.name)}</b></a>`).join('')}</div>` : ''}
      <div class="share-block">${shareHtml(`${location.origin}/band/${slug}`, `${a.name} on Craic Online`)}</div>
      ${credit(a.credit)}
    </div>`;
    wireShare(el);
    el.querySelector('[data-to-list]').onclick = () => x.toList();
    const where = el.querySelector('#fw-place');
    if (where) where.onchange = () => saveFav({ act: a.name, place: where.value }, el, where.value === 'none' ? 'No emails about them.' : 'Saved. We\'ll email you.');
    wireFavs(el);
    wireFix(el);
  }

  /* ---------- everyone we follow, and your favourites ---------- */
  function actCard(a, gigs) {
    const n = gigs.get(a.name) || [];
    const slug = esc(bandSlug(a.name));
    return `<article class="gig mcard act"><a href="/band/${slug}" data-band="${slug}" tabindex="-1" aria-hidden="true">${actArt(a)}</a><div class="gig-main">
      <div class="act-top"><div class="gig-title"><a href="/band/${slug}" data-band="${slug}">${esc(a.name)}</a></div>${heart(a.name)}</div>
      <div class="small muted">${styleName(a.style)}</div>
      ${a.blurb ? `<p class="small blurb">${esc(a.blurb)}</p>` : ''}
      <div class="small">${a.late && !n.length ? '' : n.length ? `<b class="g-when">Next: ${esc(shortDay(n[0].date))}</b>, ${esc(n[0].e.venue)}${n[0].e.city ? ', ' + esc(n[0].e.city) : ''}` : '<span class="muted">No dates just now</span>'}</div>
      <div class="gig-acts"><a class="btn green small" href="/band/${slug}" data-band="${slug}">Their page${n.length ? ` · ${n.length === 1 ? '1 date' : `${n.length} dates`}` : ''}</a></div>
    </div></article>`;
  }
  function byAct() {
    const t = new Map();
    for (const i of items()) if (i.type === 'tour') { if (!t.has(i.e.act)) t.set(i.e.act, []); t.get(i.e.act).push(i); }
    return t;
  }
  const byName = (a, b) => a.name.replace(/^The /, '').localeCompare(b.name.replace(/^The /, ''));
  const who = { q: '', style: 'all', sort: 'az' };
  // Ask for someone who isn't here yet.
  const askForm = () => `<form class="ask" id="ask" novalidate><h3>Is someone missing?</h3>
      <p class="small">Tell us the Irish band or singer and we'll look into adding them.${state.user?.verified ? ' We\'ll email you when they\'re on.' : state.user ? '' : ` <a href="/account/?next=${encodeURIComponent('/live/?view=artists')}">Sign in</a> first if you'd like an email when they're on.`}</p>
      <label for="ask-name">Band or singer</label><input id="ask-name" name="name" type="text" maxlength="80" autocomplete="off">
      <label for="ask-link">Their website or Instagram (optional)</label><input id="ask-link" name="link" type="text" inputmode="url" autocapitalize="off" autocorrect="off" spellcheck="false" maxlength="300">
      <button class="btn green" type="submit">Ask for them</button><p class="small" role="status"></p></form>`;
  function wireAsk(el) {
    const f = el.querySelector('#ask'), say = f.querySelector('[role=status]'), name = f.elements.namedItem('name'), link = f.elements.namedItem('link');
    // Searched for someone we don't have: their name is in the form already.
    if (who.q.trim() && el.querySelector('.empty')) name.value = who.q.trim();
    el.querySelector('[data-ask]').onclick = (e) => { e.target.closest('p').after(f); name.focus(); }; // it's at the end of a long list otherwise
    f.onsubmit = async (e) => {
      e.preventDefault();
      const n = name.value.trim(), b = f.querySelector('[type=submit]');
      if (n.length < 2) { say.textContent = 'Type the band or singer\'s name.'; name.focus(); return; }
      b.disabled = true;
      say.textContent = '';
      try {
        const r = await api('act-requests', { method: 'POST', body: { name: n, link: link.value.trim() } });
        if (r.already) say.innerHTML = `${esc(r.already)} is here already. <a href="/band/${esc(bandSlug(r.already))}" data-band="${esc(bandSlug(r.already))}">See their page</a>`;
        else { f.reset(); say.textContent = `Thanks. We'll take a look at ${n}.${r.email ? ' You\'ll get an email when they\'re on.' : ''}`; }
      } catch (err) { say.textContent = err.message; }
      b.disabled = false;
    };
  }
  function musicians(el) {
    document.title = 'Irish artists · Craic Live';
    const m = state.music, gigs = byAct();
    const words = norm(who.q);
    const found = m.acts.filter((a) => (who.style === 'all' || a.style === who.style) && (who.sort !== 'on' || gigs.has(a.name)) && norm(a.name).includes(words))
      .sort(who.sort === 'on' ? (a, b) => gigs.get(a.name)[0].date.localeCompare(gigs.get(b.name)[0].date) || byName(a, b) : byName);
    el.innerHTML = `<div class="gigs-page music">${head('Artists')}
      <p class="small muted" style="margin:10px 0">The ${m.acts.length} Irish acts we look for gigs by. Tap the heart to add one to your favourites. <button class="linkish" type="button" data-ask>Someone missing?</button></p>
      <input id="aq" type="search" placeholder="Search bands and singers" value="${esc(who.q)}" aria-label="Search bands and singers">
      <div class="filter-row" style="margin-top:8px">
        <select id="as" aria-label="Style"><option value="all">All styles</option>${Object.entries(m.styles || {}).map(([k, l]) => `<option value="${k}"${k === who.style ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>
        <select id="ao" aria-label="Show"><option value="az">Everyone, A to Z</option><option value="on"${who.sort === 'on' ? ' selected' : ''}>With dates, soonest first</option></select>
      </div>
      ${found.length ? `<div class="gigs" style="margin-top:12px">${found.map((a) => actCard(a, gigs)).join('')}</div>` : '<div class="empty short"><p><b>Nobody by that name.</b></p></div>'}
      ${askForm()}
    </div>`;
    wireAsk(el);
    const q = el.querySelector('#aq');
    q.oninput = () => { who.q = q.value; clearTimeout(q._t); q._t = setTimeout(() => { if (!q.isConnected) return; musicians(el); const n = el.querySelector('#aq'); n.focus(); n.setSelectionRange(n.value.length, n.value.length); }, 250); };
    el.querySelector('#as').onchange = (e) => { who.style = e.target.value; musicians(el); };
    el.querySelector('#ao').onchange = (e) => { who.sort = e.target.value; musicians(el); };
    wireFavs(el);
  }
  function favourites(el) {
    document.title = 'Your favourite artists · Craic Live';
    const m = state.music, u = state.user, gigs = byAct();
    const mine = m.acts.filter((a) => isFav(a.name)).sort(byName);
    const next = items().filter((i) => i.type === 'tour' && isFav(i.e.act));
    const going = items().filter((i) => (i.type === 'tour' && state.going?.mine.has('tour:' + i.e.id)) || (i.type === 'pub' && state.going?.mine.has('pub:' + i.e.id)));
    const acc = encodeURIComponent('/live/?view=favourites');
    const own = new Set(mine.map((a) => m.follows[a.name]));
    // One answer for everyone, unless you've picked different places on the bands' own pages.
    const area = own.size > 1 ? null : [...own][0] ?? m.area ?? 'none';
    const alerts = !u ? '' : !u.verified ? '<div class="follow"><p class="small" style="margin:0">Confirm your email address to get ticket alerts. Check your inbox for the link.</p></div>'
      : `<div class="follow"><label for="fa-place">Email me when my favourites have tickets in:</label>
        <select id="fa-place">${area === null ? '<option value="" selected>Different places for each</option>' : ''}${places(area, 'Nowhere, no emails')}</select>
        <p class="small muted" style="margin:6px 0 0">We check every night. To pick somewhere else for one band, open their page.</p></div>`;
    el.innerHTML = `<div class="gigs-page music">${head('Favourites')}
      ${!u ? `<div class="empty"><p><b>Keep your favourite bands and singers here.</b></p><p class="small">See all their dates together, and get an email when tickets come up in your area.</p><p><a class="btn green" href="/account/?next=${acc}">Sign in</a> <a class="btn" href="/account/?mode=signup&amp;next=${acc}">Create an account</a></p></div>`
        : `${going.length ? `<h4 class="day">You're going to</h4>${cards(going)}` : ''}${alerts}${mine.length ? `
      <h4 class="day">Their next gigs</h4>
      ${next.length ? cards(next.slice(0, who.more ? 500 : 5)) : '<p class="small muted">None of them have dates just now.</p>'}
      ${next.length > 5 && !who.more ? `<p style="text-align:center"><button class="btn" data-all-next>Show all ${next.length}</button></p>` : ''}
      <h4 class="day">Your bands and singers (${mine.length})</h4>
      <div class="gigs">${mine.map((a) => actCard(a, gigs)).join('')}</div>`
        : '<div class="empty"><p><b>No favourites yet.</b></p><p class="small muted">Tap the heart beside a band or singer to keep them here.</p><p><a class="btn green" href="/live/?view=artists" data-mview="artists">Find your favourites</a></p></div>'}`}
    </div>`;
    const sel = el.querySelector('#fa-place');
    if (sel) sel.onchange = () => sel.value && saveFav({ area: sel.value }, el, sel.value === 'none' ? 'Emails are off.' : `Saved. We'll email you about tickets in ${placeName(sel.value)}.`);
    el.querySelector('[data-all-next]')?.addEventListener('click', () => { who.more = true; favourites(el); });
    wireFavs(el);
    wireFix(el);
  }

  function draw(el) {
    if (state.band) return band(el, state.band);
    if (state.mview === 'artists') return musicians(el);
    if (state.mview === 'favourites') return favourites(el);
    const kind = state.mview || 'tour';
    // Each list starts afresh, in the same place.
    if (kind !== v.kind) Object.assign(v, { kind, when: null, style: 'all', q: '', limit: PAGE });
    if (state.only) { v.style = state.only; state.only = null; }
    list(el);
  }
  // Straight away when the gigs are already here, so going back lands where you were on the page.
  function render(el) {
    if (state.music && v.asked && (!state.user || state.going)) { draw(el); return; }
    if (!state.music) el.innerHTML = '<div class="gigs-page"><p class="muted">Loading…</p></div>';
    return load().then(() => draw(el), (err) => { el.innerHTML = `<div class="gigs-page"><div class="msg err">${esc(err.message)}</div></div>`; });
  }
  return { render };
}
